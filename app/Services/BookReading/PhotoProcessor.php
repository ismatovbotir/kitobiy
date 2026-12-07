<?php

namespace App\Services\BookReading;

use GdImage;

/**
 * Prepares book photos for Claude and cuts the cover out of a photo with GD
 * (no extra package). GD cannot straighten a photo taken at an angle
 * (perspective); the cover is cropped to the box around it.
 */
class PhotoProcessor
{
    /** Claude 4.7 and later read images up to this long edge... */
    public const int MAX_EDGE = 2576;

    /** ...and this many 28×28 tiles; most photos hit this limit first. */
    public const int MAX_TILES = 4784;

    public const int MAX_BYTES = 20 * 1024 * 1024;

    /** About 50 megapixels: GD needs ~4 bytes per pixel. */
    public const int MAX_PIXELS = 50_000_000;

    public const int JPEG_QUALITY = 85;

    /** The stored cover's longest side. */
    public const int COVER_MAX_EDGE = 1280;

    /**
     * Null when the bytes are not a JPEG, PNG or WebP image we can open.
     */
    public function prepare(string $bytes): ?PreparedPhoto
    {
        if ($bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            return null;
        }

        $info = @getimagesizefromstring($bytes);

        if ($info === false
            || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)
            || $info[0] * $info[1] > self::MAX_PIXELS) {
            return null;
        }

        $image = @imagecreatefromstring($bytes);

        if ($image === false) {
            return null;
        }

        $angle = $info[2] === IMAGETYPE_JPEG ? $this->exifRotation($bytes) : 0;

        if ($angle !== 0) {
            $image = imagerotate($image, $angle, 0);
        }

        [$width, $height] = self::sizeForClaude(imagesx($image), imagesy($image));
        $sent = $width === imagesx($image) ? $image : $this->resized($image, $width, $height);

        return new PreparedPhoto($image, $this->jpeg($sent), $width, $height);
    }

    /**
     * The upright photo turned by `$rotation` degrees clockwise, cut to the box
     * (in the pixels Claude saw, before turning) and shrunk to a cover size.
     * Null when the box is too small to be a book.
     *
     * @param  array{x1: int|float, y1: int|float, x2: int|float, y2: int|float}  $box
     */
    public function cropCover(PreparedPhoto $photo, array $box, int $rotation = 0): ?string
    {
        $scale = $photo->scale();
        $maxX = imagesx($photo->upright);
        $maxY = imagesy($photo->upright);

        $x1 = (int) max(0, min($maxX, floor(min($box['x1'], $box['x2']) * $scale)));
        $y1 = (int) max(0, min($maxY, floor(min($box['y1'], $box['y2']) * $scale)));
        $x2 = (int) max(0, min($maxX, ceil(max($box['x1'], $box['x2']) * $scale)));
        $y2 = (int) max(0, min($maxY, ceil(max($box['y1'], $box['y2']) * $scale)));

        // Less than a tenth of the photo across is not a whole book cover.
        if ($x2 - $x1 < $maxX / 10 || $y2 - $y1 < $maxY / 10) {
            return null;
        }

        $cover = imagecrop($photo->upright, ['x' => $x1, 'y' => $y1, 'width' => $x2 - $x1, 'height' => $y2 - $y1]);

        if ($cover === false) {
            return null;
        }

        $rotation = (($rotation % 360) + 360) % 360;

        if (in_array($rotation, [90, 180, 270], true)) {
            // imagerotate turns counter-clockwise.
            $cover = imagerotate($cover, 360 - $rotation, 0);
        }

        $longest = max(imagesx($cover), imagesy($cover));

        if ($longest > self::COVER_MAX_EDGE) {
            $factor = self::COVER_MAX_EDGE / $longest;
            $cover = $this->resized($cover, max(1, (int) round(imagesx($cover) * $factor)), max(1, (int) round(imagesy($cover) * $factor)));
        }

        return $this->jpeg($cover);
    }

    /**
     * The size Claude would shrink an image to (vision-coordinates guide): the
     * largest one that fits both the long edge and the tile limit. Sending it at
     * this size means the coordinates Claude returns need no conversion.
     *
     * @return array{0: int, 1: int}
     */
    public static function sizeForClaude(int $width, int $height): array
    {
        $fits = fn (int $w, int $h): bool => (int) ceil($w / 28) * 28 <= self::MAX_EDGE
            && (int) ceil($h / 28) * 28 <= self::MAX_EDGE
            && (int) ceil($w / 28) * (int) ceil($h / 28) <= self::MAX_TILES;

        if ($fits($width, $height)) {
            return [$width, $height];
        }

        if ($height > $width) {
            [$h, $w] = self::sizeForClaude($height, $width);

            return [$w, $h];
        }

        $aspect = $width / $height;
        $low = 1;
        $high = $width;

        while ($low + 1 < $high) {
            $middle = intdiv($low + $high, 2);

            if ($fits($middle, max((int) round($middle / $aspect, 0, PHP_ROUND_HALF_EVEN), 1))) {
                $low = $middle;
            } else {
                $high = $middle;
            }
        }

        return [$low, max((int) round($low / $aspect, 0, PHP_ROUND_HALF_EVEN), 1)];
    }

    /**
     * Phone cameras store the rotation in EXIF instead of turning the pixels.
     * Telegram usually turns photos itself; files sent "as file" keep the tag.
     */
    private function exifRotation(string $bytes): int
    {
        if (! function_exists('exif_read_data')) {
            return 0;
        }

        $exif = @exif_read_data('data://image/jpeg;base64,'.base64_encode($bytes));

        return match ($exif['Orientation'] ?? null) {
            3 => 180,
            6 => 270,
            8 => 90,
            default => 0,
        };
    }

    private function resized(GdImage $image, int $width, int $height): GdImage
    {
        $resized = imagecreatetruecolor($width, $height);
        imagefill($resized, 0, 0, imagecolorallocate($resized, 255, 255, 255));
        imagecopyresampled($resized, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));

        return $resized;
    }

    private function jpeg(GdImage $image): string
    {
        ob_start();
        imagejpeg($image, null, self::JPEG_QUALITY);

        return (string) ob_get_clean();
    }
}
