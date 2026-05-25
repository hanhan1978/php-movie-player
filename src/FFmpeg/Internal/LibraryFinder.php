<?php
declare(strict_types=1);

namespace FFmpeg\Internal;

use FFmpeg\Exception\FFmpegException;

final class LibraryFinder
{
    public static function ffmpeg(string $name): string
    {
        $env = getenv('FFMPEG_' . strtoupper($name) . '_LIBRARY_PATH');
        if (is_string($env) && $env !== '' && is_file($env)) {
            return $env;
        }

        $pkgConfig = self::pkgConfigLibDir(self::pkgConfigPackage($name));
        if (is_string($pkgConfig) && $pkgConfig !== '') {
            $candidate = rtrim($pkgConfig, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'lib' . $name . '.dylib';
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        throw new FFmpegException(sprintf(
            '%s library was not found. Set FFMPEG_%s_LIBRARY_PATH in .env or install ffmpeg with pkg-config support.',
            $name,
            strtoupper($name),
        ));
    }

    private static function pkgConfigPackage(string $name): string
    {
        return match ($name) {
            'avutil' => 'libavutil',
            'avformat' => 'libavformat',
            'avcodec' => 'libavcodec',
            'swscale' => 'libswscale',
            'swresample' => 'libswresample',
            default => $name,
        };
    }

    private static function pkgConfigLibDir(string $package): ?string
    {
        $value = trim((string) shell_exec(sprintf(
            'pkg-config --variable=libdir %s 2>/dev/null',
            escapeshellarg($package),
        )));

        return $value === '' ? null : $value;
    }
}
