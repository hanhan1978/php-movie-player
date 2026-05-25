#!/usr/bin/env php
<?php
declare(strict_types=1);

require __DIR__ . '/../autoload.php';

use Player\MediaPlayer;

$path = $argv[1] ?? null;
if (!is_string($path) || $path === '') {
    fwrite(STDERR, "Usage: php bin/play.php <media-file>\n");
    exit(1);
}

(new MediaPlayer())->run($path);
