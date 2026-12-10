<?php

use App\Models\BoardColumn;
use App\Models\BoardGroup;
use App\Models\Workspace;
use App\Models\WorkspaceNavigationItem;
use App\Support\ColorPalette;
use App\Support\TonkPalette;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $workspace = Workspace::factory()->create();
    $this->board = WorkspaceNavigationItem::factory()->create([
        'workspace_id' => $workspace->id,
        'type' => WorkspaceNavigationItem::TYPE_LEAF,
        'parent_id' => null,
    ]);
    $this->folder = WorkspaceNavigationItem::factory()->create([
        'workspace_id' => $workspace->id,
        'parent_id' => null,
        'color' => '#00c875',
    ]);
    $this->group = BoardGroup::factory()->create(['board_id' => $this->board->id, 'accent_color' => '#579bfc']);
    $this->status = BoardColumn::factory()->create([
        'board_id' => $this->board->id,
        'type' => BoardColumn::TYPE_STATUS,
        'config' => ['options' => [
            ['id' => 'done', 'label' => 'Done', 'color' => ColorPalette::GREEN],
            ['id' => 'prod', 'label' => 'In Prod', 'color' => ColorPalette::FOREST],
            ['id' => 'custom', 'label' => 'Custom', 'color' => '#123456'],
            ['id' => 'tonk', 'label' => 'Already Tonk', 'color' => TonkPalette::TEAL],
        ]],
    ]);
    $this->button = BoardColumn::factory()->create([
        'board_id' => $this->board->id,
        'type' => BoardColumn::TYPE_BUTTON,
        'config' => ['button_label' => 'Click me', 'button_color' => '#579bfc'],
    ]);
    $this->tag = $this->board->tags()->create(['label' => '#seo', 'color' => ColorPalette::RED, 'position' => 0]);

    // Saving now snaps labels onto Tonk, so the old colors these commands remap are written raw, as saved data from before.
    DB::table('board_columns')->where('id', $this->status->id)->update(['config' => json_encode(['options' => [
        ['id' => 'done', 'label' => 'Done', 'color' => ColorPalette::GREEN],
        ['id' => 'prod', 'label' => 'In Prod', 'color' => ColorPalette::FOREST],
        ['id' => 'custom', 'label' => 'Custom', 'color' => '#123456'],
        ['id' => 'tonk', 'label' => 'Already Tonk', 'color' => TonkPalette::TEAL],
    ]])]);
    DB::table('board_groups')->where('id', $this->group->id)->update(['accent_color' => '#579bfc']);
    DB::table('board_tags')->where('id', $this->tag->id)->update(['color' => ColorPalette::RED]);
});

test('known colors move onto Tonk\'s palette, custom and Tonk colors stay', function () {
    $this->artisan('board:apply-tonk-colors', ['--all' => true, '--force' => true])->assertSuccessful();

    expect(collect($this->status->fresh()->config['options'])->pluck('color')->all())
        ->toBe([TonkPalette::GREEN, TonkPalette::MOSS, '#123456', TonkPalette::TEAL])
        ->and($this->button->fresh()->config['button_color'])->toBe(TonkPalette::BLUE)
        ->and($this->tag->fresh()->color)->toBe(TonkPalette::RED)
        ->and($this->group->fresh()->accent_color)->toBe(TonkPalette::BLUE)
        ->and($this->folder->fresh()->color)->toBe(TonkPalette::GREEN);
});

test('running it twice changes nothing the second time', function () {
    $this->artisan('board:apply-tonk-colors', ['--all' => true, '--force' => true])->assertSuccessful();
    $config = $this->status->fresh()->config;

    $this->artisan('board:apply-tonk-colors', ['--all' => true, '--dry-run' => true])
        ->expectsTable(['Record', 'Would change'], [['options', 0], ['buttons', 0], ['tags', 0], ['groups', 0], ['folders', 0]])
        ->assertSuccessful();
    expect($this->status->fresh()->config)->toBe($config);
});

test('the rollback command restores what apply changed', function () {
    $this->artisan('board:apply-tonk-colors', ['--all' => true, '--force' => true])->assertSuccessful();
    $this->artisan('board:remap-palette-colors', ['--all' => true, '--force' => true])->assertSuccessful();

    expect(collect($this->status->fresh()->config['options'])->pluck('color')->all())
        ->toBe([ColorPalette::GREEN, ColorPalette::FOREST, '#123456', ColorPalette::OCEAN])
        ->and($this->tag->fresh()->color)->toBe(ColorPalette::RED);
});

test('a dry run writes nothing', function () {
    $this->artisan('board:apply-tonk-colors', ['--all' => true, '--dry-run' => true])
        ->expectsOutputToContain('Dry run, nothing was written.')
        ->assertSuccessful();

    expect($this->status->fresh()->config['options'][0]['color'])->toBe(ColorPalette::GREEN)
        ->and($this->folder->fresh()->color)->toBe('#00c875');
});

