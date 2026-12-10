<?php

use App\Models\BoardGroup;
use App\Models\BoardItem;
use App\Models\BoardItemComment;
use App\Models\User;
use App\Models\WorkspaceNavigationItem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/*
 * The item drawer and the board discussion drawer filter and sort their
 * updates on the client: the "Search | Filter" line above the composer reads
 * the thread the comments endpoint already returned (author, body,
 * created_at, pinned, is_resolved, bookmarked_by_me, mentioned_user_ids,
 * attachments and replies). These tests pin that contract, so the Search,
 * Person, Pinned, Bookmarked, With files, Mentions me, Hide resolved and sort
 * options keep working without a request of their own.
 */

/** The fields of one update or reply that the client side filters read. */
const UPDATE_FILTER_FIELDS = [
    'id',
    'parent_id',
    'author' => ['id', 'full_name'],
    'body',
    'created_at',
    'pinned',
    'is_resolved',
    'bookmarked_by_me',
    'mentioned_user_ids',
    'attachments',
];

/**
 * @return array{0: WorkspaceNavigationItem, 1: BoardItem, 2: User, 3: User}
 */
function createUpdatesFilterItem(): array
{
    $board = WorkspaceNavigationItem::factory()->create([
        'type' => WorkspaceNavigationItem::TYPE_LEAF,
        'parent_id' => null,
    ]);
    $group = BoardGroup::factory()->create(['board_id' => $board->id]);
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Task', 'position' => 0]);

    $author = User::factory()->create();
    $teammate = User::factory()->create();
    addBoardMembers($board, $author, $teammate);

    return [$board, $item, $author, $teammate];
}

/** Writes an update posted at a given time. `created_at` is not mass assignable, so it is forced. */
function createDatedUpdate(BoardItem $item, User $author, string $body, DateTimeInterface $created_at): BoardItemComment
{
    $update = $item->comments()->create(['user_id' => $author->id, 'body' => $body]);
    $update->forceFill(['created_at' => $created_at])->save();

    return $update;
}

function itemCommentsUrl(BoardItem $item, string $suffix = ''): string
{
    return "/api/boards/{$item->board_id}/items/{$item->id}/comments{$suffix}";
}

