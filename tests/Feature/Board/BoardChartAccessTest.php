<?php

use App\Enums\BoardEditPermission;
use App\Models\BoardView;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceNavigationItem;

/**
 * Who may open and save a board's Chart tab: guests, outsiders of a private board, workspace
 * viewers, members of a view only board and tabs of another board.
 */
beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->member = User::factory()->create();
    $this->workspace = Workspace::factory()->create(['name' => 'Marketing']);
    $this->workspace->users()->attach([
        $this->owner->id => ['role' => 'member'],
        $this->member->id => ['role' => 'member'],
    ]);
    $this->board = WorkspaceNavigationItem::factory()->create([
        'workspace_id' => $this->workspace->id,
        'type' => WorkspaceNavigationItem::TYPE_LEAF,
        'parent_id' => null,
        'label' => 'Campaigns',
        'created_by_id' => $this->owner->id,
    ]);
    $this->main_view = BoardView::factory()->create(['board_id' => $this->board->id, 'label' => 'Main table', 'is_primary' => true, 'position' => 0]);
    $this->saved_config = [
        'version' => 2,
        'chart_type' => 'pie',
        'widget' => ['chart_type' => 'pie', 'x_axis' => 'status:stage'],
        'filter' => ['search_query' => 'launch', 'person_ids' => [], 'board_filters' => []],
    ];
    $this->chart_view = BoardView::factory()->create([
        'board_id' => $this->board->id,
        'label' => 'Campaign chart',
        'view_type' => 'chart',
        'is_primary' => false,
        'position' => 1,
        'chart_config' => $this->saved_config,
    ]);
    $this->base_url = "/api/boards/{$this->board->id}/views/{$this->chart_view->id}/chart";
});

/**
 * Every Chart tab request, as [verb, path suffix, body].
 *
 * @return array<string, array{0: string, 1: string, 2: array<string, mixed>}>
 */
function chartTabRequests(): array
{
    return [
        'read settings' => ['getJson', '', []],
        'read board data' => ['getJson', '/widget-data', []],
        'save settings' => ['putJson', '', ['settings' => ['chart_type' => 'line']]],
    ];
}

test('guests cannot open or save a chart tab', function () {
    foreach (chartTabRequests() as [$verb, $suffix, $body]) {
        $this->{$verb}("{$this->base_url}{$suffix}", $body)->assertUnauthorized();
    }

    expect($this->chart_view->fresh()->chart_config)->toEqual($this->saved_config);
});

test('a private board chart is closed to people who were not added to it', function () {
    $this->board->update(['board_type' => WorkspaceNavigationItem::BOARD_TYPE_PRIVATE]);

    foreach (chartTabRequests() as [$verb, $suffix, $body]) {
        $this->actingAs($this->member, 'api')
            ->{$verb}("{$this->base_url}{$suffix}", $body)
            ->assertForbidden()
            ->assertJsonPath('code', 'board_private');
    }

    $this->board->collaborators()->attach($this->member->id);

    $this->actingAs($this->member, 'api')->getJson($this->base_url)->assertOk();
});

test('a workspace viewer reads the chart but cannot save it', function () {
    $this->workspace->users()->updateExistingPivot($this->member->id, ['role' => 'viewer']);

    $this->actingAs($this->member, 'api')
        ->getJson($this->base_url)
        ->assertOk()
        ->assertJsonPath('can_edit', false)
        ->assertJsonPath('config.chart_type', 'pie')
        ->assertJsonPath('filter.search_query', 'launch');

    $this->actingAs($this->member, 'api')->getJson("{$this->base_url}/widget-data")->assertOk();

    $this->actingAs($this->member, 'api')
        ->putJson($this->base_url, ['settings' => ['chart_type' => 'line']])
        ->assertForbidden();

    expect($this->chart_view->fresh()->chart_config)->toEqual($this->saved_config);
});

test('members of a view only board cannot save the chart, any other mode can', function (string $permission, bool $can_edit) {
    $this->board->update(['edit_permission' => $permission]);

    $this->actingAs($this->member, 'api')
        ->getJson($this->base_url)
        ->assertOk()
        ->assertJsonPath('can_edit', $can_edit);

    $this->actingAs($this->member, 'api')
        ->putJson($this->base_url, ['settings' => ['chart_type' => 'line']])
        ->assertStatus($can_edit ? 200 : 403);

    expect($this->chart_view->fresh()->chart_config['chart_type'])->toBe($can_edit ? 'line' : 'pie');
})->with([
    'everything' => [BoardEditPermission::Everything->value, true],
    'content' => [BoardEditPermission::Content->value, true],
    'assigned items' => [BoardEditPermission::AssignedItems->value, true],
    'view only' => [BoardEditPermission::ViewOnly->value, false],
]);

test('the board owner keeps saving a view only board', function () {
    $this->board->update(['edit_permission' => BoardEditPermission::ViewOnly->value]);

    $this->actingAs($this->owner, 'api')
        ->putJson($this->base_url, ['settings' => ['chart_type' => 'donut']])
        ->assertOk()
        ->assertJsonPath('config.chart_type', 'donut');
});

