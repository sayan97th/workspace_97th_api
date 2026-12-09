<?php

use App\Models\BoardActivityLog;
use App\Models\BoardGroup;
use App\Models\BoardItem;
use App\Models\BoardItemComment;
use App\Models\BoardItemCommentAttachment;
use App\Models\BoardItemCommentBookmark;
use App\Models\BoardItemCommentLike;
use App\Models\BoardItemCommentMention;
use App\Models\BoardItemCommentMentionsOnly;
use App\Models\BoardItemCommentNotify;
use App\Models\BoardItemCommentReaction;
use App\Models\BoardItemCommentRevision;
use App\Models\BoardItemCommentView;
use App\Models\Notification;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceNavigationItem;
use App\Services\Board\BoardActivityLogger;
use App\Services\Board\BoardItemUpdateDuplicator;
use App\Services\Board\CommentAttachmentService;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * The row menu's "Duplicate" with its "Updates" option (monday.com's
 * "Duplicate with updates"), see BoardItemController::bulkDuplicate() and
 * BoardItemUpdateDuplicator.
 */
function createDuplicateUpdatesBoard(): array
{
    $workspace = Workspace::factory()->create();
    $board = WorkspaceNavigationItem::factory()->create([
        'workspace_id' => $workspace->id,
        'type' => WorkspaceNavigationItem::TYPE_LEAF,
        'parent_id' => null,
    ]);
    $group = BoardGroup::factory()->create(['board_id' => $board->id]);
    $user = User::factory()->create();
    $workspace->users()->attach($user->id, ['role' => 'member']);

    return [$board, $group, $user];
}

function createDuplicateUpdate(BoardItem $item, User $author, string $body, ?BoardItemComment $parent = null, array $extra = []): BoardItemComment
{
    $comment = new BoardItemComment;
    $comment->forceFill([
        'item_id' => $item->id,
        'parent_id' => $parent?->id,
        'user_id' => $author->id,
        'body' => $body,
        'created_at' => Carbon::parse('2026-05-04 10:00:00'),
        'updated_at' => Carbon::parse('2026-05-04 10:00:00'),
        ...$extra,
    ])->save();

    return $comment;
}

function duplicateRow(User $user, WorkspaceNavigationItem $board, BoardItem $item, array $options = [])
{
    return test()->actingAs($user, 'api')->postJson("/api/boards/{$board->id}/items/duplicate", ['item_ids' => [$item->id], ...$options]);
}

function copyOf(BoardItem $original): BoardItem
{
    return BoardItem::where('board_id', $original->board_id)
        ->where('parent_id', $original->parent_id)
        ->where('name', "{$original->name} (copy)")
        ->sole();
}

beforeEach(function () {
    Storage::fake(config('filesystems.app_disk'));
});

test('duplicating without updates copies no updates and keeps the previous behavior', function () {
    [$board, $group, $user] = createDuplicateUpdatesBoard();
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Launch', 'position' => 0]);
    createDuplicateUpdate($item, $user, 'Kickoff notes');

    duplicateRow($user, $board, $item)
        ->assertCreated()
        ->assertJsonPath('items.0.name', 'Launch (copy)')
        ->assertJsonPath('items.0.comment_count', 0);

    expect(copyOf($item)->comments()->count())->toBe(0)
        ->and($item->comments()->count())->toBe(1);
});

test('duplicating with updates copies every update and reply under new ids with the thread kept', function () {
    [$board, $group, $user] = createDuplicateUpdatesBoard();
    $other = User::factory()->create();
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Launch', 'position' => 0]);
    $first = createDuplicateUpdate($item, $user, 'First update');
    $second = createDuplicateUpdate($item, $other, 'Second update', null, ['pinned' => true]);
    createDuplicateUpdate($item, $other, 'Reply one', $first);
    createDuplicateUpdate($item, $user, 'Reply two', $first);
    createDuplicateUpdate($item, $user, 'Reply three', $second);

    duplicateRow($user, $board, $item, ['with_updates' => true])
        ->assertCreated()
        ->assertJsonPath('items.0.comment_count', 5);

    $copy = copyOf($item);
    $copied = $copy->comments()->orderBy('id')->get();
    $original_ids = $item->comments()->pluck('id')->all();

    expect($copied)->toHaveCount(5)
        ->and(array_intersect($copied->pluck('id')->all(), $original_ids))->toBe([]);

    $copied_first = $copied->firstWhere('body', 'First update');
    $copied_second = $copied->firstWhere('body', 'Second update');

    expect($copied->where('parent_id', $copied_first->id)->pluck('body')->sort()->values()->all())->toBe(['Reply one', 'Reply two'])
        ->and($copied->firstWhere('body', 'Reply three')->parent_id)->toBe($copied_second->id)
        ->and($copied->whereIn('parent_id', $original_ids))->toBeEmpty()
        ->and($copied_second->pinned)->toBeTrue();
});

