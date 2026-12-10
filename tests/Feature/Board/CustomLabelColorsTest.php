<?php

use App\Models\BoardColumn;
use App\Models\BoardGroup;
use App\Models\BoardTag;
use App\Models\User;
use App\Models\UserProfileField;
use App\Models\Workspace;
use App\Models\WorkspaceNavigationItem;
use App\Support\TonkPalette;
use Database\Seeders\RolePermissionSeeder;

/*
 * Custom colors picked in the app's color picker ("Custom color" view) must survive
 * every save path, while old palette and monday.com colors still move to Tonk.
 */

beforeEach(function () {
    $workspace = Workspace::factory()->create();
    $this->board = WorkspaceNavigationItem::factory()->create([
        'workspace_id' => $workspace->id,
        'type' => WorkspaceNavigationItem::TYPE_LEAF,
        'parent_id' => null,
    ]);
    $this->user = User::factory()->create();
});

function createCustomColorStatusColumn(WorkspaceNavigationItem $board, array $options): BoardColumn
{
    return BoardColumn::factory()->create([
        'board_id' => $board->id,
        'type' => BoardColumn::TYPE_STATUS,
        'config' => ['options' => $options],
    ]);
}

test('Edit Labels keeps a custom color, lowercased, next to Tonk and legacy colors', function () {
    $column = createCustomColorStatusColumn($this->board, [
        ['id' => 'a', 'label' => 'Custom', 'color' => TonkPalette::RED, 'is_active' => true],
        ['id' => 'b', 'label' => 'Tonk', 'color' => TonkPalette::RED, 'is_active' => true],
        ['id' => 'c', 'label' => 'Legacy', 'color' => TonkPalette::RED, 'is_active' => true],
    ]);

    $this->actingAs($this->user, 'api')
        ->patchJson("/api/boards/{$this->board->id}/columns/{$column->id}", [
            'config' => ['options' => [
                ['id' => 'a', 'label' => 'Custom', 'color' => '#FF6F61', 'is_active' => true, 'description' => 'Brand coral'],
                ['id' => 'b', 'label' => 'Tonk', 'color' => TonkPalette::PLUM, 'is_active' => true],
                ['id' => 'c', 'label' => 'Legacy', 'color' => '#00c875', 'is_active' => true],
            ]],
        ])
        ->assertOk()
        ->assertJsonPath('column.config.options.0.color', '#ff6f61')
        ->assertJsonPath('column.config.options.0.description', 'Brand coral')
        ->assertJsonPath('column.config.options.1.color', TonkPalette::PLUM)
        ->assertJsonPath('column.config.options.2.color', TonkPalette::GREEN);

    expect(collect($column->fresh()->config['options'])->pluck('color')->all())
        ->toBe(['#ff6f61', TonkPalette::PLUM, TonkPalette::GREEN]);
});

test('renaming a label leaves its custom color untouched', function () {
    $column = createCustomColorStatusColumn($this->board, [
        ['id' => 'a', 'label' => 'Review', 'color' => '#3d5afe', 'is_active' => true],
    ]);

    $this->actingAs($this->user, 'api')
        ->patchJson("/api/boards/{$this->board->id}/columns/{$column->id}", [
            'config' => ['options' => [['id' => 'a', 'label' => 'In review', 'color' => '#3d5afe', 'is_active' => true]]],
        ])
        ->assertOk()
        ->assertJsonPath('column.config.options.0.label', 'In review')
        ->assertJsonPath('column.config.options.0.color', '#3d5afe');
});

test('a short hex custom color is stored in its long form', function () {
    $column = createCustomColorStatusColumn($this->board, [
        ['id' => 'a', 'label' => 'A', 'color' => TonkPalette::RED, 'is_active' => true],
    ]);

    $this->actingAs($this->user, 'api')
        ->patchJson("/api/boards/{$this->board->id}/columns/{$column->id}", [
            'config' => ['options' => [['id' => 'a', 'label' => 'A', 'color' => '#F0A', 'is_active' => true]]],
        ])
        ->assertOk()
        ->assertJsonPath('column.config.options.0.color', '#ff00aa');
});

test('a value that is not a hex color is left as sent, never guessed', function () {
    $column = createCustomColorStatusColumn($this->board, [
        ['id' => 'a', 'label' => 'A', 'color' => 'var(--brand)', 'is_active' => true],
    ]);

    expect($column->fresh()->config['options'][0]['color'])->toBe('var(--brand)');
});

test('new Status, Label, Dropdown and Tags columns keep custom option colors', function () {
    foreach (BoardColumn::LABEL_OPTION_TYPES as $index => $type) {
        $this->actingAs($this->user, 'api')
            ->postJson("/api/boards/{$this->board->id}/columns", [
                'key' => "custom_{$index}",
                'label' => "Custom {$index}",
                'type' => $type,
                'config' => ['options' => [
                    ['id' => 'a', 'label' => 'Coral', 'color' => '#ff6f61'],
                    ['id' => 'b', 'label' => 'Old', 'color' => '#fdab3d'],
                ]],
            ])
            ->assertCreated();

        $column = BoardColumn::query()->where('board_id', $this->board->id)->where('key', "custom_{$index}")->firstOrFail();
        expect(collect($column->config['options'])->pluck('color')->all())->toBe(['#ff6f61', TonkPalette::AMBER]);
    }
});

