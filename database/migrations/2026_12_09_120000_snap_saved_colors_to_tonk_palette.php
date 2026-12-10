<?php

use App\Support\TonkPalette;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Client "Color Fixes", round 2: "We'd like all labels on the site to use these
 * hex codes". Saved colors from older palettes, monday.com imports and custom picks
 * still showed on existing boards, so every saved color is moved onto Tonk's
 * palette with {@see TonkPalette::snap()}: Status, Label and Dropdown options, board
 * tags, profile field choices, group colors, Button columns, folder and workspace
 * badges. Colors already in the palette are left as they are.
 *
 * Every change is written to `tonk_color_backups` first, so `down()` puts the old
 * colors back (only where the record still holds the color this migration set).
 */
return new class extends Migration
{
    private const BACKUP_TABLE = 'tonk_color_backups';

    /** Column types whose `config.options[].color` are label colors. */
    private const OPTION_COLUMN_TYPES = ['status', 'label', 'dropdown'];

    /** Plain color columns: table => color column. */
    private const COLOR_COLUMNS = [
        'board_tags' => 'color',
        'board_groups' => 'accent_color',
        'workspace_navigation_items' => 'color',
        'workspaces' => 'color',
    ];

    public function up(): void
    {
        if (! Schema::hasTable(self::BACKUP_TABLE)) {
            Schema::create(self::BACKUP_TABLE, function (Blueprint $table) {
                $table->id();
                $table->string('table_name', 64);
                $table->unsignedBigInteger('record_id');
                // "color" for a plain column, "options.{index}" or "button_color" inside a JSON column.
                $table->string('path', 64);
                $table->string('old_color', 20);
                $table->string('new_color', 20);
                $table->timestamp('created_at')->nullable();
                $table->index(['table_name', 'record_id']);
            });
        }

        $this->snapBoardColumns();
        $this->snapProfileFields();
        foreach (self::COLOR_COLUMNS as $table => $column) {
            $this->snapColorColumn($table, $column);
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::BACKUP_TABLE)) {
            return;
        }

        DB::table(self::BACKUP_TABLE)->orderByDesc('id')->chunk(500, function ($backups) {
            foreach ($backups as $backup) {
                $this->restore($backup);
            }
        });

        Schema::dropIfExists(self::BACKUP_TABLE);
    }

    private function snapBoardColumns(): void
    {
        DB::table('board_columns')
            ->whereIn('type', [...self::OPTION_COLUMN_TYPES, 'button'])
            ->orderBy('id')
            ->chunkById(500, function ($columns) {
                foreach ($columns as $column) {
                    $config = json_decode((string) $column->config, true);
                    if (! is_array($config)) {
                        continue;
                    }
                    $backups = [];

                    if (in_array($column->type, self::OPTION_COLUMN_TYPES, true)) {
                        foreach ($config['options'] ?? [] as $index => $option) {
                            $next_color = $this->nextColor(is_array($option) ? ($option['color'] ?? null) : null);
                            if ($next_color !== null) {
                                $backups[] = $this->backupRow('board_columns', $column->id, "options.{$index}", $option['color'], $next_color);
                                $config['options'][$index]['color'] = $next_color;
                            }
                        }
                    }

                    $next_button_color = $column->type === 'button' ? $this->nextColor($config['button_color'] ?? null) : null;
                    if ($next_button_color !== null) {
                        $backups[] = $this->backupRow('board_columns', $column->id, 'button_color', $config['button_color'], $next_button_color);
                        $config['button_color'] = $next_button_color;
                    }

                    if ($backups !== []) {
                        DB::table(self::BACKUP_TABLE)->insert($backups);
                        DB::table('board_columns')->where('id', $column->id)->update(['config' => json_encode($config)]);
                    }
                }
            });
    }

    private function snapProfileFields(): void
    {
        if (! Schema::hasTable('user_profile_fields')) {
            return;
        }

        DB::table('user_profile_fields')->whereNotNull('options')->orderBy('id')->chunkById(500, function ($fields) {
            foreach ($fields as $field) {
                $options = json_decode((string) $field->options, true);
                if (! is_array($options)) {
                    continue;
                }
                $backups = [];
                foreach ($options as $index => $option) {
                    $next_color = $this->nextColor(is_array($option) ? ($option['color'] ?? null) : null);
                    if ($next_color !== null) {
                        $backups[] = $this->backupRow('user_profile_fields', $field->id, "options.{$index}", $option['color'], $next_color);
                        $options[$index]['color'] = $next_color;
                    }
                }
                if ($backups !== []) {
                    DB::table(self::BACKUP_TABLE)->insert($backups);
                    DB::table('user_profile_fields')->where('id', $field->id)->update(['options' => json_encode($options)]);
                }
            }
        });
    }

    private function snapColorColumn(string $table, string $column): void
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return;
        }

        DB::table($table)->whereNotNull($column)->orderBy('id')->chunkById(500, function ($records) use ($table, $column) {
            foreach ($records as $record) {
                $next_color = $this->nextColor($record->{$column});
                if ($next_color === null) {
                    continue;
                }
                DB::table(self::BACKUP_TABLE)->insert($this->backupRow($table, $record->id, $column, $record->{$column}, $next_color));
                DB::table($table)->where('id', $record->id)->update([$column => $next_color]);
            }
        });
    }

    /** The Tonk color to store instead of `$color`, null when it is not a hex or is already Tonk's. */
    private function nextColor(mixed $color): ?string
    {
        if (! is_string($color) || TonkPalette::contains($color)) {
            return null;
        }

        return TonkPalette::snap($color);
    }

    /** @return array<string, mixed> */
    private function backupRow(string $table, int $record_id, string $path, string $old_color, string $new_color): array
    {
        return [
            'table_name' => $table,
            'record_id' => $record_id,
            'path' => $path,
            'old_color' => substr($old_color, 0, 20),
            'new_color' => $new_color,
            'created_at' => now(),
        ];
    }

    /** Puts one backed up color back, only when the record still holds the color the migration set. */
    private function restore(object $backup): void
    {
        $table = $backup->table_name;
        if (! Schema::hasTable($table)) {
            return;
        }

        if (! str_starts_with($backup->path, 'options.') && $backup->path !== 'button_color') {
            DB::table($table)
                ->where('id', $backup->record_id)
                ->where($backup->path, $backup->new_color)
                ->update([$backup->path => $backup->old_color]);

            return;
        }

        $json_column = $table === 'board_columns' ? 'config' : 'options';
        $record = DB::table($table)->where('id', $backup->record_id)->first([$json_column]);
        $data = $record ? json_decode((string) $record->{$json_column}, true) : null;
        if (! is_array($data)) {
            return;
        }

        if ($backup->path === 'button_color') {
            if (($data['button_color'] ?? null) !== $backup->new_color) {
                return;
            }
            $data['button_color'] = $backup->old_color;
        } else {
            $index = substr($backup->path, strlen('options.'));
            $options = $table === 'board_columns' ? ($data['options'] ?? null) : $data;
            if (! is_array($options) || ($options[$index]['color'] ?? null) !== $backup->new_color) {
                return;
            }
            $options[$index]['color'] = $backup->old_color;
            if ($table === 'board_columns') {
                $data['options'] = $options;
            } else {
                $data = $options;
            }
        }

        DB::table($table)->where('id', $backup->record_id)->update([$json_column => json_encode($data)]);
    }
};