test('copied updates keep their original authors and timestamps', function () {
    [$board, $group, $user] = createDuplicateUpdatesBoard();
    $author = User::factory()->create();
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Launch', 'position' => 0]);
    $update = createDuplicateUpdate($item, $author, 'Historic', null, ['edited_at' => Carbon::parse('2026-05-05 08:00:00')]);

    duplicateRow($user, $board, $item, ['with_updates' => true])->assertCreated();

    $copied = copyOf($item)->comments()->sole();
    expect($copied->user_id)->toBe($author->id)
        ->and($copied->created_at->toDateTimeString())->toBe($update->created_at->toDateTimeString())
        ->and($copied->updated_at->toDateTimeString())->toBe('2026-05-04 10:00:00')
        ->and($copied->edited_at->toDateTimeString())->toBe('2026-05-05 08:00:00');

    // Who made the copy is kept apart from the authors, in the board activity log.
    $log = BoardActivityLog::where('action', BoardActivityLog::ACTION_ITEM_DUPLICATED)->sole();
    expect($log->user_id)->toBe($user->id);
});

test('checklists and rich content inside update bodies are copied with their states', function () {
    [$board, $group, $user] = createDuplicateUpdatesBoard();
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Launch', 'position' => 0]);
    $body = "**Plan** for [the site](https://example.com)\n\n- [x] Create wireframes\n- [x] Review desktop layout\n- [ ] Review mobile layout\n- [ ] Get client approval\n\n![](https://cdn.example.com/inline-images/2026/05/a.png)";
    createDuplicateUpdate($item, $user, $body);

    duplicateRow($user, $board, $item, ['with_updates' => true])->assertCreated();

    expect(copyOf($item)->comments()->sole()->body)->toBe($body);
});

test('the item checklist is copied with its completion states', function () {
    [$board, $group, $user] = createDuplicateUpdatesBoard();
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Launch', 'position' => 0]);
    $item->checklistItems()->create(['label' => 'Wireframes', 'is_done' => true, 'position' => 0]);
    $item->checklistItems()->create(['label' => 'Approval', 'is_done' => false, 'position' => 1]);

    duplicateRow($user, $board, $item)->assertCreated()
        ->assertJsonPath('items.0.checklist_total_count', 2)
        ->assertJsonPath('items.0.checklist_done_count', 1);

    expect(copyOf($item)->checklistItems->map->only(['label', 'is_done'])->all())->toBe([
        ['label' => 'Wireframes', 'is_done' => true],
        ['label' => 'Approval', 'is_done' => false],
    ]);
});

test('attachments are copied as independent files', function () {
    [$board, $group, $user] = createDuplicateUpdatesBoard();
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Launch', 'position' => 0]);
    $update = createDuplicateUpdate($item, $user, 'Files');
    $disk = Storage::disk(config('filesystems.app_disk'));

    foreach (['brief.pdf' => 'application/pdf', 'mock.png' => 'image/png'] as $file_name => $mime_type) {
        $path = "board-comment-attachments/{$item->id}/{$file_name}";
        $disk->put($path, "contents of {$file_name}");
        $update->attachments()->create([
            'uploaded_by_id' => $user->id,
            'file_name' => $file_name,
            'file_path' => $path,
            'extension' => pathinfo($file_name, PATHINFO_EXTENSION),
            'mime_type' => $mime_type,
            'size_bytes' => 20,
        ]);
    }

    duplicateRow($user, $board, $item, ['with_updates' => true])->assertCreated();

    $copy = copyOf($item);
    $copied = $copy->comments()->sole()->attachments()->orderBy('id')->get();

    expect($copied->pluck('file_name')->all())->toBe(['brief.pdf', 'mock.png']);
    foreach ($copied as $attachment) {
        expect($attachment->file_path)->toStartWith("board-comment-attachments/{$copy->id}/")
            ->and($disk->get($attachment->file_path))->toBe("contents of {$attachment->file_name}");
    }

    // Removing a file from the copy deletes only the copy's own file.
    $removed = $copied->first();
    app(CommentAttachmentService::class)->removeByIds($copy->comments()->sole(), collect([$removed->id]));

    expect($disk->exists($removed->file_path))->toBeFalse()
        ->and($disk->exists("board-comment-attachments/{$item->id}/brief.pdf"))->toBeTrue()
        ->and($update->attachments()->count())->toBe(2);
});