test('a duplicated column carries its custom label colors', function () {
    $column = createCustomColorStatusColumn($this->board, [
        ['id' => 'a', 'label' => 'Coral', 'color' => '#ff6f61', 'is_active' => true],
    ]);

    $this->actingAs($this->user, 'api')
        ->postJson("/api/boards/{$this->board->id}/columns/{$column->id}/duplicate")
        ->assertCreated()
        ->assertJsonPath('column.config.options.0.color', '#ff6f61');
});

test('changing a column type keeps its custom option colors', function () {
    $column = createCustomColorStatusColumn($this->board, [
        ['id' => 'a', 'label' => 'Coral', 'color' => '#ff6f61', 'is_active' => true],
    ]);

    $column->update(['type' => BoardColumn::TYPE_LABEL]);

    expect($column->fresh()->config['options'][0]['color'])->toBe('#ff6f61');
});

test('a tag is created and recolored with a custom color, a legacy color still moves to Tonk', function () {
    $created = $this->actingAs($this->user, 'api')
        ->postJson("/api/boards/{$this->board->id}/tags", ['label' => '#brand', 'color' => '#14B8A6'])
        ->assertCreated()
        ->assertJsonPath('tag.color', '#14b8a6');
    $tag_id = $created->json('tag.id');

    $this->actingAs($this->user, 'api')
        ->patchJson("/api/boards/{$this->board->id}/tags/{$tag_id}", ['color' => '#3d5afe'])
        ->assertOk();
    expect(BoardTag::findOrFail($tag_id)->color)->toBe('#3d5afe');

    $this->actingAs($this->user, 'api')
        ->patchJson("/api/boards/{$this->board->id}/tags/{$tag_id}", ['color' => '#e2445c'])
        ->assertOk();
    expect(BoardTag::findOrFail($tag_id)->color)->toBe(TonkPalette::RED);
});

test('a tag saved with a value that is not a color falls back to Slate', function () {
    $tag = $this->board->tags()->create(['label' => '#odd', 'color' => 'blue', 'position' => 0]);

    expect($tag->fresh()->color)->toBe(TonkPalette::SLATE);
});

test('a group takes a custom accent color on create and update, and keeps it when duplicated', function () {
    $created = $this->actingAs($this->user, 'api')
        ->postJson("/api/boards/{$this->board->id}/groups", ['name' => 'Launch', 'accent_color' => '#FF6F61'])
        ->assertCreated()
        ->assertJsonPath('group.accent_color', '#ff6f61');
    $group_id = $created->json('group.id');

    $this->actingAs($this->user, 'api')
        ->patchJson("/api/boards/{$this->board->id}/groups/{$group_id}", ['accent_color' => '#3d5afe'])
        ->assertOk()
        ->assertJsonPath('group.accent_color', '#3d5afe');

    $this->actingAs($this->user, 'api')
        ->postJson("/api/boards/{$this->board->id}/groups/{$group_id}/duplicate")
        ->assertCreated()
        ->assertJsonPath('group.accent_color', '#3d5afe');
});

test('a group color that is not a 6 digit hex is rejected', function () {
    $group = BoardGroup::factory()->create(['board_id' => $this->board->id, 'accent_color' => TonkPalette::BLUE]);

    $this->actingAs($this->user, 'api')
        ->patchJson("/api/boards/{$this->board->id}/groups/{$group->id}", ['accent_color' => 'coral'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('accent_color');

    expect($group->fresh()->accent_color)->toBe(TonkPalette::BLUE);
});

test('profile field dropdown choices keep custom colors set by an admin', function () {
    $this->seed(RolePermissionSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $response = $this->actingAs($admin, 'api')->postJson('/api/admin/profile-fields', [
        'name' => 'Office',
        'type' => UserProfileField::TYPE_DROPDOWN,
        'options' => [['id' => 'ny', 'label' => 'New York', 'color' => '#14b8a6']],
    ])->assertCreated();
    $field_id = $response->json('field.id');

    $this->actingAs($admin, 'api')
        ->patchJson("/api/admin/profile-fields/{$field_id}", ['options' => [
            ['id' => 'ny', 'label' => 'New York', 'color' => '#FF6F61'],
            ['id' => 'la', 'label' => 'Los Angeles', 'color' => '#a25ddc'],
        ]])
        ->assertOk()
        ->assertJsonPath('field.options.0.color', '#ff6f61')
        ->assertJsonPath('field.options.1.color', TonkPalette::LAVENDER);
});

test('board:snap-tonk-colors still moves custom colors onto Tonk when an admin runs it on purpose', function () {
    $column = createCustomColorStatusColumn($this->board, [
        ['id' => 'a', 'label' => 'Coral', 'color' => '#ff6f61', 'is_active' => true],
    ]);
    expect($column->fresh()->config['options'][0]['color'])->toBe('#ff6f61');

    $this->artisan('board:snap-tonk-colors', ['--board' => $this->board->id])->assertSuccessful();

    expect($column->fresh()->config['options'][0]['color'])->toBe(TonkPalette::nearest('#ff6f61'));
});
