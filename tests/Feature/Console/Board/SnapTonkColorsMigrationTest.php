<?php

use App\Models\BoardColumn;
use App\Models\BoardGroup;
use App\Models\Workspace;
use App\Models\WorkspaceNavigationItem;
use App\Support\TonkPalette;
use Illuminate\Support\Facades\DB;

/** The 2026_12_09 migration, run by hand against the test database. */
function snapTonkColorsMigration(): object
{
    return require database_path('migrations/2026_12_09_120000_snap_saved_colors_to_tonk_palette.php');
}

beforeEach(function () {
    $workspace = Workspace::factory()->create();
    $this->board = WorkspaceNavigationItem::factory()->create([
        'workspace_id' => $workspace->id,
        'type' => WorkspaceNavigationItem::TYPE_LEAF,
        'parent_id' => null,
    ]);
    $this->status = BoardColumn::factory()->create(['board_id' => $this->board->id, 'type' => BoardColumn::TYPE_STATUS, 'config' => []]);
    $this->group = BoardGroup::factory()->create(['board_id' => $this->board->id]);
    $this->tag = $this->board->tags()->create(['label' => '#seo', 'color' => TonkPalette::RED, 'position' => 0]);

    // Colors saved before the snap rule existed, written raw so no model hook moves them.
    DB::table('board_columns')->where('id', $this->status->id)->update(['config' => json_encode(['options' => [
        ['id' => 'done', 'label' => 'Done', 'color' => '#00c875'],
        ['id' => 'custom', 'label' => 'Custom', 'color' => '#DC7906'],
        ['id' => 'tonk', 'label' => 'Tonk', 'color' => TonkPalette::TEAL],
    ]])]);
    DB::table('board_groups')->where('id', $this->group->id)->update(['accent_color' => '#c4c4c4']);
    DB::table('board_tags')->where('id', $this->tag->id)->update(['color' => '#0ba5ec']);
    DB::table('tonk_color_backups')->delete();
});

test('up moves every saved label, tag and group color onto Tonk, and down puts them back', function () {
    $migration = snapTonkColorsMigration();
    $migration->up();

    expect(collect($this->status->fresh()->config['options'])->pluck('color')->all())
        ->toBe([TonkPalette::GREEN, TonkPalette::ORANGE, TonkPalette::TEAL])
        ->and($this->group->fresh()->accent_color)->toBe(TonkPalette::SLATE)
        ->and($this->tag->fresh()->color)->toBe(TonkPalette::BLUE)
        ->and(DB::table('tonk_color_backups')->whereIn('table_name', ['board_columns', 'board_groups', 'board_tags'])->count())->toBe(4);

    $migration->down();

    expect(collect($this->status->fresh()->config['options'])->pluck('color')->all())
        ->toBe(['#00c875', '#DC7906', TonkPalette::TEAL])
        ->and($this->group->fresh()->accent_color)->toBe('#c4c4c4')
        ->and($this->tag->fresh()->color)->toBe('#0ba5ec');

    $migration->up();
});

test('running it twice changes nothing the second time', function () {
    $migration = snapTonkColorsMigration();
    $migration->up();
    $backup_count = DB::table('tonk_color_backups')->count();

    $migration->up();

    expect(DB::table('tonk_color_backups')->count())->toBe($backup_count);
});
