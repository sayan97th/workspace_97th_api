<?php

use App\Models\DashboardBoard;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceNavigationItem;

function dashboardTestLeaf(Workspace $workspace, string $label, array $attributes = []): WorkspaceNavigationItem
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
    $this->user = User::factory()->create();
    $this->workspace = Workspace::factory()->create(['name' => 'Fulfillment']);
    $this->dashboard = dashboardTestLeaf($this->workspace, "Blake's Daily Dashboard", [
        'view_key' => WorkspaceNavigationItem::VIEW_KEY_DASHBOARD,
        'created_by_id' => $this->user->id,
    ]);
    $this->todo = dashboardTestLeaf($this->workspace, 'Blake To Do List');
    $this->team = dashboardTestLeaf($this->workspace, 'Team Blake 2.0');
});

test('connecting boards stores them in the given order and lists them with their workspace', function () {
    $this->actingAs($this->user, 'api')
        ->putJson("/api/dashboards/{$this->dashboard->id}/boards", ['board_ids' => [$this->team->id, $this->todo->id]])
        ->assertOk()
        ->assertJsonPath('data.0.id', $this->team->id)
        ->assertJsonPath('data.0.is_accessible', true)
        ->assertJsonPath('data.0.board.label', 'Team Blake 2.0')
        ->assertJsonPath('data.0.board.workspace.name', 'Fulfillment')
        ->assertJsonPath('data.1.id', $this->todo->id);

    expect(DashboardBoard::where('dashboard_id', $this->dashboard->id)->orderBy('position')->pluck('board_id')->all())
        ->toBe([$this->team->id, $this->todo->id]);

    $this->actingAs($this->user, 'api')
        ->getJson("/api/dashboards/{$this->dashboard->id}/boards")
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('can_edit', true)
        ->assertJsonPath('settings.person_ids', []);
});

test('saving again removes boards that were left out and reorders the rest', function () {
    $this->actingAs($this->user, 'api')
        ->putJson("/api/dashboards/{$this->dashboard->id}/boards", ['board_ids' => [$this->todo->id, $this->team->id]])
        ->assertOk();

    $this->actingAs($this->user, 'api')
        ->putJson("/api/dashboards/{$this->dashboard->id}/boards", ['board_ids' => [$this->team->id]])
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $this->team->id);
});

test('a dashboard cannot connect itself, a doc or another dashboard', function () {
    $doc = dashboardTestLeaf($this->workspace, 'Notes', ['view_key' => 'doc']);
    $other = dashboardTestLeaf($this->workspace, 'Other dashboard', ['view_key' => 'dashboard']);

    foreach ([$this->dashboard->id, $doc->id, $other->id] as $board_id) {
        $this->actingAs($this->user, 'api')
            ->putJson("/api/dashboards/{$this->dashboard->id}/boards", ['board_ids' => [$board_id]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('board_ids');
    }
});

test('a private board the user was not added to cannot be connected and shows as locked to others', function () {
    $owner = User::factory()->create();
    $private = dashboardTestLeaf($this->workspace, 'Secret plans', [
        'board_type' => WorkspaceNavigationItem::BOARD_TYPE_PRIVATE,
        'created_by_id' => $owner->id,
    ]);

    $this->actingAs($this->user, 'api')
        ->putJson("/api/dashboards/{$this->dashboard->id}/boards", ['board_ids' => [$private->id]])
        ->assertUnprocessable();

    DashboardBoard::create(['dashboard_id' => $this->dashboard->id, 'board_id' => $private->id, 'position' => 0, 'created_by_id' => $owner->id]);

    $this->actingAs($this->user, 'api')
        ->getJson("/api/dashboards/{$this->dashboard->id}/boards")
        ->assertOk()
        ->assertJsonPath('data.0.is_accessible', false)
        ->assertJsonPath('data.0.board', null);

    // Saving the dashboard again keeps the private board somebody else connected.
    $this->actingAs($this->user, 'api')
        ->putJson("/api/dashboards/{$this->dashboard->id}/boards", ['board_ids' => [$private->id, $this->todo->id]])
        ->assertOk()
        ->assertJsonCount(2, 'data');
});

test('board options list only connectable boards and can be searched', function () {
    dashboardTestLeaf($this->workspace, 'Notes', ['view_key' => 'doc']);

    $labels = collect(
        $this->actingAs($this->user, 'api')
            ->getJson("/api/dashboards/{$this->dashboard->id}/board-options")
            ->assertOk()
            ->json('data')
    )->pluck('label')->all();

    expect($labels)->toContain('Blake To Do List', 'Team Blake 2.0')
        ->not->toContain('Notes', "Blake's Daily Dashboard");

    $this->actingAs($this->user, 'api')
        ->getJson("/api/dashboards/{$this->dashboard->id}/board-options?search=team")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.label', 'Team Blake 2.0')
        ->assertJsonPath('data.0.workspace.name', 'Fulfillment');
});

test('the dashboard filter is saved for everyone who opens it', function () {
    $this->actingAs($this->user, 'api')
        ->putJson("/api/dashboards/{$this->dashboard->id}/settings", ['search_query' => ' renewal ', 'person_ids' => [(string) $this->user->id]])
        ->assertOk()
        ->assertJsonPath('settings.search_query', 'renewal')
        ->assertJsonPath('settings.person_ids', [(string) $this->user->id]);

    $this->actingAs($this->user, 'api')
        ->getJson("/api/dashboards/{$this->dashboard->id}/boards")
        ->assertJsonPath('settings.search_query', 'renewal');
});

test('dashboard endpoints are only served for dashboards', function () {
    $this->actingAs($this->user, 'api')
        ->getJson("/api/dashboards/{$this->todo->id}/boards")
        ->assertNotFound();
});