test('--only limits the run to the given record types', function () {
    $this->artisan('board:apply-tonk-colors', ['--all' => true, '--force' => true, '--only' => ['tags', 'groups']])->assertSuccessful();

    expect($this->tag->fresh()->color)->toBe(TonkPalette::RED)
        ->and($this->group->fresh()->accent_color)->toBe(TonkPalette::BLUE)
        ->and($this->status->fresh()->config['options'][0]['color'])->toBe(ColorPalette::GREEN)
        ->and($this->button->fresh()->config['button_color'])->toBe('#579bfc')
        ->and($this->folder->fresh()->color)->toBe('#00c875');
});

test('an unknown --only type is refused', function () {
    $this->artisan('board:apply-tonk-colors', ['--all' => true, '--only' => ['colums']])
        ->expectsOutputToContain('Unknown record type: colums')
        ->assertFailed();
});

test('--board limits the run to the given boards and skips folders', function () {
    $this->artisan('board:apply-tonk-colors', ['--board' => [$this->board->id]])->assertSuccessful();

    expect($this->status->fresh()->config['options'][0]['color'])->toBe(TonkPalette::GREEN)
        ->and($this->folder->fresh()->color)->toBe('#00c875');
});

test('an unknown --board id is refused and nothing changes', function () {
    $this->artisan('board:apply-tonk-colors', ['--board' => [$this->board->id, 9999999999]])
        ->expectsOutputToContain('Unknown board id: 9999999999')
        ->assertExitCode(2);

    expect($this->group->fresh()->accent_color)->toBe('#579bfc');
});

test('a run needs --board or --all', function () {
    $this->artisan('board:apply-tonk-colors')
        ->expectsOutputToContain('Choose the boards')
        ->assertExitCode(2);

    expect($this->group->fresh()->accent_color)->toBe('#579bfc');
});

test('--board and --all together are refused', function () {
    $this->artisan('board:apply-tonk-colors', ['--board' => [$this->board->id], '--all' => true])
        ->expectsOutputToContain('Use either --board or --all, not both.')
        ->assertExitCode(2);
});

test('--all previews the changes and writes them once confirmed', function () {
    $this->artisan('board:apply-tonk-colors', ['--all' => true])
        ->expectsOutputToContain('Preview of every board and folder, nothing is written yet')
        ->expectsTable(['Record', 'Would change'], [['options', 2], ['buttons', 1], ['tags', 1], ['groups', 1], ['folders', 1]])
        ->expectsConfirmation('Apply these 6 color changes to every board and folder?', 'yes')
        ->expectsTable(['Record', 'Changed'], [['options', 2], ['buttons', 1], ['tags', 1], ['groups', 1], ['folders', 1]])
        ->assertSuccessful();

    expect($this->tag->fresh()->color)->toBe(TonkPalette::RED)
        ->and($this->folder->fresh()->color)->toBe(TonkPalette::GREEN);
});

test('--all writes nothing when the confirmation is declined', function () {
    $this->artisan('board:apply-tonk-colors', ['--all' => true])
        ->expectsConfirmation('Apply these 6 color changes to every board and folder?', 'no')
        ->expectsOutputToContain('Cancelled, nothing was written.')
        ->assertSuccessful();

    expect($this->tag->fresh()->color)->toBe(ColorPalette::RED)
        ->and($this->group->fresh()->accent_color)->toBe('#579bfc')
        ->and($this->folder->fresh()->color)->toBe('#00c875');
});

test('--all does not ask when every color is already up to date', function () {
    $this->artisan('board:apply-tonk-colors', ['--all' => true, '--force' => true])->assertSuccessful();

    $this->artisan('board:apply-tonk-colors', ['--all' => true])
        ->expectsOutputToContain('Every saved color is already up to date, nothing to change.')
        ->doesntExpectOutputToContain('Apply these')
        ->assertSuccessful();
});

test('--all without an answer, like a non interactive run, writes nothing', function () {
    // Artisan::call never answers questions, so confirm() falls back to its default, No.
    $exit_code = Artisan::call('board:apply-tonk-colors', ['--all' => true, '--no-interaction' => true]);

    expect($exit_code)->toBe(0)
        ->and(Artisan::output())->toContain('Cancelled, nothing was written.')
        ->and($this->tag->fresh()->color)->toBe(ColorPalette::RED);
});

test('--board does not ask for confirmation', function () {
    $this->artisan('board:apply-tonk-colors', ['--board' => [$this->board->id]])
        ->doesntExpectOutputToContain('Apply these')
        ->assertSuccessful();

    expect($this->tag->fresh()->color)->toBe(TonkPalette::RED);
});