test('a missing attachment file is skipped instead of failing the duplicate', function () {
    [$board, $group, $user] = createDuplicateUpdatesBoard();
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Launch', 'position' => 0]);
    $update = createDuplicateUpdate($item, $user, 'Files');
    $update->attachments()->create([
        'file_name' => 'gone.pdf', 'file_path' => 'board-comment-attachments/1/gone.pdf',
        'extension' => 'pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 1,
    ]);

    duplicateRow($user, $board, $item, ['with_updates' => true])->assertCreated();

    expect(copyOf($item)->comments()->sole()->attachments()->count())->toBe(0);
});

test('likes, reactions, mentions and edit history are copied but bookmarks and notifications are not', function () {
    [$board, $group, $user] = createDuplicateUpdatesBoard();
    $fan = User::factory()->create();
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Launch', 'position' => 0]);
    $update = createDuplicateUpdate($item, $user, 'Hi @Fan');
    BoardItemCommentLike::create(['comment_id' => $update->id, 'user_id' => $fan->id]);
    BoardItemCommentReaction::create(['comment_id' => $update->id, 'user_id' => $fan->id, 'emoji' => '🎉']);
    BoardItemCommentMention::create(['comment_id' => $update->id, 'user_id' => $fan->id]);
    BoardItemCommentRevision::create(['comment_id' => $update->id, 'edited_by_id' => $user->id, 'body' => 'Hi', 'body_written_at' => now()]);
    BoardItemCommentBookmark::create(['comment_id' => $update->id, 'user_id' => $fan->id]);
    $notifications_before = Notification::count();

    duplicateRow($user, $board, $item, ['with_updates' => true])->assertCreated();

    $copied = copyOf($item)->comments()->sole();
    expect($copied->likes()->pluck('user_id')->all())->toBe([$fan->id])
        ->and($copied->reactions()->pluck('emoji')->all())->toBe(['🎉'])
        ->and($copied->mentions()->pluck('user_id')->all())->toBe([$fan->id])
        ->and($copied->revisions()->pluck('body')->all())->toBe(['Hi'])
        ->and($copied->bookmarks()->count())->toBe(0)
        ->and(Notification::count())->toBe($notifications_before)
        ->and($update->likes()->count())->toBe(1);
});

test('deleted updates and scheduled updates that are not live are left out', function () {
    [$board, $group, $user] = createDuplicateUpdatesBoard();
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Launch', 'position' => 0]);
    createDuplicateUpdate($item, $user, 'Visible');
    createDuplicateUpdate($item, $user, 'Deleted')->delete();
    createDuplicateUpdate($item, $user, 'Later', null, ['scheduled_at' => now()->addDay()]);

    duplicateRow($user, $board, $item, ['with_updates' => true])->assertCreated();

    expect(copyOf($item)->comments()->withTrashed()->pluck('body')->all())->toBe(['Visible']);
});

test('editing or deleting a copied update leaves the original untouched', function () {
    [$board, $group, $user] = createDuplicateUpdatesBoard();
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Launch', 'position' => 0]);
    $update = createDuplicateUpdate($item, $user, 'Original text');
    createDuplicateUpdate($item, $user, 'Original reply', $update);

    duplicateRow($user, $board, $item, ['with_updates' => true])->assertCreated();
    $copy = copyOf($item);
    $copied_update = $copy->comments()->whereNull('parent_id')->sole();

    $this->actingAs($user, 'api')
        ->patchJson("/api/boards/{$board->id}/items/{$copy->id}/comments/{$copied_update->id}", ['body' => 'Edited copy'])
        ->assertSuccessful();
    $this->actingAs($user, 'api')
        ->postJson("/api/boards/{$board->id}/items/{$copy->id}/comments", ['body' => 'New reply', 'parent_id' => $copied_update->id])
        ->assertCreated();

    expect($update->fresh()->body)->toBe('Original text')
        ->and($update->replies()->count())->toBe(1);

    $this->actingAs($user, 'api')
        ->deleteJson("/api/boards/{$board->id}/items/{$copy->id}/comments/{$copied_update->id}")
        ->assertSuccessful();

    expect($update->fresh())->not->toBeNull()
        ->and($item->comments()->count())->toBe(2);
});

