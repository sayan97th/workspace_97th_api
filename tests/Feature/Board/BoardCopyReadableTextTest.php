<?php

use App\Models\BoardColumn;
use App\Models\BoardGroup;
use App\Models\BoardItem;
use App\Models\BoardItemComment;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceNavigationItem;

/**
 * Copying from the board must paste readable text, never an id. The item drawer copies the item
 * name and the text of its updates as the API returns them, and the table turns the option and
 * user ids it stores in Status, Dropdown and People cells back into labels and names with the
 * column options and the board members. These tests keep that contract in place.
 */

/** A main board in a workspace holding every given member, with one group and one item. */
function createCopyTextItem(User ...$members): BoardItem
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

    return $board->items()->create(['group_id' => $group->id, 'name' => 'Write the launch brief', 'position' => 0]);
}

test('the item drawer title is the item name, not its id', function () {
    $user = User::factory()->create();
    $item = createCopyTextItem($user);

    $response = $this->actingAs($user, 'api')
        ->getJson("/api/boards/{$item->board_id}/items/{$item->id}")
        ->assertOk();

    expect($response->json('name'))->toBe('Write the launch brief')
        ->not->toBe((string) $item->id);
});

test('an update is listed with the text that was written', function () {
    $author = User::factory()->create();
    $item = createCopyTextItem($author);
    $body = '**Launch** the [brief](https://example.com/brief) today';

    $this->actingAs($author, 'api')
        ->post("/api/boards/{$item->board_id}/items/{$item->id}/comments", ['body' => $body], ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('comment.body', $body);

    $this->actingAs($author, 'api')
        ->getJson("/api/boards/{$item->board_id}/items/{$item->id}/comments")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.body', $body);
});

test('an update keeps a plain text copy without formatting', function () {
    $author = User::factory()->create();
    $item = createCopyTextItem($author);

    $this->actingAs($author, 'api')
        ->post("/api/boards/{$item->board_id}/items/{$item->id}/comments", ['body' => '**Launch** the [brief](https://example.com/brief) today'], ['Accept' => 'application/json'])
        ->assertCreated();

    expect(BoardItemComment::firstOrFail()->text_body)->toBe('Launch the brief today');
});

test('a mention in an update is stored as the person name, never as the user id', function () {
    $author = User::factory()->create();
    $mentioned = User::factory()->create(['first_name' => 'Ana', 'last_name' => 'Lopez']);
    $item = createCopyTextItem($author, $mentioned);

    $response = $this->actingAs($author, 'api')->post(
        "/api/boards/{$item->board_id}/items/{$item->id}/comments",
        ['body' => 'Please review @'.$mentioned->full_name, 'mentioned_user_ids' => [$mentioned->id]],
        ['Accept' => 'application/json']
    );

    $response->assertCreated()->assertJsonPath('comment.body', 'Please review @'.$mentioned->full_name);
    expect($response->json('comment.body'))->not->toContain('@'.$mentioned->id);
});

test('a reply is listed with the text that was written', function () {
    $author = User::factory()->create();
    $item = createCopyTextItem($author);
    $parent = BoardItemComment::create(['item_id' => $item->id, 'user_id' => $author->id, 'body' => 'First update']);

    $this->actingAs($author, 'api')
        ->post("/api/boards/{$item->board_id}/items/{$item->id}/comments", ['body' => 'A reply to copy', 'parent_id' => $parent->id], ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('comment.body', 'A reply to copy');
});

test('a status id stored in a cell resolves to its label through the column options', function () {
    $user = User::factory()->create();
    $item = createCopyTextItem($user);

    $column = $this->actingAs($user, 'api')
        ->postJson("/api/boards/{$item->board_id}/columns", ['key' => 'status', 'label' => 'Status', 'type' => BoardColumn::TYPE_STATUS])
        ->assertCreated()
        ->json('column');
    $option = collect($column['config']['options'])->firstWhere('label', 'Working on it');
    expect($option)->not->toBeNull();

    $this->actingAs($user, 'api')
        ->patchJson("/api/boards/{$item->board_id}/items/{$item->id}/values", ['values' => [(string) $column['id'] => $option['id']]])
        ->assertOk()
        ->assertJsonPath("item.values.{$column['id']}", $option['id']);

    $listed = collect($this->actingAs($user, 'api')->getJson("/api/boards/{$item->board_id}/columns")->assertOk()->json('data'))
        ->firstWhere('id', $column['id']);

    expect(collect($listed['config']['options'])->firstWhere('id', $option['id'])['label'])->toBe('Working on it');
});

test('dropdown ids stored in a cell resolve to their labels through the column options', function () {
    $user = User::factory()->create();
    $item = createCopyTextItem($user);
    $column = BoardColumn::factory()->create([
        'board_id' => $item->board_id,
        'type' => BoardColumn::TYPE_DROPDOWN,
        'config' => ['options' => [
            ['id' => 'opt_1', 'label' => 'Design', 'color' => '#00c875'],
            ['id' => 'opt_2', 'label' => 'SEO', 'color' => '#579bfc'],
        ]],
    ]);

    $this->actingAs($user, 'api')
        ->patchJson("/api/boards/{$item->board_id}/items/{$item->id}/values", ['values' => [(string) $column->id => ['opt_2', 'opt_1']]])
        ->assertOk();

    $stored = $item->fresh()->values()->where('column_id', $column->id)->firstOrFail()->value;
    $labels = collect($column->fresh()->config['options'])->keyBy('id');

    expect(collect($stored)->map(fn (string $id) => $labels[$id]['label'])->all())->toBe(['SEO', 'Design']);
});

test('people ids stored in a cell resolve to names through the board members', function () {
    $user = User::factory()->create();
    $assignee = User::factory()->create(['first_name' => 'Ana', 'last_name' => 'Lopez']);
    $item = createCopyTextItem($user, $assignee);
    $column = BoardColumn::factory()->create(['board_id' => $item->board_id, 'type' => BoardColumn::TYPE_PEOPLE]);

    $this->actingAs($user, 'api')
        ->patchJson("/api/boards/{$item->board_id}/items/{$item->id}/values", ['values' => [(string) $column->id => [(string) $assignee->id]]])
        ->assertOk();

    $member = collect($this->actingAs($user, 'api')->getJson("/api/boards/{$item->board_id}/members")->assertOk()->json('data'))
        ->firstWhere('id', $assignee->id);

    expect($member)->not->toBeNull()
        ->and($member['full_name'])->toBe($assignee->full_name);
});
