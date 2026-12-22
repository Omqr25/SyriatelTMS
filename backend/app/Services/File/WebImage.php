<?php

namespace App\Services\File;

use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

class WebImage
{
    public function encode(UploadedFile $file, int $maxEdge): string
    {
        $size = @getimagesize($file->getPathname());
        if (!$size || $size[0] * $size[1] > 20_000_000) {
            throw ValidationException::withMessages(['image' => __('gallery.image_dimensions')]);
        }

        abort_unless(function_exists('imagewebp') && (imagetypes() & IMG_WEBP), 503, __('gallery.image_processing_unavailable'));

        $image = @imagecreatefromstring($file->get());
        if (!$image) {
            throw ValidationException::withMessages(['image' => __('gallery.image_invalid')]);
        }

        $image = $this->resize($image, $maxEdge);

        if ($size[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $orientation = (int) (@exif_read_data($file->getPathname())['Orientation'] ?? 1);
            $image = $this->orient($image, $orientation);
        }

        return $this->toWebp($image);
    }

    public function thumbnail(string $webp, int $maxEdge): string
    {
        $image = @imagecreatefromstring($webp);
        abort_unless($image, 500, __('gallery.storage_error'));

        $thumbnail = $this->resize($image, $maxEdge);

        return $thumbnail === $image ? $webp : $this->toWebp($thumbnail);
    }

    private function resize(GdImage $image, int $maxEdge): GdImage
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $scale = $maxEdge / max($width, $height);
        if ($scale >= 1) {
            return $image;
        }
        $resized = imagescale($image, max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)));
        abort_unless($resized, 500, __('gallery.storage_error'));

        return $resized;
    }

    private function toWebp(GdImage $image): string
    {
        // Re-encoding makes the file suitable for web viewing and drops source
        // EXIF data (including camera details and GPS coordinates).
        imagepalettetotruecolor($image);
        imagealphablending($image, false);
        imagesavealpha($image, true);

        $stream = fopen('php://temp', 'w+b');

        try {
            abort_unless(imagewebp($image, $stream, 86) && ftell($stream) > 0, 500, __('gallery.storage_error'));
            rewind($stream);
            return stream_get_contents($stream);
        } finally {
            fclose($stream);
        }
    }

    private function orient(GdImage $image, int $orientation): GdImage
    {
        if (in_array($orientation, [2, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        } elseif ($orientation === 4) {
            imageflip($image, IMG_FLIP_VERTICAL);
        }

        $angle = match ($orientation) {
            3 => 180,
            5, 8 => 90,
            6, 7 => -90,
            default => 0,
        };

        return $angle !== 0 ? (imagerotate($image, $angle, 0) ?: $image) : $image;
    }
}
