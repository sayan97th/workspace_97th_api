<?php

use App\Events\FeedUnreadCountChanged;
use App\Models\BoardComment;
use App\Models\BoardGroup;
use App\Models\BoardItem;
use App\Models\BoardItemComment;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceNavigationItem;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;

/** An item on a fresh board whose workspace holds every given member. */
function createUnreadSyncItem(User ...$members): BoardItem
{
    $workspace = Workspace::factory()->create();
    foreach ($members as $member) {
        $workspace->users()->attach($member->id, ['role' => 'member']);
    }

    $board = WorkspaceNavigationItem::factory()->create([
        'workspace_id' => $workspace->id,
        'type' => WorkspaceNavigationItem::TYPE_LEAF,
        'parent_id' => null,
    ]);
    $group = BoardGroup::factory()->create(['board_id' => $board->id]);

    return $board->items()->create(['group_id' => $group->id, 'name' => 'Launch plan', 'position' => 0]);
}

/** A thread by `$viewer` with `$reply_count` replies by `$teammate`, each one unread for the viewer. */
function createUnreadSyncThread(BoardItem $item, User $viewer, User $teammate, int $reply_count): BoardItemComment
{
    $root = BoardItemComment::create(['item_id' => $item->id, 'user_id' => $viewer->id, 'body' => 'Kickoff', 'parent_id' => null]);
    foreach (range(1, $reply_count) as $index) {
        BoardItemComment::create(['item_id' => $item->id, 'user_id' => $teammate->id, 'body' => "Reply {$index}", 'parent_id' => $root->id]);
    }

    return $root;
}

/** The counts pushed to `$user`, oldest first. */
function pushedUnreadCounts(User $user): array
{
    return Event::dispatched(FeedUnreadCountChanged::class)
        ->map(fn (array $call) => $call[0])
        ->filter(fn (FeedUnreadCountChanged $event) => $event->user_id === $user->id)
        ->map(fn (FeedUnreadCountChanged $event) => $event->unread_count)
        ->values()
        ->all();
}

beforeEach(function () {
    Event::fake([FeedUnreadCountChanged::class]);
});

test('the event goes to the viewer private feed channel as feed_unread_count', function () {
    $event = new FeedUnreadCountChanged(7, 3);

    expect($event->broadcastOn()[0]->name)->toBe('private-feed.7')
        ->and($event->broadcastAs())->toBe('feed_unread_count')
        ->and($event->broadcastWith())->toBe(['unread_count' => 3]);
});

test('closing a thread pushes the lower count, closing it again pushes nothing', function () {
    $viewer = User::factory()->create();
    $teammate = User::factory()->create();
    $item = createUnreadSyncItem($viewer, $teammate);
    $first = createUnreadSyncThread($item, $viewer, $teammate, 2);
    createUnreadSyncThread($item, $viewer, $teammate, 1);

    $this->actingAs($viewer, 'api');
    expect($this->getJson('/api/feed/unread-count')->json('data.unread_count'))->toBe(3);

    $this->postJson("/api/feed/updates/ic-{$first->id}/seen", ['thread' => true])->assertOk();
    $this->postJson("/api/feed/updates/ic-{$first->id}/seen", ['thread' => true])->assertOk();

    expect(pushedUnreadCounts($viewer))->toBe([1]);
});

test('mark all as read pushes zero and undo pushes the count back', function () {
    $viewer = User::factory()->create();
    $teammate = User::factory()->create();
    $item = createUnreadSyncItem($viewer, $teammate);
    $root = createUnreadSyncThread($item, $viewer, $teammate, 2);

    $this->actingAs($viewer, 'api');
    $this->postJson('/api/feed/updates/read-all?tab=all&unread=1')->assertOk()->assertJsonPath('data.unread_count', 0);
    $this->deleteJson("/api/feed/updates/ic-{$root->id}/seen", ['thread' => true])->assertOk();

    expect(pushedUnreadCounts($viewer))->toBe([0, 2]);
});

