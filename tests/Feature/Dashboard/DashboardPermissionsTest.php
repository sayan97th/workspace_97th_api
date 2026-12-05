<?php

use App\Models\DashboardBoard;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceNavigationItem;

function dashboardPermissionLeaf(Workspace $workspace, string $label, array $attributes = []): WorkspaceNavigationItem
{
    return WorkspaceNavigationItem::factory()->create([
        'workspace_id' => $workspace->id,
        'type' => WorkspaceNavigationItem::TYPE_LEAF,
        'parent_id' => null,
        'label' => $label,
        ...$attributes,
    ]);
}

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->teammate = User::factory()->create(['job_title' => 'Unicorn Trainer']);
    $this->workspace = Workspace::factory()->create(['name' => 'Fulfillment']);
    $this->workspace->users()->attach([
        $this->owner->id => ['role' => 'member'],
        $this->teammate->id => ['role' => 'member'],
    ]);
    $this->dashboard = dashboardPermissionLeaf($this->workspace, 'Book Deliveries Dashboard', [
        'view_key' => WorkspaceNavigationItem::VIEW_KEY_DASHBOARD,
        'created_by_id' => $this->owner->id,
    ]);
    $this->private_board = dashboardPermissionLeaf($this->workspace, 'Book Deliveries 1', [
        'board_type' => WorkspaceNavigationItem::BOARD_TYPE_PRIVATE,
        'created_by_id' => $this->owner->id,
    ]);
    DashboardBoard::create(['dashboard_id' => $this->dashboard->id, 'board_id' => $this->private_board->id, 'position' => 0]);
});

test('the creator is listed as an owner and teammates can be added', function () {
    $this->actingAs($this->owner, 'api')
        ->getJson("/api/dashboards/{$this->dashboard->id}/members")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $this->owner->id)
        ->assertJsonPath('data.0.is_owner', true)
        ->assertJsonPath('data.0.is_built_in_owner', true)
        ->assertJsonPath('can_manage', true);

    $this->actingAs($this->owner, 'api')
        ->postJson("/api/dashboards/{$this->dashboard->id}/members", ['user_ids' => [$this->teammate->id]])
        ->assertCreated()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.1.id', $this->teammate->id)
        ->assertJsonPath('data.1.job_title', 'Unicorn Trainer')
        ->assertJsonPath('data.1.is_owner', false);
});

test('a teammate without access to a connected private board is told which board it is', function () {
    $this->actingAs($this->owner, 'api')
        ->postJson("/api/dashboards/{$this->dashboard->id}/members", ['user_ids' => [$this->teammate->id]])
        ->assertCreated()
        ->assertJsonPath('data.1.missing_boards.0.id', $this->private_board->id)
        ->assertJsonPath('data.1.missing_boards.0.label', 'Book Deliveries 1')
        ->assertJsonPath('data.1.missing_boards.0.can_grant', true);

    $this->actingAs($this->owner, 'api')
        ->postJson("/api/dashboards/{$this->dashboard->id}/members/{$this->teammate->id}/board-access")
        ->assertOk()
        ->assertJsonPath('data.1.missing_boards', []);

    expect($this->private_board->collaborators()->where('users.id', $this->teammate->id)->exists())->toBeTrue();
});

test('the crown makes a teammate an owner who can edit and manage the dashboard', function () {
    $this->actingAs($this->owner, 'api')
        ->postJson("/api/dashboards/{$this->dashboard->id}/members", ['user_ids' => [$this->teammate->id]])
        ->assertCreated();

    $this->workspace->users()->updateExistingPivot($this->teammate->id, ['role' => 'viewer']);

    $this->actingAs($this->teammate, 'api')
        ->getJson("/api/dashboards/{$this->dashboard->id}/members")
        ->assertOk()
        ->assertJsonPath('can_manage', false);

    $this->actingAs($this->owner, 'api')
        ->patchJson("/api/dashboards/{$this->dashboard->id}/members/{$this->teammate->id}", ['is_owner' => true])
        ->assertOk()
        ->assertJsonPath('data.1.is_owner', true);

    $this->actingAs($this->teammate, 'api')
        ->getJson("/api/dashboards/{$this->dashboard->id}/members")
        ->assertOk()
        ->assertJsonPath('can_manage', true);

    $this->actingAs($this->teammate, 'api')
        ->getJson("/api/dashboards/{$this->dashboard->id}/boards")
        ->assertOk()
        ->assertJsonPath('can_edit', true);
});

test('the creator cannot be removed or lose the crown, and others can be removed', function () {
    $this->actingAs($this->owner, 'api')
        ->patchJson("/api/dashboards/{$this->dashboard->id}/members/{$this->owner->id}", ['is_owner' => false])
        ->assertUnprocessable();

    $this->actingAs($this->owner, 'api')
        ->deleteJson("/api/dashboards/{$this->dashboard->id}/members/{$this->owner->id}")
        ->assertUnprocessable();

    $this->actingAs($this->owner, 'api')
        ->postJson("/api/dashboards/{$this->dashboard->id}/members", ['user_ids' => [$this->teammate->id]])
        ->assertCreated();

    $this->actingAs($this->owner, 'api')
        ->deleteJson("/api/dashboards/{$this->dashboard->id}/members/{$this->teammate->id}")
        ->assertOk()
        ->assertJsonCount(1, 'data');
});

test('only owners can invite people to the dashboard', function () {
    $this->actingAs($this->teammate, 'api')
        ->postJson("/api/dashboards/{$this->dashboard->id}/members", ['user_ids' => [$this->teammate->id]])
        ->assertForbidden();
});

test('the dashboard filter keeps quick and advanced filters of connected boards only', function () {
    $other_board_id = $this->private_board->id + 1000;

    $this->actingAs($this->owner, 'api')
        ->putJson("/api/dashboards/{$this->dashboard->id}/settings", [
            'search_query' => '',
            'person_ids' => [],
            'board_filters' => [
                (string) $this->private_board->id => [
                    'quick_filter_selections' => ['12' => ['done', 'done', 'stuck'], '13' => []],
                    'advanced_filter_rows' => [
                        ['id' => 'a', 'column_id' => '14', 'condition' => 'is_not_empty', 'value' => '', 'values' => []],
                        ['id' => 'b', 'column_id' => null, 'condition' => null, 'value' => ''],
                    ],
                    'advanced_filter_operator' => 'or',
                ],
                (string) $other_board_id => ['quick_filter_selections' => ['1' => ['x']]],
            ],
        ])
        ->assertOk()
        ->assertJsonPath("settings.board_filters.{$this->private_board->id}.quick_filter_selections.12", ['done', 'stuck'])
        ->assertJsonMissingPath("settings.board_filters.{$this->private_board->id}.quick_filter_selections.13")
        ->assertJsonCount(1, "settings.board_filters.{$this->private_board->id}.advanced_filter_rows")
        ->assertJsonPath("settings.board_filters.{$this->private_board->id}.advanced_filter_operator", 'or')
        ->assertJsonMissingPath("settings.board_filters.{$other_board_id}");

    $this->actingAs($this->owner, 'api')
        ->getJson("/api/dashboards/{$this->dashboard->id}/boards")
        ->assertOk()
        ->assertJsonPath("settings.board_filters.{$this->private_board->id}.quick_filter_selections.12", ['done', 'stuck']);
});