test('a chart tab of another board is not found', function () {
    $other_board = WorkspaceNavigationItem::factory()->create([
        'workspace_id' => $this->workspace->id,
        'type' => WorkspaceNavigationItem::TYPE_LEAF,
        'parent_id' => null,
        'label' => 'Budget',
        'created_by_id' => $this->owner->id,
    ]);
    $url = "/api/boards/{$other_board->id}/views/{$this->chart_view->id}/chart";

    foreach (chartTabRequests() as [$verb, $suffix, $body]) {
        $this->actingAs($this->owner, 'api')->{$verb}("{$url}{$suffix}", $body)->assertNotFound();
    }

    expect($this->chart_view->fresh()->chart_config)->toEqual($this->saved_config);
});

test('a tab that is not a chart refuses every chart request', function () {
    $url = "/api/boards/{$this->board->id}/views/{$this->main_view->id}/chart";

    foreach (chartTabRequests() as [$verb, $suffix, $body]) {
        $this->actingAs($this->owner, 'api')->{$verb}("{$url}{$suffix}", $body)->assertUnprocessable();
    }

    expect($this->main_view->fresh()->chart_config)->toBeNull();
});

test('unlocking a chart tab lets it be saved again', function () {
    $this->chart_view->update(['is_locked' => true]);
    $this->actingAs($this->owner, 'api')->putJson($this->base_url, ['settings' => ['chart_type' => 'line']])->assertStatus(423);
    expect($this->chart_view->fresh()->chart_config['chart_type'])->toBe('pie');

    $this->chart_view->update(['is_locked' => false]);
    $this->actingAs($this->owner, 'api')->putJson($this->base_url, ['settings' => ['chart_type' => 'line']])->assertOk();
    expect($this->chart_view->fresh()->chart_config['chart_type'])->toBe('line');
});

test('board data answers not modified when the client already holds the latest version', function () {
    $first = $this->actingAs($this->owner, 'api')->get("{$this->base_url}/widget-data")->assertOk();
    $version = json_decode($first->streamedContent(), true)['version'];

    expect($version)->toBeString()->not->toBe('');

    $this->actingAs($this->owner, 'api')
        ->getJson("{$this->base_url}/widget-data?version={$version}")
        ->assertOk()
        ->assertExactJson(['not_modified' => true, 'version' => $version]);

    $this->actingAs($this->owner, 'api')
        ->getJson("{$this->base_url}/widget-data?version=".str_repeat('a', 65))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['version']);
});

test('saving without settings, or with a malformed filter, is refused', function () {
    $this->actingAs($this->owner, 'api')
        ->putJson($this->base_url, [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['settings']);

    $this->actingAs($this->owner, 'api')
        ->putJson($this->base_url, [
            'settings' => ['chart_type' => 'bar', 'date_bucket' => 'year', 'sort_by' => 'random', 'y_axis_mode' => 'sideways'],
            'filter' => [
                'search_query' => str_repeat('a', 256),
                'person_ids' => 'everyone',
                'board_filters' => [(string) $this->board->id => ['advanced_filter_operator' => 'xor']],
            ],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            'settings.date_bucket',
            'settings.sort_by',
            'settings.y_axis_mode',
            'filter.search_query',
            'filter.person_ids',
            "filter.board_filters.{$this->board->id}.advanced_filter_operator",
        ]);

    expect($this->chart_view->fresh()->chart_config)->toEqual($this->saved_config);
});

test('series labels, colors and benchmark values are checked', function () {
    $this->actingAs($this->owner, 'api')
        ->putJson($this->base_url, ['settings' => [
            'y_columns' => [['column' => 'number:budget', 'aggregate' => 'sum', 'label' => str_repeat('b', 41), 'color' => 'blue']],
            'benchmarks' => [['label' => 'Goal']],
            'benchmark_value' => 2000000000000,
            'category_limit' => ['count' => 5],
        ]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            'settings.y_columns.0.label',
            'settings.y_columns.0.color',
            'settings.benchmarks.0.value',
            'settings.benchmark_value',
            'settings.category_limit.mode',
        ]);
});

test('chart settings over the size limit are refused', function () {
    $this->actingAs($this->owner, 'api')
        ->putJson($this->base_url, ['settings' => ['table_columns' => array_fill(0, 200, str_repeat('c', 100))]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['settings']);

    expect($this->chart_view->fresh()->chart_config)->toEqual($this->saved_config);
});

test('saving without a filter keeps the saved one and the answer returns it', function () {
    $this->actingAs($this->owner, 'api')
        ->putJson($this->base_url, ['settings' => ['chart_type' => 'stacked_bar', 'x_axis' => 'people:owner']])
        ->assertOk()
        ->assertJsonPath('message', 'Chart saved successfully.')
        ->assertJsonPath('config.widget.x_axis', 'people:owner')
        ->assertJsonPath('filter.search_query', 'launch');

    $this->actingAs($this->owner, 'api')
        ->getJson($this->base_url)
        ->assertOk()
        ->assertJsonPath('config.chart_type', 'stacked_bar')
        ->assertJsonPath('filter.search_query', 'launch');
});
