<?php

use App\Models\BoardComment;
use App\Models\BoardGroup;
use App\Models\BoardItem;
use App\Models\BoardItemComment;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceNavigationItem;
use App\Services\Feed\FeedUnreadCounter;

// What the inbox red bubble counts: unread updates that concern the viewer (they were
// mentioned, or someone replied to their update), never their own posts, never hidden boards.

/** A board in a fresh workspace that holds every given member. */
function unreadCounterBoard(User ...$members): WorkspaceNavigationItem
{
    $workspace = Workspace::factory()->create();
    foreach ($members as $member) {
        $workspace->users()->attach($member->id, ['role' => 'member']);
    }

    return WorkspaceNavigationItem::factory()->create([
        'workspace_id' => $workspace->id,
        'type' => WorkspaceNavigationItem::TYPE_LEAF,
        'parent_id' => null,
    ]);
}

function unreadCounterItem(WorkspaceNavigationItem $board): BoardItem
{
    $group = BoardGroup::factory()->create(['board_id' => $board->id]);

    return $board->items()->create(['group_id' => $group->id, 'name' => 'Launch plan', 'position' => 0]);
}

/** An item update, `@mentioning` whoever is in `$mentioned`. */
function unreadCounterPost(BoardItem $item, User $author, ?BoardItemComment $parent = null, array $mentioned = [], array $attributes = []): BoardItemComment
{
    $comment = BoardItemComment::create([
        'item_id' => $item->id,
        'user_id' => $author->id,
        'body' => 'Update',
        'parent_id' => $parent?->id,
        ...$attributes,
    ]);
    foreach ($mentioned as $user) {
        $comment->mentions()->create(['user_id' => $user->id]);
    }

    return $comment;
}

function unreadCount(User $user): int
{
    return app(FeedUnreadCounter::class)->count($user);
}

test('a mention by a teammate counts, a plain teammate update does not', function () {
    [$viewer, $teammate] = User::factory()->count(2)->create();
    $item = unreadCounterItem(unreadCounterBoard($viewer, $teammate));

    unreadCounterPost($item, $teammate, mentioned: [$viewer]);
    unreadCounterPost($item, $teammate);

    expect(unreadCount($viewer))->toBe(1);
});

test('a reply to the viewer update counts, a reply to someone else does not', function () {
    [$viewer, $teammate, $other] = User::factory()->count(3)->create();
    $item = unreadCounterItem(unreadCounterBoard($viewer, $teammate, $other));

    unreadCounterPost($item, $teammate, unreadCounterPost($item, $viewer));
    unreadCounterPost($item, $teammate, unreadCounterPost($item, $other));

    expect(unreadCount($viewer))->toBe(1);
});

test('the viewer own posts never count, even when they mention themselves or reply in their thread', function () {
    [$viewer, $teammate] = User::factory()->count(2)->create();
    $item = unreadCounterItem(unreadCounterBoard($viewer, $teammate));

    $root = unreadCounterPost($item, $viewer, mentioned: [$viewer]);
    unreadCounterPost($item, $viewer, $root);

    expect(unreadCount($viewer))->toBe(0);
});

test('a seen update stops counting, only for the person who saw it', function () {
    [$viewer, $other_viewer, $teammate] = User::factory()->count(3)->create();
    $item = unreadCounterItem(unreadCounterBoard($viewer, $other_viewer, $teammate));
    $update = unreadCounterPost($item, $teammate, mentioned: [$viewer, $other_viewer]);

    $update->views()->create(['user_id' => $viewer->id]);

    expect(unreadCount($viewer))->toBe(0)
        ->and(unreadCount($other_viewer))->toBe(1);
});

