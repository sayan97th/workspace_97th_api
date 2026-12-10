<?php

namespace App\Console\Commands\Board;

use App\Support\TonkPalette;

/**
 * Moves every saved color onto Tonk's palette ({@see TonkPalette::snap()}): known
 * colors take their meaning based Tonk pair, any other hex (custom picks, imports)
 * the closest Tonk color. Colors already in the palette are left alone, so running
 * it twice is safe. The 2026_12_09 migration did this once for every board; this
 * command is for re-running it on chosen boards.
 */
// php artisan board:snap-tonk-colors --board=4767811559 --dry-run
// php artisan board:snap-tonk-colors --all --dry-run
class SnapTonkColorsCommand extends RemapBoardColorsCommand
{
    protected $signature = 'board:snap-tonk-colors'.self::SHARED_OPTIONS;

    protected $description = 'Move every saved label, tag, group and folder color onto the Tonk palette, custom colors included';

    protected function remappedColor(string $color): ?string
    {
        return TonkPalette::contains($color) ? null : TonkPalette::snap($color);
    }
}
