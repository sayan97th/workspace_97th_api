<?php

use App\Models\BoardGroup;
use App\Models\BoardItem;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceNavigationItem;
use Illuminate\Support\Carbon;

/*
 * Updates read like monday: the newest update first, pinned updates above
 * all of them, and replies inside a thread oldest first (a conversation).
 * Covers the item drawer feed and the board discussion feed.
 */

function createUpdateOrderBoard(): WorkspaceNavigationItem
{
    $workspace = Workspace::factory()->create();

    return WorkspaceNavigationItem::factory()->create([
        'workspace_id' => $workspace->id,
        'type' => WorkspaceNavigationItem::TYPE_LEAF,
        'parent_id' => null,
    ]);
}

function createUpdateOrderItem(): BoardItem
{
    $board = createUpdateOrderBoard();
    $group = BoardGroup::factory()->create(['board_id' => $board->id]);

    return $board->items()->create(['group_id' => $group->id, 'name' => 'Task', 'position' => 0]);
}

/** Creates an update on the given thread owner at a fixed time, so ordering never depends on the clock. */
function createUpdateAt($owner, User $author, string $body, string $created_at, array $extra = [])
{
    $comment = $owner->comments()->create(['user_id' => $author->id, 'body' => $body, ...$extra]);
    $comment->forceFill(['created_at' => Carbon::parse($created_at)])->save();

    return $comment;
}

afterEach(function () {
    Carbon::setTestNow();
});

describe('item updates', function () {
    test('updates are returned newest first', function () {
        $item = createUpdateOrderItem();
        $author = User::factory()->create();
        $first = createUpdateAt($item, $author, 'First', '2026-12-01 09:00:00');
        $second = createUpdateAt($item, $author, 'Second', '2026-12-02 09:00:00');
        $third = createUpdateAt($item, $author, 'Third', '2026-12-03 09:00:00');

        $ids = $this->actingAs($author, 'api')
            ->getJson("/api/boards/{$item->board_id}/items/{$item->id}/comments")
            ->assertOk()
            ->json('data.*.id');

        expect($ids)->toBe([$third->id, $second->id, $first->id]);
    });

    test('a newly posted update comes back first, above older updates', function () {
        $item = createUpdateOrderItem();
        $author = User::factory()->create();
        createUpdateAt($item, $author, 'Older', '2026-12-01 09:00:00');

        Carbon::setTestNow('2026-12-04 10:00:00');
        $new_id = $this->actingAs($author, 'api')
            ->postJson("/api/boards/{$item->board_id}/items/{$item->id}/comments", ['body' => 'Brand new'])
            ->assertCreated()
            ->json('comment.id');

        $this->actingAs($author, 'api')
            ->getJson("/api/boards/{$item->board_id}/items/{$item->id}/comments")
            ->assertOk()
            ->assertJsonPath('data.0.id', $new_id)
            ->assertJsonPath('data.0.body', 'Brand new');
    });

    test('pinned updates stay above newer unpinned updates, newest pinned first', function () {
        $item = createUpdateOrderItem();
        $author = User::factory()->create();
        $old_pinned = createUpdateAt($item, $author, 'Old pinned', '2026-12-01 09:00:00', ['pinned' => true]);
        $new_pinned = createUpdateAt($item, $author, 'New pinned', '2026-12-02 09:00:00', ['pinned' => true]);
        $older = createUpdateAt($item, $author, 'Older', '2026-12-03 09:00:00');
        $newest = createUpdateAt($item, $author, 'Newest', '2026-12-04 09:00:00');

        $ids = $this->actingAs($author, 'api')
            ->getJson("/api/boards/{$item->board_id}/items/{$item->id}/comments")
            ->assertOk()
            ->json('data.*.id');

        expect($ids)->toBe([$new_pinned->id, $old_pinned->id, $newest->id, $older->id]);
    });

    test('a new update lands below pinned updates', function () {
        $item = createUpdateOrderItem();
        $author = User::factory()->create();
        $pinned = createUpdateAt($item, $author, 'Pinned', '2026-12-01 09:00:00', ['pinned' => true]);

        Carbon::setTestNow('2026-12-04 10:00:00');
        $new_id = $this->actingAs($author, 'api')
            ->postJson("/api/boards/{$item->board_id}/items/{$item->id}/comments", ['body' => 'Brand new'])
            ->assertCreated()
            ->json('comment.id');

        $ids = $this->actingAs($author, 'api')
            ->getJson("/api/boards/{$item->board_id}/items/{$item->id}/comments")
            ->json('data.*.id');

        expect($ids)->toBe([$pinned->id, $new_id]);
    });

    test('pinning an older update moves it to the top and unpinning puts it back in date order', function () {
        $item = createUpdateOrderItem();
        $author = User::factory()->create();
        $older = createUpdateAt($item, $author, 'Older', '2026-12-01 09:00:00');
        $newer = createUpdateAt($item, $author, 'Newer', '2026-12-02 09:00:00');
        $url = "/api/boards/{$item->board_id}/items/{$item->id}/comments";

        $this->actingAs($author, 'api')->postJson("{$url}/{$older->id}/pin")->assertOk()->assertJsonPath('comment.pinned', true);
        expect($this->actingAs($author, 'api')->getJson($url)->json('data.*.id'))->toBe([$older->id, $newer->id]);

        $this->actingAs($author, 'api')->postJson("{$url}/{$older->id}/pin")->assertOk()->assertJsonPath('comment.pinned', false);
        expect($this->actingAs($author, 'api')->getJson($url)->json('data.*.id'))->toBe([$newer->id, $older->id]);
    });

    test('replies stay nested under their update and read oldest first', function () {
        $item = createUpdateOrderItem();
        $author = User::factory()->create();
        $update = createUpdateAt($item, $author, 'Update', '2026-12-01 09:00:00');
        $late_reply = createUpdateAt($item, $author, 'Late reply', '2026-12-03 09:00:00', ['parent_id' => $update->id]);
        $early_reply = createUpdateAt($item, $author, 'Early reply', '2026-12-02 09:00:00', ['parent_id' => $update->id]);

        $response = $this->actingAs($author, 'api')
            ->getJson("/api/boards/{$item->board_id}/items/{$item->id}/comments")
            ->assertOk()
            ->assertJsonCount(1, 'data');

        expect($response->json('data.0.replies.*.id'))->toBe([$early_reply->id, $late_reply->id]);
    });

    test('a new reply does not move its update above newer updates', function () {
        $item = createUpdateOrderItem();
        $author = User::factory()->create();
        $older = createUpdateAt($item, $author, 'Older', '2026-12-01 09:00:00');
        $newer = createUpdateAt($item, $author, 'Newer', '2026-12-02 09:00:00');
        $url = "/api/boards/{$item->board_id}/items/{$item->id}/comments";

        Carbon::setTestNow('2026-12-04 10:00:00');
        $this->actingAs($author, 'api')
            ->postJson($url, ['body' => 'Reply on the older one', 'parent_id' => $older->id])
            ->assertCreated();

        expect($this->actingAs($author, 'api')->getJson($url)->json('data.*.id'))->toBe([$newer->id, $older->id]);
    });
});

