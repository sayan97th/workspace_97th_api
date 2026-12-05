<?php

use App\Enums\BoardEditPermission;
use App\Models\DashboardBoard;
use App\Models\DashboardWidget;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceNavigationItem;

/**
 * Who may open and change a dashboard: guests, outsiders of a private dashboard, workspace
 * viewers and members restricted by the dashboard's "Board permissions" mode.
 */
function dashboardAccessLeaf(Workspace $workspace, string $label, array $attributes = []): WorkspaceNavigationItem
{
    return WorkspaceNavigationItem::factory()->create([
        'workspace_id' => $workspace->id,
        'type' => WorkspaceNavigationItem::TYPE_LEAF,
        'parent_id' => null,
        'label' => $label,
        ...$attributes,
    ]);
}

/**
 * Every write a dashboard accepts, as [verb, path, body]. Paths are relative to `/api/dashboards/{id}`.
 *
 * @return array<string, array{0: string, 1: string, 2: array<string, mixed>}>
 */
function dashboardWriteRequests(int $board_id, int $widget_id): array
{
    return [
        'connect boards' => ['putJson', '/boards', ['board_ids' => [$board_id]]],
        'add a widget' => ['postJson', '/widgets', ['kind' => 'numbers']],
        'rename a widget' => ['patchJson', "/widgets/{$widget_id}", ['title' => 'Renamed']],
        'duplicate a widget' => ['postJson', "/widgets/{$widget_id}/duplicate", []],
        'delete a widget' => ['deleteJson', "/widgets/{$widget_id}", []],
        'move widgets' => ['putJson', '/widgets/layout', ['layouts' => [['id' => $widget_id, 'x' => 6, 'y' => 0, 'w' => 6, 'h' => 4]]]],
    ];
}

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->member = User::factory()->create();
    $this->workspace = Workspace::factory()->create(['name' => 'Fulfillment']);
    $this->workspace->users()->attach([
        $this->owner->id => ['role' => 'member'],
        $this->member->id => ['role' => 'member'],
    ]);
    $this->dashboard = dashboardAccessLeaf($this->workspace, 'Team Dashboard', [
        'view_key' => WorkspaceNavigationItem::VIEW_KEY_DASHBOARD,
        'created_by_id' => $this->owner->id,
    ]);
    $this->board = dashboardAccessLeaf($this->workspace, 'Team Board');
    $this->widget = DashboardWidget::create([
        'dashboard_id' => $this->dashboard->id,
        'kind' => 'text',
        'title' => 'Note',
        'layout' => ['x' => 0, 'y' => 0, 'w' => 4, 'h' => 5],
    ]);
    // Seeded already, so reading the widgets never adds the starter Table widget in these tests.
    $this->dashboard->update(['dashboard_settings' => ['widgets_seeded' => true]]);
});

test('guests cannot open any dashboard endpoint', function () {
    foreach (['boards', 'board-options', 'widgets', 'widget-data', 'members'] as $path) {
        $this->getJson("/api/dashboards/{$this->dashboard->id}/{$path}")->assertUnauthorized();
    }

    $this->putJson("/api/dashboards/{$this->dashboard->id}/boards", ['board_ids' => []])->assertUnauthorized();
});

test('a private dashboard is closed to people who were not added to it', function () {
    $this->dashboard->update(['board_type' => WorkspaceNavigationItem::BOARD_TYPE_PRIVATE]);

    foreach (['boards', 'board-options', 'widgets', 'widget-data', 'members'] as $path) {
        $this->actingAs($this->member, 'api')
            ->getJson("/api/dashboards/{$this->dashboard->id}/{$path}")
            ->assertForbidden()
            ->assertJsonPath('code', 'board_private');
    }

    $this->actingAs($this->member, 'api')
        ->putJson("/api/dashboards/{$this->dashboard->id}/settings", ['search_query' => 'late'])
        ->assertForbidden();

    $this->dashboard->collaborators()->attach($this->member->id);

    $this->actingAs($this->member, 'api')
        ->getJson("/api/dashboards/{$this->dashboard->id}/widgets")
        ->assertOk()
        ->assertJsonCount(1, 'data');
});

