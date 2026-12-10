<?php

use App\Models\BoardColumn;
use App\Models\BoardGroup;
use App\Models\UserProfileField;
use App\Models\Workspace;
use App\Models\WorkspaceNavigationItem;
use App\Support\TonkPalette;

beforeEach(function () {
    $workspace = Workspace::factory()->create();
    $this->board = WorkspaceNavigationItem::factory()->create([
        'workspace_id' => $workspace->id,
        'type' => WorkspaceNavigationItem::TYPE_LEAF,
        'parent_id' => null,
    ]);
});

test('Status, Label, Dropdown and Tags options move old palette colors to Tonk and keep custom colors, whatever path saves them', function () {
    foreach (BoardColumn::LABEL_OPTION_TYPES as $type) {
        $column = BoardColumn::factory()->create([
            'board_id' => $this->board->id,
            'type' => $type,
            'config' => ['options' => [
                ['id' => 'done', 'label' => 'Done', 'color' => '#00c875'],
                ['id' => 'custom', 'label' => 'Custom', 'color' => '#0BA5EC'],
                ['id' => 'tonk', 'label' => 'Tonk', 'color' => TonkPalette::PLUM],
            ]],
        ]);

        expect(collect($column->fresh()->config['options'])->pluck('color')->all())
            ->toBe([TonkPalette::GREEN, '#0ba5ec', TonkPalette::PLUM]);
    }
});

test('editing a label color later is snapped too', function () {
    $column = BoardColumn::factory()->create([
        'board_id' => $this->board->id,
        'type' => BoardColumn::TYPE_STATUS,
        'config' => ['options' => [['id' => 'a', 'label' => 'A', 'color' => TonkPalette::RED]]],
    ]);

    $column->update(['config' => ['options' => [['id' => 'a', 'label' => 'A', 'color' => '#ffcb00']]]]);

    expect($column->fresh()->config['options'][0]['color'])->toBe(TonkPalette::AMBER);
});

test('options kept on a column of another type are snapped too', function () {
    $column = BoardColumn::factory()->create([
        'board_id' => $this->board->id,
        'type' => BoardColumn::TYPE_PEOPLE,
        'config' => ['options' => [['id' => 'a', 'label' => 'A', 'color' => '#fdab3d']]],
    ]);

    expect($column->fresh()->config['options'][0]['color'])->toBe(TonkPalette::AMBER);
});

test('changing a column type snaps the options it brings back', function () {
    $column = BoardColumn::factory()->create([
        'board_id' => $this->board->id,
        'type' => BoardColumn::TYPE_TEXT,
        'config' => ['options' => [['id' => 'a', 'label' => 'A', 'color' => TonkPalette::RED]]],
    ]);
    BoardColumn::query()->whereKey($column->id)->update(['config' => json_encode(['options' => [['id' => 'a', 'label' => 'A', 'color' => '#e2445c']]])]);

    $column->refresh()->update(['type' => BoardColumn::TYPE_STATUS]);

    expect($column->fresh()->config['options'][0]['color'])->toBe(TonkPalette::RED);
});

test('columns without options keep their config untouched', function () {
    $column = BoardColumn::factory()->create([
        'board_id' => $this->board->id,
        'type' => BoardColumn::TYPE_TEXT,
        'config' => ['placeholder' => 'Write here'],
    ]);

    expect($column->fresh()->config)->toBe(['placeholder' => 'Write here']);
});

test('tags, groups and profile field choices are saved as Tonk colors', function () {
    $tag = $this->board->tags()->create(['label' => '#seo', 'color' => '#e2445c', 'position' => 0]);
    $group = BoardGroup::factory()->create(['board_id' => $this->board->id, 'accent_color' => '#579bfc']);
    $field = UserProfileField::create([
        'name' => 'Team',
        'type' => UserProfileField::TYPE_DROPDOWN,
        'options' => [['id' => 'a', 'label' => 'Design', 'color' => '#a25ddc']],
        'position' => 0,
    ]);

    expect($tag->fresh()->color)->toBe(TonkPalette::RED)
        ->and($group->fresh()->accent_color)->toBe(TonkPalette::BLUE)
        ->and($field->fresh()->options[0]['color'])->toBe(TonkPalette::LAVENDER);
});

test('custom colors on tags, groups and profile field choices are kept', function () {
    $tag = $this->board->tags()->create(['label' => '#ads', 'color' => '#dc7906', 'position' => 0]);
    $group = BoardGroup::factory()->create(['board_id' => $this->board->id, 'accent_color' => '#3D5AFE']);
    $field = UserProfileField::create([
        'name' => 'Office',
        'type' => UserProfileField::TYPE_DROPDOWN,
        'options' => [['id' => 'a', 'label' => 'Remote', 'color' => '#14b8a6']],
        'position' => 0,
    ]);

    expect($tag->fresh()->color)->toBe('#dc7906')
        ->and($group->fresh()->accent_color)->toBe('#3d5afe')
        ->and($field->fresh()->options[0]['color'])->toBe('#14b8a6');
});

test('a custom label color edited in Edit Labels survives the save', function () {
    $column = BoardColumn::factory()->create([
        'board_id' => $this->board->id,
        'type' => BoardColumn::TYPE_STATUS,
        'config' => ['options' => [['id' => 'a', 'label' => 'A', 'color' => TonkPalette::RED]]],
    ]);

    $column->update(['config' => ['options' => [['id' => 'a', 'label' => 'A', 'color' => '#ff6f61']]]]);

    expect($column->fresh()->config['options'][0]['color'])->toBe('#ff6f61');
});