describe('item updates', function () {
    test('every update and reply carries the fields the Search and Filter menu read', function () {
        [, $item, $author, $teammate] = createUpdatesFilterItem();
        $update_id = $this->actingAs($author, 'api')->postJson(itemCommentsUrl($item), ['body' => 'Budget review'])->assertCreated()->json('comment.id');
        $this->actingAs($teammate, 'api')->postJson(itemCommentsUrl($item), ['body' => 'Looks good', 'parent_id' => $update_id])->assertCreated();

        $this->actingAs($author, 'api')->getJson(itemCommentsUrl($item))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonStructure(['data' => ['*' => [...UPDATE_FILTER_FIELDS, 'replies' => ['*' => UPDATE_FILTER_FIELDS]]]])
            ->assertJsonPath('data.0.author.id', $author->id)
            ->assertJsonPath('data.0.body', 'Budget review')
            ->assertJsonPath('data.0.replies.0.author.id', $teammate->id)
            ->assertJsonPath('data.0.replies.0.body', 'Looks good');
    });

    test('the thread comes back whole in one response, so filtering on the client sees every update', function () {
        [, $item, $author] = createUpdatesFilterItem();
        foreach (range(1, 60) as $index) {
            $item->comments()->create(['user_id' => $author->id, 'body' => "Update {$index}"]);
        }

        $this->actingAs($author, 'api')->getJson(itemCommentsUrl($item))
            ->assertOk()
            ->assertJsonCount(60, 'data');
    });

    test('a pinned update is flagged and listed first, for the Pinned option and the pinned section', function () {
        [, $item, $author] = createUpdatesFilterItem();
        $older = createDatedUpdate($item, $author, 'Older', now()->subDay());
        $item->comments()->create(['user_id' => $author->id, 'body' => 'Newer']);

        $this->actingAs($author, 'api')->postJson(itemCommentsUrl($item, "/{$older->id}/pin"))
            ->assertOk()
            ->assertJsonPath('comment.pinned', true);

        $this->actingAs($author, 'api')->getJson(itemCommentsUrl($item))
            ->assertOk()
            ->assertJsonPath('data.0.id', $older->id)
            ->assertJsonPath('data.0.pinned', true)
            ->assertJsonPath('data.1.pinned', false);
    });

    test('a resolved update is flagged, for the Hide resolved option, and reopening clears it', function () {
        [, $item, $author] = createUpdatesFilterItem();
        $update = $item->comments()->create(['user_id' => $author->id, 'body' => 'Fix the header']);

        $this->actingAs($author, 'api')->postJson(itemCommentsUrl($item, "/{$update->id}/resolve"))->assertOk()->assertJsonPath('comment.is_resolved', true);
        $this->actingAs($author, 'api')->getJson(itemCommentsUrl($item))->assertJsonPath('data.0.is_resolved', true);

        $this->actingAs($author, 'api')->postJson(itemCommentsUrl($item, "/{$update->id}/resolve"))->assertOk()->assertJsonPath('comment.is_resolved', false);
        $this->actingAs($author, 'api')->getJson(itemCommentsUrl($item))->assertJsonPath('data.0.is_resolved', false);
    });

    test('bookmarks are per viewer, on updates and on replies, for the Bookmarked option', function () {
        [, $item, $author, $teammate] = createUpdatesFilterItem();
        $update = $item->comments()->create(['user_id' => $author->id, 'body' => 'Kickoff notes']);
        $reply = $item->comments()->create(['user_id' => $teammate->id, 'body' => 'Thanks', 'parent_id' => $update->id]);

        $this->actingAs($author, 'api')->postJson(itemCommentsUrl($item, "/{$update->id}/bookmark"))->assertOk()->assertJsonPath('comment.bookmarked_by_me', true);
        $this->actingAs($teammate, 'api')->postJson(itemCommentsUrl($item, "/{$reply->id}/bookmark"))->assertOk();

        $this->actingAs($author, 'api')->getJson(itemCommentsUrl($item))
            ->assertJsonPath('data.0.bookmarked_by_me', true)
            ->assertJsonPath('data.0.replies.0.bookmarked_by_me', false);

        $this->actingAs($teammate, 'api')->getJson(itemCommentsUrl($item))
            ->assertJsonPath('data.0.bookmarked_by_me', false)
            ->assertJsonPath('data.0.replies.0.bookmarked_by_me', true);
    });

    test('mentions are listed on the update and on each reply, for the Mentions me option', function () {
        [, $item, $author, $teammate] = createUpdatesFilterItem();
        $update_id = $this->actingAs($author, 'api')->postJson(itemCommentsUrl($item), ['body' => 'Plain update'])->json('comment.id');
        $this->actingAs($author, 'api')->postJson(itemCommentsUrl($item), [
            'body' => 'Can you check @'.$teammate->full_name,
            'parent_id' => $update_id,
            'mentioned_user_ids' => [$teammate->id],
        ])->assertCreated();

        $this->actingAs($teammate, 'api')->getJson(itemCommentsUrl($item))
            ->assertOk()
            ->assertJsonCount(0, 'data.0.mentioned_user_ids')
            ->assertJsonPath('data.0.replies.0.mentioned_user_ids', [$teammate->id]);
    });

    test('files uploaded with an update are listed on it, for the With files option', function () {
        Storage::fake('public');
        [, $item, $author] = createUpdatesFilterItem();
        $this->actingAs($author, 'api')->post(
            itemCommentsUrl($item),
            ['body' => 'Spec attached', 'attachments' => [UploadedFile::fake()->create('spec.pdf', 50, 'application/pdf')]],
            ['Accept' => 'application/json']
        )->assertCreated();
        createDatedUpdate($item, $author, 'No files here', now()->subHour());

        $threads = collect($this->actingAs($author, 'api')->getJson(itemCommentsUrl($item))->assertOk()->json('data'))->keyBy('body');

        expect($threads['Spec attached']['attachments'])->toHaveCount(1)
            ->and($threads['Spec attached']['attachments'][0]['file_name'])->toBe('spec.pdf')
            ->and($threads['No files here']['attachments'])->toHaveCount(0);
    });

    test('created_at is an ISO timestamp, so newest first and oldest first can sort the thread', function () {
        [, $item, $author] = createUpdatesFilterItem();
        createDatedUpdate($item, $author, 'First', now()->subDays(2));
        createDatedUpdate($item, $author, 'Second', now()->subDay());

        $dates = collect($this->actingAs($author, 'api')->getJson(itemCommentsUrl($item))->json('data'))->pluck('created_at', 'body');

        expect(strtotime($dates['First']))->not->toBeFalse()
            ->and(strtotime($dates['First']))->toBeLessThan(strtotime($dates['Second']));
    });
});

describe('board discussion updates', function () {
    test('the board thread carries the same filter fields, with per viewer bookmarks', function () {
        Storage::fake('public');
        [$board, , $author, $teammate] = createUpdatesFilterItem();
        $url = "/api/boards/{$board->id}/comments";

        $update_id = $this->actingAs($author, 'api')->post(
            $url,
            [
                'body' => 'Weekly sync @'.$teammate->full_name,
                'mentioned_user_ids' => [$teammate->id],
                'attachments' => [UploadedFile::fake()->create('agenda.pdf', 20, 'application/pdf')],
            ],
            ['Accept' => 'application/json']
        )->assertCreated()->json('comment.id');

        $this->actingAs($teammate, 'api')->postJson($url, ['body' => 'Joining', 'parent_id' => $update_id])->assertCreated();
        $this->actingAs($author, 'api')->postJson("{$url}/{$update_id}/pin")->assertOk();
        $this->actingAs($author, 'api')->postJson("{$url}/{$update_id}/resolve")->assertOk();
        $this->actingAs($author, 'api')->postJson("{$url}/{$update_id}/bookmark")->assertOk();

        $this->actingAs($author, 'api')->getJson($url)
            ->assertOk()
            ->assertJsonStructure(['data' => ['*' => [...UPDATE_FILTER_FIELDS, 'replies' => ['*' => UPDATE_FILTER_FIELDS]]]])
            ->assertJsonPath('data.0.pinned', true)
            ->assertJsonPath('data.0.is_resolved', true)
            ->assertJsonPath('data.0.bookmarked_by_me', true)
            ->assertJsonPath('data.0.mentioned_user_ids', [$teammate->id])
            ->assertJsonCount(1, 'data.0.attachments')
            ->assertJsonPath('data.0.replies.0.author.id', $teammate->id);

        $this->actingAs($teammate, 'api')->getJson($url)->assertJsonPath('data.0.bookmarked_by_me', false);
    });
});
