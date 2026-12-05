<?php

namespace App\Services\Organization;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Intervention\Image\ImageManager;
use Throwable;

/**
 * Turns an uploaded favicon into a file every browser can draw without distortion.
 *
 * A browser always paints a tab icon in a square. A wide or tall upload is squeezed into it and a
 * tiny one is blown up on retina screens (macOS draws a tab icon at 32 px @2x, Safari bookmarks
 * and the Dock even larger), which is what made the icon look stretched and blurry. So a PNG or
 * WebP upload is never served as it arrives:
 *
 * - smaller than {@see self::MIN_SIDE} px on its short side, it is refused;
 * - larger than {@see self::MAX_SIDE} px, it is scaled down (never up) keeping its proportions;
 * - it is centered on a transparent square canvas, so nothing gets stretched;
 * - it is written again as PNG, which also drops metadata and anything that is not pixels.
 *
 * An `.ico` already holds its own square frames per size and GD cannot decode it, it is kept as is.
 */
class OrganizationFaviconService
{
    /** Below this the icon has no detail left to show on a retina tab. */
    public const MIN_SIDE = 32;

    /** Large enough for the macOS Dock and Safari bookmarks, small enough to stay a light download. */
    public const MAX_SIDE = 512;

    /** Same guard as the other image services, decoding a huge image could use hundreds of MB. */
    private const MAX_PIXELS = 40_000_000;

    /**
     * @return array{contents: string, extension: string}
     */
    public function normalize(UploadedFile $file): array
    {
        return $this->normalizeLocalFile($file->getRealPath(), $file->getClientOriginalExtension());
    }

    /**
     * Same rules for an image already on the local filesystem, used by
     * `organization:normalize-favicon` to fix a favicon stored before uploads were normalized.
     *
     * @return array{contents: string, extension: string}
     */
    public function normalizeLocalFile(string $local_path, string $extension): array
    {
        if (strtolower($extension) === 'ico') {
            return ['contents' => (string) file_get_contents($local_path), 'extension' => 'ico'];
        }

        $size = @getimagesize($local_path);
        if ($size === false) {
            throw ValidationException::withMessages(['file' => 'This file is not an image we can read. Try a PNG, ICO or WebP.']);
        }

        [$width, $height] = $size;
        if ($width * $height > self::MAX_PIXELS) {
            throw ValidationException::withMessages(['file' => 'This image is too large to process. Use a square PNG of 512 x 512 px.']);
        }
        if (min($width, $height) < self::MIN_SIDE) {
            throw ValidationException::withMessages(['file' => 'The favicon must be at least '.self::MIN_SIDE.' x '.self::MIN_SIDE.' px. A square PNG of 512 x 512 px looks sharpest.']);
        }

        try {
            $image = ImageManager::gd(autoOrientation: true, decodeAnimation: false, strip: true)->read($local_path);
            $image->scaleDown(self::MAX_SIDE, self::MAX_SIDE);
            $canvas_side = max($image->width(), $image->height());
            $image->pad($canvas_side, $canvas_side, 'transparent', 'center');

            return ['contents' => (string) $image->toPng(), 'extension' => 'png'];
        } catch (Throwable) {
            throw ValidationException::withMessages(['file' => 'This image could not be read. Try saving it again as PNG.']);
        }
    }
}