test('subitems and their updates are copied together', function () {
    [$board, $group, $user] = createDuplicateUpdatesBoard();
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Launch', 'position' => 0]);
    $sub = $board->items()->create(['group_id' => $group->id, 'parent_id' => $item->id, 'name' => 'Design', 'position' => 0]);
    createDuplicateUpdate($item, $user, 'Parent update');
    createDuplicateUpdate($sub, $user, 'Subitem update');

    duplicateRow($user, $board, $item, ['with_updates' => true, 'with_subitems' => true])
        ->assertCreated()
        ->assertJsonPath('items.0.comment_count', 1)
        ->assertJsonPath('items.0.children.0.comment_count', 1);

    $copy = copyOf($item);
    $sub_copy = $copy->children()->sole();
    expect($copy->comments()->pluck('body')->all())->toBe(['Parent update'])
        ->and($sub_copy->comments()->pluck('body')->all())->toBe(['Subitem update'])
        ->and($sub->comments()->count())->toBe(1);

    $log = BoardActivityLog::where('action', BoardActivityLog::ACTION_ITEM_DUPLICATED)->sole();
    expect($log->meta['copied_update_count'] ?? null)->toBe(2);
});

test('a subitem can be duplicated with its updates', function () {
    [$board, $group, $user] = createDuplicateUpdatesBoard();
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Launch', 'position' => 0]);
    $sub = $board->items()->create(['group_id' => $group->id, 'parent_id' => $item->id, 'name' => 'Design', 'position' => 0]);
    createDuplicateUpdate($sub, $user, 'Subitem update');

    duplicateRow($user, $board, $sub, ['with_updates' => true])->assertCreated()->assertJsonPath('items.0.parent_id', $item->id);

    expect(copyOf($sub)->comments()->pluck('body')->all())->toBe(['Subitem update']);
});

test('a failure rolls back the whole duplicate and removes the copied files', function () {
    [$board, $group, $user] = createDuplicateUpdatesBoard();
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Launch', 'position' => 0]);
    $update = createDuplicateUpdate($item, $user, 'Files');
    $disk = Storage::disk(config('filesystems.app_disk'));
    $disk->put("board-comment-attachments/{$item->id}/brief.pdf", 'pdf');
    $update->attachments()->create([
        'file_name' => 'brief.pdf', 'file_path' => "board-comment-attachments/{$item->id}/brief.pdf",
        'extension' => 'pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 3,
    ]);

    $this->mock(BoardActivityLogger::class)->shouldReceive('logItem')->andThrow(new RuntimeException('Activity log is down'));

    duplicateRow($user, $board, $item, ['with_updates' => true])->assertServerError();

    expect(BoardItem::count())->toBe(1)
        ->and(BoardItemComment::count())->toBe(1)
        ->and(BoardItemCommentAttachment::count())->toBe(1)
        ->and($disk->allFiles(BoardItemUpdateDuplicator::ATTACHMENT_DIRECTORY))->toBe(["board-comment-attachments/{$item->id}/brief.pdf"]);
});

test('a retried request with the same request key does not duplicate twice', function () {
    [$board, $group, $user] = createDuplicateUpdatesBoard();
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Launch', 'position' => 0]);
    createDuplicateUpdate($item, $user, 'Once');

    $first = duplicateRow($user, $board, $item, ['with_updates' => true, 'request_key' => 'click-1'])->assertCreated();
    $second = duplicateRow($user, $board, $item, ['with_updates' => true, 'request_key' => 'click-1'])->assertCreated();

    expect($second->json('items.0.id'))->toBe($first->json('items.0.id'))
        ->and(BoardItem::where('name', 'Launch (copy)')->count())->toBe(1)
        ->and(BoardItemComment::count())->toBe(2);

    duplicateRow($user, $board, $item, ['request_key' => 'click-2'])->assertCreated();
    expect(BoardItem::where('name', 'Launch (copy)')->count())->toBe(2);
});

