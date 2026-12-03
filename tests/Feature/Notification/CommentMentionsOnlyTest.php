<?php

use App\Models\BoardGroup;
use App\Models\BoardItem;
use App\Models\Notification;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceNavigationItem;

/**
 * @return array{0: BoardItem, 1: User, 2: User}
 */
function createMentionsOnlyTestItem(): array
{
    $recipient = User::factory()->create();
    $actor = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $workspace->users()->attach($recipient->id, ['role' => 'member']);
    $workspace->users()->attach($actor->id, ['role' => 'member']);
    $board = WorkspaceNavigationItem::factory()->create([
        'workspace_id' => $workspace->id,
        'type' => WorkspaceNavigationItem::TYPE_LEAF,
        'parent_id' => null,
    ]);
    $group = BoardGroup::factory()->create(['board_id' => $board->id]);

    return [$board->items()->create(['group_id' => $group->id, 'name' => 'Item', 'position' => 0]), $recipient, $actor];
}

test('an update set to mentions only keeps replies quiet but still delivers mentions', function () {
    [$item, $recipient, $actor] = createMentionsOnlyTestItem();
    $update = $item->comments()->create(['user_id' => $recipient->id, 'body' => 'Mine']);
    $comments_url = "/api/boards/{$item->board_id}/items/{$item->id}/comments";

    $this->actingAs($recipient, 'api')
        ->postJson("{$comments_url}/{$update->id}/mentions-only")
        ->assertOk()
        ->assertJsonPath('comment.mentions_only_by_me', true);

    $this->actingAs($actor, 'api')->postJson($comments_url, ['body' => 'A reply', 'parent_id' => $update->id])->assertCreated();
    expect(Notification::where('user_id', $recipient->id)->count())->toBe(0);

    $this->actingAs($actor, 'api')->postJson($comments_url, [
        'body' => 'Look at this',
        'parent_id' => $update->id,
        'mentioned_user_ids' => [$recipient->id],
    ])->assertCreated();
    expect(Notification::where('user_id', $recipient->id)->pluck('type')->all())->toBe([Notification::TYPE_MENTIONED]);

    // Toggling again turns it off, and replies notify as before.
    $this->actingAs($recipient, 'api')
        ->postJson("{$comments_url}/{$update->id}/mentions-only")
        ->assertOk()
        ->assertJsonPath('comment.mentions_only_by_me', false);

    $this->actingAs($actor, 'api')->postJson($comments_url, ['body' => 'Another reply', 'parent_id' => $update->id])->assertCreated();
    expect(Notification::where('user_id', $recipient->id)->where('type', '!=', Notification::TYPE_MENTIONED)->count())->toBe(1);
});

test('mentions only can not be set on a reply', function () {
    [$item, $recipient, $actor] = createMentionsOnlyTestItem();
    $update = $item->comments()->create(['user_id' => $actor->id, 'body' => 'Update']);
    $reply = $item->comments()->create(['user_id' => $actor->id, 'body' => 'Reply', 'parent_id' => $update->id]);

    $this->actingAs($recipient, 'api')
        ->postJson("/api/boards/{$item->board_id}/items/{$item->id}/comments/{$reply->id}/mentions-only")
        ->assertStatus(422);
});
