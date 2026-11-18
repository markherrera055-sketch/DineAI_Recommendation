<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Saves restaurant and dish photos on the public disk under a random file name, so the
 * original (possibly personal) file name is never kept. The file has already been
 * validated as a JPG, PNG or WebP image of at most 2 MB (RestaurantRules::image()).
 */
class ImageStore
{
    private const DISK = 'public';

    /**
     * Store the new image and remove the one it replaces.
     */
    public function replace(UploadedFile $file, string $folder, ?string $currentPath): string
    {
        $path = $file->store($folder, self::DISK);

        $this->delete($currentPath);

        return $path;
    }

    public function delete(?string $path): void
    {
        if ($path !== null && $path !== '') {
            Storage::disk(self::DISK)->delete($path);
        }
    }
}