/** Stores a file on the app disk and attaches it to `$comment`. */
function attachDuplicateFile(BoardItemComment $comment, string $file_name, string $contents = 'file'): BoardItemCommentAttachment
{
    $path = "board-comment-attachments/{$comment->item_id}/{$file_name}";
    Storage::disk(config('filesystems.app_disk'))->put($path, $contents);

    return $comment->attachments()->create([
        'file_name' => $file_name,
        'file_path' => $path,
        'extension' => pathinfo($file_name, PATHINFO_EXTENSION),
        'mime_type' => 'application/octet-stream',
        'size_bytes' => strlen($contents),
    ]);
}

// ── Several rows, scopes and options ───────────────────────────────────────

test('duplicating several items at once gives each copy only its own updates', function () {
    [$board, $group, $user] = createDuplicateUpdatesBoard();
    $first = $board->items()->create(['group_id' => $group->id, 'name' => 'First', 'position' => 0]);
    $second = $board->items()->create(['group_id' => $group->id, 'name' => 'Second', 'position' => 1]);
    createDuplicateUpdate($first, $user, 'About first');
    createDuplicateUpdate($second, $user, 'About second one');
    createDuplicateUpdate($second, $user, 'About second two');

    $this->actingAs($user, 'api')
        ->postJson("/api/boards/{$board->id}/items/duplicate", ['item_ids' => [$second->id, $first->id], 'with_updates' => true])
        ->assertCreated()
        ->assertJsonCount(2, 'items')
        ->assertJsonPath('items.0.name', 'First (copy)')
        ->assertJsonPath('items.0.comment_count', 1)
        ->assertJsonPath('items.1.name', 'Second (copy)')
        ->assertJsonPath('items.1.comment_count', 2);

    expect(copyOf($first)->comments()->pluck('body')->all())->toBe(['About first'])
        ->and(copyOf($second)->comments()->orderBy('id')->pluck('body')->all())->toBe(['About second one', 'About second two']);
});

test('without subitems, only the item own updates are copied', function () {
    [$board, $group, $user] = createDuplicateUpdatesBoard();
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Launch', 'position' => 0]);
    $sub = $board->items()->create(['group_id' => $group->id, 'parent_id' => $item->id, 'name' => 'Design', 'position' => 0]);
    createDuplicateUpdate($item, $user, 'Parent update');
    createDuplicateUpdate($sub, $user, 'Subitem update');

    duplicateRow($user, $board, $item, ['with_updates' => true, 'with_subitems' => false])
        ->assertCreated()
        ->assertJsonPath('items.0.subitem_count', 0)
        ->assertJsonCount(0, 'items.0.children');

    expect(copyOf($item)->comments()->pluck('body')->all())->toBe(['Parent update'])
        ->and(BoardItemComment::where('body', 'Subitem update')->count())->toBe(1);
});

test('archived subitems and their updates are left out', function () {
    [$board, $group, $user] = createDuplicateUpdatesBoard();
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Launch', 'position' => 0]);
    $archived = $board->items()->create(['group_id' => $group->id, 'parent_id' => $item->id, 'name' => 'Old', 'position' => 0, 'is_archived' => true]);
    createDuplicateUpdate($archived, $user, 'Archived update');

    duplicateRow($user, $board, $item, ['with_updates' => true])->assertCreated();

    expect(copyOf($item)->children()->count())->toBe(0)
        ->and(BoardItemComment::where('body', 'Archived update')->count())->toBe(1);
});

// ── Thread content ─────────────────────────────────────────────────────────

test('replies of a deleted update and deleted replies are not copied', function () {
    [$board, $group, $user] = createDuplicateUpdatesBoard();
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Launch', 'position' => 0]);
    $kept = createDuplicateUpdate($item, $user, 'Kept');
    createDuplicateUpdate($item, $user, 'Kept reply', $kept);
    createDuplicateUpdate($item, $user, 'Deleted reply', $kept)->delete();
    $gone = createDuplicateUpdate($item, $user, 'Gone');
    createDuplicateUpdate($item, $user, 'Orphan reply', $gone);
    $gone->delete();

    duplicateRow($user, $board, $item, ['with_updates' => true])->assertCreated();

    $copied = copyOf($item)->comments()->withTrashed()->orderBy('id')->get();
    expect($copied->pluck('body')->all())->toBe(['Kept', 'Kept reply'])
        ->and($copied[1]->parent_id)->toBe($copied[0]->id);
});

