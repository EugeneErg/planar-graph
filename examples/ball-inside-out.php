<?php

declare(strict_types=1);

/**
 * Выворачивание графа через шар: выбранное поле становится внешним.
 *
 *   php examples/ball-inside-out.php Big1 7,13,14,8 > big1-ball.svg
 */

use EugeneErg\Graphs\PlanarServiceFactory;
use EugeneErg\Graphs\ValueObjects\Constraint\OuterFace;
use EugeneErg\Graphs\ValueObjects\ZeroSlice;

require __DIR__.'/../vendor/autoload.php';

[, $name, $face] = $argv + [null, null, null];

if (! is_string($name) || ! is_string($face)) {
    fwrite(STDERR, "Использование: php examples/ball-inside-out.php <граф> <поле через запятую>\n");
    exit(1);
}

$file = __DIR__.'/../tests/Cases/Graphs/'.basename($name).'.php';

if (! is_file($file)) {
    fwrite(STDERR, "Нет такого графа: {$name}\n");
    exit(1);
}

/** @var array<int, array<int, true>> $connections */
$connections = require $file;

echo (new PlanarServiceFactory())->ballInsideOut()
    ->connectionsToSvg($connections, new ZeroSlice(), new OuterFace(array_map(intval(...), explode(',', $face))));
