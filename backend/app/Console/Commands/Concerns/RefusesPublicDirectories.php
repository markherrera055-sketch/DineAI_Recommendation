<?php

namespace App\Console\Commands\Concerns;

/**
 * For commands that write personal (even pseudonymised) data: refuse directories the web
 * server publishes (public/ and storage/app/public).
 */
trait RefusesPublicDirectories
{
    private function isPublic(string $dir): bool
    {
        $normalize = fn (string $path): string => rtrim(str_replace('\\', '/', PHP_OS_FAMILY === 'Windows' ? strtolower($path) : $path), '/').'/';
        $existing = $dir;
        while (! is_dir($existing) && dirname($existing) !== $existing) {
            $existing = dirname($existing);
        }
        $real = realpath($existing);
        if ($real === false) {
            return false;
        }
        foreach ([public_path(), storage_path('app/public')] as $public) {
            $publicReal = realpath($public);
            if ($publicReal !== false && str_starts_with($normalize($real), $normalize($publicReal))) {
                return true;
            }
        }

        return false;
    }
}