test('files attached to replies are copied onto the copied reply', function () {
    [$board, $group, $user] = createDuplicateUpdatesBoard();
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Launch', 'position' => 0]);
    $update = createDuplicateUpdate($item, $user, 'Update');
    $reply = createDuplicateUpdate($item, $user, 'Reply with file', $update);
    attachDuplicateFile($reply, 'notes.txt', 'reply notes');

    duplicateRow($user, $board, $item, ['with_updates' => true])->assertCreated();

    $copied_reply = copyOf($item)->comments()->whereNotNull('parent_id')->sole();
    $attachment = $copied_reply->attachments()->sole();
    expect($attachment->file_name)->toBe('notes.txt')
        ->and(Storage::disk(config('filesystems.app_disk'))->get($attachment->file_path))->toBe('reply notes')
        ->and($attachment->file_path)->not->toBe("board-comment-attachments/{$item->id}/notes.txt");
});

test('automation updates, resolved threads and plain text bodies keep their state', function () {
    [$board, $group, $user] = createDuplicateUpdatesBoard();
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Launch', 'position' => 0]);
    createDuplicateUpdate($item, $user, '**Status** changed', null, [
        'user_id' => null,
        'sender_type' => Notification::SENDER_AUTOMATIONS,
    ]);
    createDuplicateUpdate($item, $user, 'Solved', null, [
        'resolved_at' => Carbon::parse('2026-05-06 09:00:00'),
        'resolved_by_id' => $user->id,
    ]);

    duplicateRow($user, $board, $item, ['with_updates' => true])->assertCreated();

    $copied = copyOf($item)->comments()->orderBy('id')->get();
    expect($copied[0]->sender_type)->toBe(Notification::SENDER_AUTOMATIONS)
        ->and($copied[0]->user_id)->toBeNull()
        ->and($copied[0]->text_body)->toBe('Status changed')
        ->and($copied[1]->resolved_at->toDateTimeString())->toBe('2026-05-06 09:00:00')
        ->and($copied[1]->resolved_by_id)->toBe($user->id);
});

test('seen by, notify picks and mentions only choices are copied', function () {
    [$board, $group, $user] = createDuplicateUpdatesBoard();
    $reader = User::factory()->create();
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Launch', 'position' => 0]);
    $update = createDuplicateUpdate($item, $user, 'Read me');
    BoardItemCommentView::create(['comment_id' => $update->id, 'user_id' => $reader->id]);
    BoardItemCommentNotify::create(['comment_id' => $update->id, 'user_id' => $reader->id]);
    BoardItemCommentMentionsOnly::create(['comment_id' => $update->id, 'user_id' => $reader->id]);

    duplicateRow($user, $board, $item, ['with_updates' => true])->assertCreated();

    $copied = copyOf($item)->comments()->sole();
    expect($copied->views()->pluck('user_id')->all())->toBe([$reader->id])
        ->and($copied->notifiedUsers()->pluck('user_id')->all())->toBe([$reader->id])
        ->and($copied->isMentionsOnlyFor($reader->id))->toBeTrue();
});

test('hundreds of reactions are all copied', function () {
    [$board, $group, $user] = createDuplicateUpdatesBoard();
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Launch', 'position' => 0]);
    $update = createDuplicateUpdate($item, $user, 'Popular');
    $fans = User::factory()->count(260)->create();
    foreach ($fans as $fan) {
        BoardItemCommentReaction::create(['comment_id' => $update->id, 'user_id' => $fan->id, 'emoji' => '👍']);
        BoardItemCommentReaction::create(['comment_id' => $update->id, 'user_id' => $fan->id, 'emoji' => '🎉']);
    }

    duplicateRow($user, $board, $item, ['with_updates' => true])->assertCreated();

    expect(copyOf($item)->comments()->sole()->reactions()->count())->toBe(520);
});

// ── How the copy shows up on the board ─────────────────────────────────────

