<?php

use App\Models\BoardGroup;
use App\Models\BoardItemComment;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceNavigationItem;
use Illuminate\Broadcasting\Broadcasters\Broadcaster;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Exceptions;

// A websocket server that is down (Reverb stopped, network cut) must never fail the click that
// changed the count: the close still saves, the error is reported, the inbox catches up over REST.

beforeEach(function () {
    Broadcast::extend('unreachable', fn () => new class extends Broadcaster
    {
        public function auth($request) {}

        public function validAuthenticationResponse($request, $result) {}

        public function broadcast(array $channels, $event, array $payload = []): void
        {
            throw new BroadcastException('Reverb is unreachable.');
        }
    });
    config([
        'broadcasting.connections.unreachable' => ['driver' => 'unreachable'],
        'broadcasting.default' => 'unreachable',
    ]);
    Exceptions::fake();
});

test('closing a thread still saves and answers when the push cannot be sent', function () {
    $viewer = User::factory()->create();
    $teammate = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $workspace->users()->attach([$viewer->id => ['role' => 'member'], $teammate->id => ['role' => 'member']]);
    $board = WorkspaceNavigationItem::factory()->create(['workspace_id' => $workspace->id, 'type' => WorkspaceNavigationItem::TYPE_LEAF, 'parent_id' => null]);
    $group = BoardGroup::factory()->create(['board_id' => $board->id]);
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Launch plan', 'position' => 0]);
    $root = BoardItemComment::create(['item_id' => $item->id, 'user_id' => $viewer->id, 'body' => 'Kickoff', 'parent_id' => null]);
    $reply = BoardItemComment::create(['item_id' => $item->id, 'user_id' => $teammate->id, 'body' => 'On it', 'parent_id' => $root->id]);

    $this->actingAs($viewer, 'api');
    $this->postJson("/api/feed/updates/ic-{$root->id}/seen", ['thread' => true])
        ->assertOk()
        ->assertJsonPath('meta.closed_comment_ids', [$root->id, $reply->id]);
    $this->postJson('/api/feed/updates/read-all?tab=account')->assertOk();

    expect($this->getJson('/api/feed/unread-count')->json('data.unread_count'))->toBe(0);
    Exceptions::assertReported(BroadcastException::class);
});
