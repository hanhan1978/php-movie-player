<?php
declare(strict_types=1);

namespace Audio\Internal;

use RuntimeException;

final class LibraryFinder
{
    public static function sdl3Path(): string
    {
        $env = getenv('SDL3_LIBRARY_PATH');
        if (is_string($env) && $env !== '' && is_file($env)) {
            return $env;
        }

        throw new RuntimeException('SDL3 library was not found. Set SDL3_LIBRARY_PATH in .env.');
    }
}