test('a workspace viewer sees the dashboard read only and every change is refused', function () {
    $this->workspace->users()->updateExistingPivot($this->member->id, ['role' => 'viewer']);

    $this->actingAs($this->member, 'api')
        ->getJson("/api/dashboards/{$this->dashboard->id}/boards")
        ->assertOk()
        ->assertJsonPath('can_edit', false);

    $this->actingAs($this->member, 'api')
        ->getJson("/api/dashboards/{$this->dashboard->id}/widgets")
        ->assertOk()
        ->assertJsonPath('can_edit', false)
        ->assertJsonCount(1, 'data');

    $this->actingAs($this->member, 'api')
        ->getJson("/api/dashboards/{$this->dashboard->id}/widget-data")
        ->assertOk();

    foreach (dashboardWriteRequests($this->board->id, $this->widget->id) as $name => [$verb, $path, $body]) {
        $this->actingAs($this->member, 'api')
            ->{$verb}("/api/dashboards/{$this->dashboard->id}{$path}", $body)
            ->assertForbidden();
    }

    $this->actingAs($this->member, 'api')
        ->putJson("/api/dashboards/{$this->dashboard->id}/settings", ['search_query' => 'late'])
        ->assertForbidden();

    // Nothing was written by the refused calls.
    expect(DashboardBoard::where('dashboard_id', $this->dashboard->id)->count())->toBe(0)
        ->and(DashboardWidget::where('dashboard_id', $this->dashboard->id)->count())->toBe(1)
        ->and($this->widget->fresh()->title)->toBe('Note')
        ->and($this->widget->fresh()->layout)->toBe(['x' => 0, 'y' => 0, 'w' => 4, 'h' => 5])
        ->and($this->dashboard->fresh()->dashboard_settings['search_query'] ?? null)->toBeNull();
});

test('members of a view only dashboard cannot change it, while its creator still can', function () {
    $this->dashboard->update(['edit_permission' => BoardEditPermission::ViewOnly->value]);

    foreach (dashboardWriteRequests($this->board->id, $this->widget->id) as $name => [$verb, $path, $body]) {
        $this->actingAs($this->member, 'api')
            ->{$verb}("/api/dashboards/{$this->dashboard->id}{$path}", $body)
            ->assertForbidden();
    }

    $this->actingAs($this->owner, 'api')
        ->putJson("/api/dashboards/{$this->dashboard->id}/boards", ['board_ids' => [$this->board->id]])
        ->assertOk()
        ->assertJsonCount(1, 'data');

    $this->actingAs($this->owner, 'api')
        ->postJson("/api/dashboards/{$this->dashboard->id}/widgets", ['kind' => 'numbers'])
        ->assertCreated();
});

test('members with content access can save the filter but not connect boards or edit widgets', function () {
    $this->dashboard->update(['edit_permission' => BoardEditPermission::Content->value]);

    $this->actingAs($this->member, 'api')
        ->getJson("/api/dashboards/{$this->dashboard->id}/boards")
        ->assertOk()
        ->assertJsonPath('can_edit', false);

    $this->actingAs($this->member, 'api')
        ->putJson("/api/dashboards/{$this->dashboard->id}/settings", ['search_query' => 'late', 'person_ids' => []])
        ->assertOk()
        ->assertJsonPath('settings.search_query', 'late');

    $this->actingAs($this->member, 'api')
        ->putJson("/api/dashboards/{$this->dashboard->id}/boards", ['board_ids' => [$this->board->id]])
        ->assertForbidden();

    $this->actingAs($this->member, 'api')
        ->postJson("/api/dashboards/{$this->dashboard->id}/widgets", ['kind' => 'numbers'])
        ->assertForbidden();
});

test('a regular member of an open dashboard can change everything', function () {
    foreach (dashboardWriteRequests($this->board->id, $this->widget->id) as $name => [$verb, $path, $body]) {
        $response = $this->actingAs($this->member, 'api')
            ->{$verb}("/api/dashboards/{$this->dashboard->id}{$path}", $body);

        expect($response->status())->toBeIn([200, 201], "\"{$name}\" answered {$response->status()}");
    }
});

test('every dashboard endpoint answers 404 for a board or a doc', function () {
    $doc = dashboardAccessLeaf($this->workspace, 'Notes', ['view_key' => 'doc', 'created_by_id' => $this->owner->id]);

    foreach ([$this->board, $doc] as $item) {
        foreach (['boards', 'board-options', 'widgets', 'widget-data', 'members'] as $path) {
            $this->actingAs($this->owner, 'api')
                ->getJson("/api/dashboards/{$item->id}/{$path}")
                ->assertNotFound();
        }

        $this->actingAs($this->owner, 'api')
            ->postJson("/api/dashboards/{$item->id}/widgets", ['kind' => 'numbers'])
            ->assertNotFound();

        $this->actingAs($this->owner, 'api')
            ->putJson("/api/dashboards/{$item->id}/settings", ['search_query' => 'x'])
            ->assertNotFound();
    }
});
