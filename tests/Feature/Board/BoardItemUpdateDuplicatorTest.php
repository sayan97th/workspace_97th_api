<?php

use App\Models\BoardGroup;
use App\Models\BoardItem;
use App\Models\BoardItemComment;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceNavigationItem;
use App\Services\Board\BoardItemUpdateDuplicator;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * BoardItemUpdateDuplicator on its own, without the HTTP layer: what
 * `duplicate()` returns and how `transaction()` cleans up after itself.
 */
function createDuplicatorItems(): array
{
    $workspace = Workspace::factory()->create();
    $board = WorkspaceNavigationItem::factory()->create([
        'workspace_id' => $workspace->id,
        'type' => WorkspaceNavigationItem::TYPE_LEAF,
        'parent_id' => null,
    ]);
    $group = BoardGroup::factory()->create(['board_id' => $board->id]);
    $original = $board->items()->create(['group_id' => $group->id, 'name' => 'Original', 'position' => 0]);
    $copy = $board->items()->create(['group_id' => $group->id, 'name' => 'Copy', 'position' => 1]);

    return [$board, $group, $original, $copy, User::factory()->create()];
}

function createDuplicatorComment(BoardItem $item, User $author, string $body, ?BoardItemComment $parent = null): BoardItemComment
{
    return BoardItemComment::create(['item_id' => $item->id, 'parent_id' => $parent?->id, 'user_id' => $author->id, 'body' => $body]);
}

function attachDuplicatorFile(BoardItemComment $comment, string $file_name): void
{
    $path = "board-comment-attachments/{$comment->item_id}/{$file_name}";
    Storage::disk(config('filesystems.app_disk'))->put($path, $file_name);
    $comment->attachments()->create([
        'file_name' => $file_name, 'file_path' => $path, 'extension' => 'pdf',
        'mime_type' => 'application/pdf', 'size_bytes' => 1,
    ]);
}

beforeEach(function () {
    Storage::fake(config('filesystems.app_disk'));
    $this->duplicator = app(BoardItemUpdateDuplicator::class);
});

test('an item without updates copies nothing and returns zero', function () {
    [, , $original, $copy] = createDuplicatorItems();

    expect($this->duplicator->duplicate($original, $copy))->toBe(0)
        ->and($copy->comments()->count())->toBe(0);
});

test('duplicate returns how many updates and replies were copied', function () {
    [, , $original, $copy, $user] = createDuplicatorItems();
    $update = createDuplicatorComment($original, $user, 'Update');
    createDuplicatorComment($original, $user, 'Reply one', $update);
    createDuplicatorComment($original, $user, 'Reply two', $update);

    expect($this->duplicator->duplicate($original, $copy))->toBe(3);
});

test('duplicating twice onto two copies keeps each copy thread separate', function () {
    [$board, $group, $original, $copy, $user] = createDuplicatorItems();
    $second_copy = $board->items()->create(['group_id' => $group->id, 'name' => 'Second copy', 'position' => 2]);
    $update = createDuplicatorComment($original, $user, 'Update');
    createDuplicatorComment($original, $user, 'Reply', $update);

    $this->duplicator->duplicate($original, $copy);
    $this->duplicator->duplicate($original, $second_copy);

    foreach ([$copy, $second_copy] as $target) {
        $comments = $target->comments()->get();
        $root = $comments->firstWhere('parent_id', null);
        expect($comments)->toHaveCount(2)
            ->and($comments->firstWhere('body', 'Reply')->parent_id)->toBe($root->id);
    }
});

test('transaction returns what its callback returns', function () {
    expect($this->duplicator->transaction(fn () => [7, 8]))->toBe([7, 8]);
});

test('transaction keeps the copied files when it succeeds', function () {
    [, , $original, $copy, $user] = createDuplicatorItems();
    attachDuplicatorFile(createDuplicatorComment($original, $user, 'Files'), 'brief.pdf');

    $this->duplicator->transaction(fn () => $this->duplicator->duplicate($original, $copy));

    $file_path = $copy->comments()->sole()->attachments()->sole()->file_path;
    expect(Storage::disk(config('filesystems.app_disk'))->exists($file_path))->toBeTrue();
});

test('transaction rolls back the rows and deletes the copied files when its callback fails', function () {
    [, , $original, $copy, $user] = createDuplicatorItems();
    attachDuplicatorFile(createDuplicatorComment($original, $user, 'Files'), 'brief.pdf');
    $copy_folder = BoardItemUpdateDuplicator::ATTACHMENT_DIRECTORY."/{$copy->id}";

    expect(fn () => $this->duplicator->transaction(function () use ($original, $copy, $copy_folder) {
        $this->duplicator->duplicate($original, $copy);
        expect(Storage::disk(config('filesystems.app_disk'))->allFiles($copy_folder))->toHaveCount(1);
        throw new RuntimeException('Something after the copy failed');
    }))->toThrow(RuntimeException::class, 'Something after the copy failed');

    expect($copy->comments()->count())->toBe(0)
        ->and(Storage::disk(config('filesystems.app_disk'))->allFiles($copy_folder))->toBe([]);
});

test('a failed transaction never deletes the files of an earlier successful one', function () {
    [$board, $group, $original, $copy, $user] = createDuplicatorItems();
    $second_copy = $board->items()->create(['group_id' => $group->id, 'name' => 'Second copy', 'position' => 2]);
    attachDuplicatorFile(createDuplicatorComment($original, $user, 'Files'), 'brief.pdf');
    $disk = Storage::disk(config('filesystems.app_disk'));

    $this->duplicator->transaction(fn () => $this->duplicator->duplicate($original, $copy));
    $kept_path = $copy->comments()->sole()->attachments()->sole()->file_path;

    try {
        $this->duplicator->transaction(function () use ($original, $second_copy) {
            $this->duplicator->duplicate($original, $second_copy);
            throw new RuntimeException('Second duplicate failed');
        });
    } catch (RuntimeException) {
        // Expected, the point is what is left on the disk.
    }

    expect($disk->exists($kept_path))->toBeTrue()
        ->and($disk->allFiles(BoardItemUpdateDuplicator::ATTACHMENT_DIRECTORY."/{$second_copy->id}"))->toBe([]);
});

test('a missing attachment file is logged and skipped', function () {
    [, , $original, $copy, $user] = createDuplicatorItems();
    $comment = createDuplicatorComment($original, $user, 'Files');
    $comment->attachments()->create([
        'file_name' => 'gone.pdf', 'file_path' => 'board-comment-attachments/0/gone.pdf',
        'extension' => 'pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 1,
    ]);
    Log::spy();

    expect($this->duplicator->duplicate($original, $copy))->toBe(1);

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => str_contains($message, 'missing update attachment')
        && $context['file_path'] === 'board-comment-attachments/0/gone.pdf');
    expect($copy->comments()->sole()->attachments()->count())->toBe(0);
});

test('file extensions are kept on the copied files', function () {
    [, , $original, $copy, $user] = createDuplicatorItems();
    attachDuplicatorFile(createDuplicatorComment($original, $user, 'Files'), 'brief.pdf');

    $this->duplicator->duplicate($original, $copy);

    expect($copy->comments()->sole()->attachments()->sole()->file_path)
        ->toMatch("#^board-comment-attachments/{$copy->id}/[0-9a-f-]{36}\\.pdf$#");
});
