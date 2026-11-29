<?php

namespace App\Services\Gallery;

use App\Services\File\WebImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class GalleryImage
{
    public function __construct(private readonly WebImage $images)
    {
    }

    public function store(UploadedFile $file): string
    {
        $contents = $this->images->encode($file, 1920);
        $path = 'gallery/'.Str::uuid().'.webp';

        try {
            abort_unless(Storage::disk('private')->put($path, $contents), 500, __('gallery.storage_error'));
        } catch (\Throwable $error) {
            $this->delete($path);
            throw $error;
        }

        return $path;
    }

    public function delete(string $path): void
    {
        try {
            if (!Storage::disk('private')->delete($path)) {
                Log::warning('Could not remove a gallery image.', ['path' => $path]);
            }
        } catch (\Throwable $error) {
            report($error);
        }
    }
}