describe('board discussion updates', function () {
    test('updates are returned newest first with pinned updates on top', function () {
        $board = createUpdateOrderBoard();
        $author = User::factory()->create();
        $pinned = createUpdateAt($board, $author, 'Pinned', '2026-12-01 09:00:00', ['pinned' => true]);
        $older = createUpdateAt($board, $author, 'Older', '2026-12-02 09:00:00');
        $newest = createUpdateAt($board, $author, 'Newest', '2026-12-03 09:00:00');

        $ids = $this->actingAs($author, 'api')
            ->getJson("/api/boards/{$board->id}/comments")
            ->assertOk()
            ->json('data.*.id');

        expect($ids)->toBe([$pinned->id, $newest->id, $older->id]);
    });

    test('a newly posted update comes back first under the pinned ones', function () {
        $board = createUpdateOrderBoard();
        $author = User::factory()->create();
        $pinned = createUpdateAt($board, $author, 'Pinned', '2026-12-01 09:00:00', ['pinned' => true]);
        $older = createUpdateAt($board, $author, 'Older', '2026-12-02 09:00:00');

        Carbon::setTestNow('2026-12-04 10:00:00');
        $new_id = $this->actingAs($author, 'api')
            ->postJson("/api/boards/{$board->id}/comments", ['body' => 'Brand new'])
            ->assertCreated()
            ->json('comment.id');

        $ids = $this->actingAs($author, 'api')->getJson("/api/boards/{$board->id}/comments")->json('data.*.id');

        expect($ids)->toBe([$pinned->id, $new_id, $older->id]);
    });
});