test('deleted updates and scheduled updates that are not live yet do not count', function () {
    [$viewer, $teammate] = User::factory()->count(2)->create();
    $item = unreadCounterItem(unreadCounterBoard($viewer, $teammate));

    unreadCounterPost($item, $teammate, mentioned: [$viewer])->delete();
    unreadCounterPost($item, $teammate, mentioned: [$viewer], attributes: ['scheduled_at' => now()->addHour()]);
    unreadCounterPost($item, $teammate, mentioned: [$viewer], attributes: ['scheduled_at' => now()->subMinute()]);

    expect(unreadCount($viewer))->toBe(1);
});

test('boards outside the viewer workspaces and boards hidden from the inbox do not count', function () {
    [$viewer, $teammate] = User::factory()->count(2)->create();
    $visible_item = unreadCounterItem(unreadCounterBoard($viewer, $teammate));
    $hidden_board = unreadCounterBoard($viewer, $teammate);
    $foreign_item = unreadCounterItem(unreadCounterBoard($teammate));

    unreadCounterPost($visible_item, $teammate, mentioned: [$viewer]);
    unreadCounterPost(unreadCounterItem($hidden_board), $teammate, mentioned: [$viewer]);
    unreadCounterPost($foreign_item, $teammate, mentioned: [$viewer]);
    $viewer->feedHiddenBoards()->create(['board_id' => $hidden_board->id]);

    expect(unreadCount($viewer))->toBe(1);
});

test('board discussion updates count like item updates', function () {
    [$viewer, $teammate] = User::factory()->count(2)->create();
    $board = unreadCounterBoard($viewer, $teammate);

    $root = BoardComment::create(['board_id' => $board->id, 'user_id' => $viewer->id, 'body' => 'Weekly sync']);
    BoardComment::create(['board_id' => $board->id, 'user_id' => $teammate->id, 'body' => 'Notes added', 'parent_id' => $root->id]);

    expect(unreadCount($viewer))->toBe(1);
});

test('the per board split adds up to the bubble count', function () {
    [$viewer, $teammate] = User::factory()->count(2)->create();
    $first_board = unreadCounterBoard($viewer, $teammate);
    $second_board = unreadCounterBoard($viewer, $teammate);
    $first_item = unreadCounterItem($first_board);

    unreadCounterPost($first_item, $teammate, mentioned: [$viewer]);
    unreadCounterPost($first_item, $teammate, mentioned: [$viewer]);
    $root = BoardComment::create(['board_id' => $first_board->id, 'user_id' => $viewer->id, 'body' => 'Sync']);
    BoardComment::create(['board_id' => $first_board->id, 'user_id' => $teammate->id, 'body' => 'Done', 'parent_id' => $root->id]);
    unreadCounterPost(unreadCounterItem($second_board), $teammate, mentioned: [$viewer]);

    $by_board = app(FeedUnreadCounter::class)->countByBoard($viewer);
    ksort($by_board);
    $expected = [$first_board->id => 3, $second_board->id => 1];
    ksort($expected);

    expect($by_board)->toBe($expected)
        ->and(array_sum($by_board))->toBe(unreadCount($viewer));
});

test('the unread count endpoint and the board list agree with the counter', function () {
    [$viewer, $teammate] = User::factory()->count(2)->create();
    $board = unreadCounterBoard($viewer, $teammate);
    $item = unreadCounterItem($board);
    unreadCounterPost($item, $teammate, unreadCounterPost($item, $viewer));
    unreadCounterPost($item, $teammate, mentioned: [$viewer]);

    $this->actingAs($viewer, 'api');
    $boards = collect($this->getJson('/api/feed/boards')->assertOk()->json('data'))->keyBy('id');

    expect($this->getJson('/api/feed/unread-count')->assertOk()->json('data.unread_count'))->toBe(2)
        ->and($boards['all-boards']['unread_count'])->toBe(2)
        ->and($boards[(string) $board->id]['unread_count'])->toBe(2);
});

test('the unread count endpoint needs a signed in user', function () {
    $this->getJson('/api/feed/unread-count')->assertUnauthorized();
});