test('a seen toggle in the item drawer reaches the inbox bubble', function () {
    $viewer = User::factory()->create();
    $teammate = User::factory()->create();
    $item = createUnreadSyncItem($viewer, $teammate);
    $root = createUnreadSyncThread($item, $viewer, $teammate, 1);
    $reply = $root->replies()->first();

    $this->actingAs($viewer, 'api')
        ->postJson("/api/boards/{$item->board_id}/items/{$item->id}/comments/{$reply->id}/seen")
        ->assertOk();

    expect(pushedUnreadCounts($viewer))->toBe([0]);
});

test('hiding a board pushes the count without it', function () {
    $viewer = User::factory()->create();
    $teammate = User::factory()->create();
    $item = createUnreadSyncItem($viewer, $teammate);
    createUnreadSyncThread($item, $viewer, $teammate, 2);

    $this->actingAs($viewer, 'api');
    $this->postJson('/api/feed/hidden-boards', ['board_id' => $item->board_id])->assertCreated();
    $this->deleteJson("/api/feed/hidden-boards/{$item->board_id}")->assertOk();

    expect(pushedUnreadCounts($viewer))->toBe([0, 2]);
});

test('deleting a reply updates the count of the person it was waiting for', function () {
    $viewer = User::factory()->create();
    $teammate = User::factory()->create();
    $item = createUnreadSyncItem($viewer, $teammate);
    $root = createUnreadSyncThread($item, $viewer, $teammate, 1);
    $reply = $root->replies()->first();

    $this->actingAs($teammate, 'api')->deleteJson("/api/feed/updates/ic-{$reply->id}")->assertOk();
    $this->actingAs($teammate, 'api')->postJson("/api/feed/updates/ic-{$reply->id}/restore")->assertOk();

    expect(pushedUnreadCounts($viewer))->toBe([0, 1]);
});

test('mark all with nothing left to read pushes nothing', function () {
    $viewer = User::factory()->create();
    createUnreadSyncItem($viewer);

    $this->actingAs($viewer, 'api')->postJson('/api/feed/updates/read-all?tab=all')->assertOk()->assertJsonPath('data.marked_count', 0);

    expect(pushedUnreadCounts($viewer))->toBe([]);
});

test('Close All on one board pushes the count the other boards still hold', function () {
    $viewer = User::factory()->create();
    $teammate = User::factory()->create();
    $first_item = createUnreadSyncItem($viewer, $teammate);
    $second_item = createUnreadSyncItem($viewer, $teammate);
    createUnreadSyncThread($first_item, $viewer, $teammate, 2);
    createUnreadSyncThread($second_item, $viewer, $teammate, 1);

    $this->actingAs($viewer, 'api')
        ->postJson("/api/feed/updates/read-all?tab=all&board_id={$first_item->board_id}")
        ->assertOk()
        ->assertJsonPath('data.unread_count', 1);

    expect(pushedUnreadCounts($viewer))->toBe([1]);
});

test('undo the last close pushes the count with only the reopened rows', function () {
    $viewer = User::factory()->create();
    $teammate = User::factory()->create();
    $item = createUnreadSyncItem($viewer, $teammate);
    $root = createUnreadSyncThread($item, $viewer, $teammate, 3);
    $already_read = $root->replies()->first();
    $already_read->views()->create(['user_id' => $viewer->id]);

    $this->actingAs($viewer, 'api');
    $closed = $this->postJson("/api/feed/updates/ic-{$root->id}/seen", ['thread' => true])->assertOk()->json('meta.closed_comment_ids');
    $this->deleteJson("/api/feed/updates/ic-{$root->id}/seen", ['thread' => true, 'comment_ids' => $closed])->assertOk();

    expect($closed)->not->toContain($already_read->id)
        ->and(pushedUnreadCounts($viewer))->toBe([0, 2]);
});