test('the copy shows its updates counter and mention flag on the board', function () {
    [$board, $group, $user] = createDuplicateUpdatesBoard();
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Launch', 'position' => 0]);
    $update = createDuplicateUpdate($item, $user, 'Hey @me');
    BoardItemCommentMention::create(['comment_id' => $update->id, 'user_id' => $user->id]);
    attachDuplicateFile($update, 'brief.pdf');

    $copy_id = duplicateRow($user, $board, $item, ['with_updates' => true])
        ->assertCreated()
        ->assertJsonPath('items.0.comment_count', 1)
        ->assertJsonPath('items.0.attachment_count', 1)
        ->assertJsonPath('items.0.has_viewer_mention', true)
        ->json('items.0.id');

    $this->actingAs($user, 'api')->getJson("/api/boards/{$board->id}/items/comment-counts")
        ->assertOk()
        ->assertJsonPath("data.counts.{$item->id}", 1)
        ->assertJsonPath("data.counts.{$copy_id}", 1);

    $rows = collect($this->actingAs($user, 'api')->getJson("/api/boards/{$board->id}/items")->assertOk()->json('data'));
    expect($rows->firstWhere('id', $copy_id)['comment_count'])->toBe(1);
});

test('the Search box finds the copy through its copied updates', function () {
    [$board, $group, $user] = createDuplicateUpdatesBoard();
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Launch', 'position' => 0]);
    createDuplicateUpdate($item, $user, 'Pineapple budget');

    $copy_id = duplicateRow($user, $board, $item, ['with_updates' => true])->assertCreated()->json('items.0.id');

    $ids = $this->actingAs($user, 'api')->getJson("/api/boards/{$board->id}/items/update-matches?q=pineapple")->assertOk()->json('data');
    expect($ids)->toEqualCanonicalizing([$item->id, $copy_id]);
});

// ── Independence ───────────────────────────────────────────────────────────

test('deleting the original item keeps the copy updates and files', function () {
    [$board, $group, $user] = createDuplicateUpdatesBoard();
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Launch', 'position' => 0]);
    $update = createDuplicateUpdate($item, $user, 'Survives');
    attachDuplicateFile($update, 'brief.pdf', 'pdf body');

    duplicateRow($user, $board, $item, ['with_updates' => true])->assertCreated();
    $copy = copyOf($item);

    $this->actingAs($user, 'api')->deleteJson("/api/boards/{$board->id}/items/{$item->id}")->assertOk();
    // Remove the original rows for good, the way a cascade would.
    BoardItemComment::withTrashed()->where('item_id', $item->id)->forceDelete();

    $copied = $copy->comments()->sole();
    expect($copied->body)->toBe('Survives')
        ->and(Storage::disk(config('filesystems.app_disk'))->get($copied->attachments()->sole()->file_path))->toBe('pdf body');
});

test('removing a file from the original keeps the copy file', function () {
    [$board, $group, $user] = createDuplicateUpdatesBoard();
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Launch', 'position' => 0]);
    $update = createDuplicateUpdate($item, $user, 'Files');
    $original_file = attachDuplicateFile($update, 'brief.pdf', 'pdf body');

    duplicateRow($user, $board, $item, ['with_updates' => true])->assertCreated();
    app(CommentAttachmentService::class)->removeByIds($update, collect([$original_file->id]));

    $copied_file = copyOf($item)->comments()->sole()->attachments()->sole();
    $disk = Storage::disk(config('filesystems.app_disk'));
    expect($disk->exists($original_file->file_path))->toBeFalse()
        ->and($disk->get($copied_file->file_path))->toBe('pdf body');
});

test('liking and reacting on the copy does not touch the original', function () {
    [$board, $group, $user] = createDuplicateUpdatesBoard();
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Launch', 'position' => 0]);
    $update = createDuplicateUpdate($item, $user, 'Like me');

    duplicateRow($user, $board, $item, ['with_updates' => true])->assertCreated();
    $copy = copyOf($item);
    $copied = $copy->comments()->sole();

    $this->actingAs($user, 'api')->postJson("/api/boards/{$board->id}/items/{$copy->id}/comments/{$copied->id}/like")->assertSuccessful();
    $this->actingAs($user, 'api')->postJson("/api/boards/{$board->id}/items/{$copy->id}/comments/{$copied->id}/reactions", ['emoji' => '🔥'])->assertSuccessful();

    expect($copied->likes()->count())->toBe(1)
        ->and($update->likes()->count())->toBe(0)
        ->and($update->reactions()->count())->toBe(0);
});

