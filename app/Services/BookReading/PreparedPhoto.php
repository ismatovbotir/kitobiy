<?php

namespace App\Services\BookReading;

use GdImage;

/**
 * A photo turned upright by its EXIF tag and shrunk to the size Claude reads,
 * so the pixel coordinates Claude returns fit this JPEG exactly. The upright
 * full-size image is kept for cropping the cover in good quality.
 */
final class PreparedPhoto
{
    public function __construct(
        public readonly GdImage $upright,
        public readonly string $jpeg,
        public readonly int $width,
        public readonly int $height,
    ) {}

    /**
     * From the size Claude saw to the size of the upright image.
     */
    public function scale(): float
    {
        return imagesx($this->upright) / $this->width;
    }

    /**
     * @return array{type: 'image', source: array{type: 'base64', mediaType: 'image/jpeg', data: string}}
     */
    public function imageBlock(): array
    {
        return [
            'type' => 'image',
            'source' => ['type' => 'base64', 'mediaType' => 'image/jpeg', 'data' => base64_encode($this->jpeg)],
        ];
    }
}
