<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;

/**
 * Shrinks an uploaded video thumbnail (cover image) so list pages stay light no matter what is
 * uploaded: e.g. a 3 MB 1080x1920 PNG becomes a ~100 KB 720x1280 JPEG.
 *
 * Best effort by design: whenever an image can't be processed (GD/EXIF missing, unsupported
 * format, huge bitmap, decode error) or doesn't need processing (already small and light),
 * optimize() returns null and the caller simply stores the original upload.
 */
class ThumbnailOptimizer
{
    /** Longest edge / shortest edge the stored image may have (a 1080x1920 cover -> 720x1280). */
    public const MAX_SHORT_SIDE = 720;
    public const MAX_LONG_SIDE  = 1280;

    public const JPEG_QUALITY = 82;

    /** Uploads within the size bounds AND at/below this many bytes are kept untouched (no re-encode loss). */
    public const KEEP_ORIGINAL_UNDER_BYTES = 200 * 1024;

    /** GD needs ~4 bytes per pixel to decode; skip anything bigger so memory_limit is never hit. */
    public const MAX_SOURCE_PIXELS = 16_000_000;

    /**
     * @return array{contents: string, extension: string}|null  null => keep the original upload
     */
    public function optimize(UploadedFile $file): ?array
    {
        try {
            return $this->process($file);
        } catch (\Throwable $e) {
            return null; // never block an upload because optimisation failed
        }
    }

    private function process(UploadedFile $file): ?array
    {
        if (!function_exists('imagecreatetruecolor') || !function_exists('imagejpeg')) {
            return null;
        }

        $path = $file->getRealPath();
        $info = $path ? @getimagesize($path) : false;
        if (!$info) {
            return null;
        }

        [$width, $height] = $info;
        $type = $info[2];

        if ($width < 1 || $height < 1 || $width * $height > self::MAX_SOURCE_PIXELS) {
            return null;
        }

        // JPEGs may carry an EXIF rotation (phone photos). Re-encoding drops that tag, so we must
        // apply it ourselves - and if we can't read EXIF at all, don't risk rotating it wrongly.
        $orientation = 1;
        if ($type === IMAGETYPE_JPEG) {
            if (!function_exists('exif_read_data')) {
                return null;
            }
            $exif = @exif_read_data($path);
            $orientation = (int) ($exif['Orientation'] ?? 1);

            // Mirrored orientations are extremely rare; don't risk mangling them - keep the original.
            if (in_array($orientation, [2, 4, 5, 7], true)) {
                return null;
            }
        }
        $quarterTurn = in_array($orientation, [6, 8], true); // width/height swap when displayed
        $displayW = $quarterTurn ? $height : $width;
        $displayH = $quarterTurn ? $width : $height;

        $scale = min(1, self::MAX_SHORT_SIDE / min($displayW, $displayH), self::MAX_LONG_SIDE / max($displayW, $displayH));

        // Small enough and light enough already (and no rotation to bake in): keep the original.
        if ($scale >= 1 && $orientation === 1 && $file->getSize() <= self::KEEP_ORIGINAL_UNDER_BYTES) {
            return null;
        }

        $src = match ($type) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($path),
            IMAGETYPE_PNG  => @imagecreatefrompng($path),
            IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false,
            default        => false,
        };
        if (!$src) {
            return null;
        }

        // Bake the EXIF rotation into the pixels. (GD rotates counter-clockwise for positive angles.)
        $angle = match ($orientation) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };
        if ($angle !== 0) {
            $rotated = imagerotate($src, $angle, 0);
            if ($rotated) {
                $src = $rotated; // the old GdImage is freed automatically (imagedestroy() is deprecated since PHP 8.5)
            }
        }

        $srcW = imagesx($src);
        $srcH = imagesy($src);
        $newW = max(1, (int) round($srcW * $scale));
        $newH = max(1, (int) round($srcH * $scale));

        $dst = imagecreatetruecolor($newW, $newH);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255)); // flatten any transparency onto white
        imagealphablending($dst, true);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $newW, $newH, $srcW, $srcH);
        imageinterlace($dst, true); // progressive JPEG: smaller and paints progressively

        ob_start();
        $ok = imagejpeg($dst, null, self::JPEG_QUALITY);
        $data = (string) ob_get_clean();

        // GdImage objects are freed automatically (imagedestroy() is a no-op since PHP 8.0, deprecated in 8.5).
        unset($src, $dst);

        if (!$ok || $data === '') {
            return null;
        }

        // Never make things worse: if nothing was shrunk, rotated or flattened and the re-encode
        // isn't smaller, keep the original.
        if ($scale >= 1 && $orientation === 1 && strlen($data) >= $file->getSize()) {
            return null;
        }

        return ['contents' => $data, 'extension' => 'jpg'];
    }
}