// ── Access, validation and retries ─────────────────────────────────────────

test('a workspace viewer cannot duplicate with updates and nothing is copied', function () {
    [$board, $group, $user] = createDuplicateUpdatesBoard();
    $viewer = User::factory()->create();
    $board->workspace->users()->attach($viewer->id, ['role' => 'viewer']);
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Launch', 'position' => 0]);
    createDuplicateUpdate($item, $user, 'Private');

    duplicateRow($viewer, $board, $item, ['with_updates' => true])->assertForbidden();

    expect(BoardItem::count())->toBe(1)
        ->and(BoardItemComment::count())->toBe(1);
});

test('invalid duplicate options are rejected', function (array $options, string $field) {
    [$board, $group, $user] = createDuplicateUpdatesBoard();
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Launch', 'position' => 0]);

    duplicateRow($user, $board, $item, $options)->assertUnprocessable()->assertJsonValidationErrors($field);

    expect(BoardItem::count())->toBe(1);
})->with([
    'with_updates is not a boolean' => [['with_updates' => 'sometimes'], 'with_updates'],
    'request_key is too long' => [['request_key' => str_repeat('k', 65)], 'request_key'],
]);

test('the same request key from another user makes its own copy', function () {
    [$board, $group, $user] = createDuplicateUpdatesBoard();
    $teammate = User::factory()->create();
    $board->workspace->users()->attach($teammate->id, ['role' => 'member']);
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Launch', 'position' => 0]);

    $first = duplicateRow($user, $board, $item, ['request_key' => 'same-key'])->assertCreated()->json('items.0.id');
    $second = duplicateRow($teammate, $board, $item, ['request_key' => 'same-key'])->assertCreated()->json('items.0.id');

    expect($second)->not->toBe($first)
        ->and(BoardItem::where('name', 'Launch (copy)')->count())->toBe(2);
});

test('the activity log records the options of a duplicate without updates', function () {
    [$board, $group, $user] = createDuplicateUpdatesBoard();
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Launch', 'position' => 0]);
    createDuplicateUpdate($item, $user, 'Left behind');

    $copy_id = duplicateRow($user, $board, $item, ['with_subitems' => false])->assertCreated()->json('items.0.id');

    $meta = BoardActivityLog::where('action', BoardActivityLog::ACTION_ITEM_DUPLICATED)->sole()->meta;
    expect($meta['copy_item_id'])->toBe($copy_id)
        ->and($meta['with_subitems'])->toBeFalse()
        ->and($meta['with_updates'])->toBeFalse()
        ->and($meta['copied_update_count'])->toBe(0);
});

// ── Storage failures ───────────────────────────────────────────────────────

test('a failed file copy rolls everything back and removes the files already copied', function () {
    [$board, $group, $user] = createDuplicateUpdatesBoard();
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Launch', 'position' => 0]);
    $update = createDuplicateUpdate($item, $user, 'Files');
    attachDuplicateFile($update, 'first.pdf');
    attachDuplicateFile($update, 'second.pdf');

    // The first copy lands on the real fake disk, the second one fails like an S3 outage would.
    $disk_name = config('filesystems.app_disk');
    $fake = Storage::disk($disk_name);
    $copy_calls = 0;
    $failing = Mockery::mock(FilesystemAdapter::class, [$fake->getDriver(), $fake->getAdapter(), $fake->getConfig()])->makePartial();
    $failing->shouldReceive('copy')->andReturnUsing(function (string $from, string $to) use ($fake, &$copy_calls) {
        return ++$copy_calls === 1 ? $fake->copy($from, $to) : false;
    });
    Storage::set($disk_name, $failing);

    duplicateRow($user, $board, $item, ['with_updates' => true])->assertServerError();

    expect($copy_calls)->toBe(2)
        ->and(BoardItem::count())->toBe(1)
        ->and(BoardItemComment::count())->toBe(1)
        ->and(BoardItemCommentAttachment::count())->toBe(2)
        ->and($fake->allFiles(BoardItemUpdateDuplicator::ATTACHMENT_DIRECTORY))->toEqualCanonicalizing([
            "board-comment-attachments/{$item->id}/first.pdf",
            "board-comment-attachments/{$item->id}/second.pdf",
        ]);
});
