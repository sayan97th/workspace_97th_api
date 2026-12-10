<?php

use App\Support\TonkPalette;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Client "Color Fixes", round 3: "We'd like all labels on the site to use these hex
 * codes". The round 2 migration only snapped Status, Label and Dropdown options, so
 * Tags column options and options kept on columns whose type was changed (a Status
 * column turned into People still holds its labels) kept monday.com colors.
 *
 * This snaps the options of every other column type with {@see TonkPalette::snap()}.
 * Changes go to the same `tonk_color_backups` table, tagged with this migration's
 * path prefix, so `down()` puts back only what this migration changed.
 */
return new class extends Migration
{
    private const BACKUP_TABLE = 'tonk_color_backups';

    /** Types the round 2 migration already snapped. */
    private const SNAPPED_TYPES = ['status', 'label', 'dropdown'];

    /** Backup path prefix, so these rows are told apart from round 2's "options.{index}". */
    private const PATH_PREFIX = 'remaining_options.';

    public function up(): void
    {
        if (! Schema::hasTable(self::BACKUP_TABLE)) {
            return;
        }

        DB::table('board_columns')
            ->whereNotIn('type', self::SNAPPED_TYPES)
            ->where('config', 'like', '%"options"%')
            ->orderBy('id')
            ->chunkById(500, function ($columns) {
                foreach ($columns as $column) {
                    $config = json_decode((string) $column->config, true);
                    if (! is_array($config) || ! is_array($config['options'] ?? null)) {
                        continue;
                    }

                    $backups = [];
                    foreach ($config['options'] as $index => $option) {
                        $color = is_array($option) ? ($option['color'] ?? null) : null;
                        if (! is_string($color) || TonkPalette::contains($color)) {
                            continue;
                        }
                        $next_color = TonkPalette::snap($color);
                        $backups[] = [
                            'table_name' => 'board_columns',
                            'record_id' => $column->id,
                            'path' => self::PATH_PREFIX.$index,
                            'old_color' => substr($color, 0, 20),
                            'new_color' => $next_color,
                            'created_at' => now(),
                        ];
                        $config['options'][$index]['color'] = $next_color;
                    }

                    if ($backups !== []) {
                        DB::table(self::BACKUP_TABLE)->insert($backups);
                        DB::table('board_columns')->where('id', $column->id)->update(['config' => json_encode($config)]);
                    }
                }
            });
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::BACKUP_TABLE)) {
            return;
        }

        DB::table(self::BACKUP_TABLE)
            ->where('table_name', 'board_columns')
            ->where('path', 'like', self::PATH_PREFIX.'%')
            ->orderByDesc('id')
            ->each(function ($backup) {
                $record = DB::table('board_columns')->where('id', $backup->record_id)->first(['config']);
                $config = $record ? json_decode((string) $record->config, true) : null;
                $index = substr($backup->path, strlen(self::PATH_PREFIX));
                // Only where the option still holds the color this migration set.
                if (! is_array($config) || ($config['options'][$index]['color'] ?? null) !== $backup->new_color) {
                    return;
                }
                $config['options'][$index]['color'] = $backup->old_color;
                DB::table('board_columns')->where('id', $backup->record_id)->update(['config' => json_encode($config)]);
            });

        DB::table(self::BACKUP_TABLE)
            ->where('table_name', 'board_columns')
            ->where('path', 'like', self::PATH_PREFIX.'%')
            ->delete();
    }
};