test('a seen toggle in the board discussion drawer reaches the inbox bubble both ways', function () {
    $viewer = User::factory()->create();
    $teammate = User::factory()->create();
    $board = createUnreadSyncItem($viewer, $teammate)->board;
    $root = BoardComment::create(['board_id' => $board->id, 'user_id' => $viewer->id, 'body' => 'Weekly sync']);
    $reply = BoardComment::create(['board_id' => $board->id, 'user_id' => $teammate->id, 'body' => 'Notes added', 'parent_id' => $root->id]);

    $this->actingAs($viewer, 'api');
    $this->postJson("/api/boards/{$board->id}/comments/{$reply->id}/seen")->assertOk();
    $this->postJson("/api/boards/{$board->id}/comments/{$reply->id}/seen")->assertOk();

    expect(pushedUnreadCounts($viewer))->toBe([0, 1]);
});

test('deleting an item drawer update reaches everyone it mentioned, a bystander is never pushed', function () {
    $author = User::factory()->create();
    $mentioned = User::factory()->create();
    $bystander = User::factory()->create();
    $item = createUnreadSyncItem($author, $mentioned, $bystander);
    $update = BoardItemComment::create(['item_id' => $item->id, 'user_id' => $author->id, 'body' => 'Heads up', 'parent_id' => null]);
    $update->mentions()->create(['user_id' => $mentioned->id]);

    $this->actingAs($author, 'api');
    $this->deleteJson("/api/boards/{$item->board_id}/items/{$item->id}/comments/{$update->id}")->assertOk();
    $this->postJson("/api/boards/{$item->board_id}/items/{$item->id}/comments/{$update->id}/restore")->assertOk();

    expect(pushedUnreadCounts($mentioned))->toBe([0, 1])
        ->and(pushedUnreadCounts($bystander))->toBe([]);
});

test('deleting a thread pushes the people mentioned in its replies a count that matches their inbox', function () {
    $author = User::factory()->create();
    $teammate = User::factory()->create();
    $mentioned = User::factory()->create();
    $item = createUnreadSyncItem($author, $teammate, $mentioned);
    $root = BoardItemComment::create(['item_id' => $item->id, 'user_id' => $author->id, 'body' => 'Plan', 'parent_id' => null]);
    $reply = BoardItemComment::create(['item_id' => $item->id, 'user_id' => $teammate->id, 'body' => 'Looping in', 'parent_id' => $root->id]);
    $reply->mentions()->create(['user_id' => $mentioned->id]);

    $this->actingAs($author, 'api')->deleteJson("/api/feed/updates/ic-{$root->id}")->assertOk();

    // The reply stays in the mentioned person's inbox as its own card, so it still counts until they close it.
    $this->actingAs($mentioned, 'api');
    $unread_cards = collect($this->getJson('/api/feed/updates?tab=all&unread=1')->assertOk()->json('data'));
    $count = $this->getJson('/api/feed/unread-count')->json('data.unread_count');

    expect(pushedUnreadCounts($mentioned))->toBe([$count])
        ->and($unread_cards->pluck('id')->all())->toBe(["ic-{$reply->id}"])
        ->and(pushedUnreadCounts($author))->toBe([0]);

    $this->postJson("/api/feed/updates/ic-{$reply->id}/seen", ['thread' => true])->assertOk();
    expect(pushedUnreadCounts($mentioned))->toBe([$count, 0]);
});

test('reading an update pushes only to the reader, never to the other people on the thread', function () {
    $viewer = User::factory()->create();
    $teammate = User::factory()->create();
    $item = createUnreadSyncItem($viewer, $teammate);
    $root = createUnreadSyncThread($item, $viewer, $teammate, 1);

    $this->actingAs($viewer, 'api')->postJson("/api/feed/updates/ic-{$root->id}/seen", ['thread' => true])->assertOk();

    expect(pushedUnreadCounts($teammate))->toBe([]);
});

test('only the owner may listen on a feed channel', function () {
    $owner = User::factory()->create();
    $intruder = User::factory()->create();
    $authorize = Broadcast::driver()->getChannels()->get('feed.{user_id}');

    expect($authorize($owner, (string) $owner->id))->toBeTrue()
        ->and($authorize($intruder, (string) $owner->id))->toBeFalse();
});
