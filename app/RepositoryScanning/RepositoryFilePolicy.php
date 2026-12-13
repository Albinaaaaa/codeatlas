<?php

namespace App\RepositoryScanning;

final class RepositoryFilePolicy
{
    private const EXCLUDED_DIRECTORIES = [
        '.git',
        'vendor',
        'node_modules',
        'storage',
    ];

    private const ENV_FILE = '.env';

    private const EXTENSIONS = ['pem', 'key'];

    private const CACHE_DIRECTORY = 'bootstrap/cache';

    /** @return array{directories:list<string>,cache:string,env:string,extensions:list<string>} */
    public static function exclusions(): array
    {
        return ['directories' => self::EXCLUDED_DIRECTORIES, 'cache' => self::CACHE_DIRECTORY, 'env' => self::ENV_FILE, 'extensions' => self::EXTENSIONS];
    }

    public function excludesDirectory(string $relativePath): bool
    {
        $segments = array_map('strtolower', explode('/', $relativePath));

        foreach ($segments as $segment) {
            if (in_array($segment, self::EXCLUDED_DIRECTORIES, true)) {
                return true;
            }
        }

        $count = count($segments);

        for ($index = 0; $index < $count - 1; $index++) {
            if ($segments[$index].'/'.$segments[$index + 1] === self::CACHE_DIRECTORY) {
                return true;
            }
        }

        return false;
    }

    public function excludesFile(string $relativePath): bool
    {
        if ($this->excludesDirectory($relativePath)) {
            return true;
        }

        $basename = strtolower(basename($relativePath));

        if ($basename === self::ENV_FILE || str_starts_with($basename, self::ENV_FILE.'.')) {
            return true;
        }

        $extension = strtolower(pathinfo($basename, PATHINFO_EXTENSION));

        return in_array($extension, self::EXTENSIONS, true);
    }
}
