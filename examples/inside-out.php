<?php

declare(strict_types=1);

/**
 * Выворачивание графа через выбранное поле.
 *
 *   php examples/inside-out.php Big1 12,13,19,18 > big1-inside-out.svg
 */

use EugeneErg\Graphs\PlanarServiceFactory;
use EugeneErg\Graphs\ValueObjects\Constraint\OuterFace;
use EugeneErg\Graphs\ValueObjects\ZeroSlice;

require __DIR__.'/../vendor/autoload.php';

[, $name, $face] = $argv + [null, null, null];

if (! is_string($name) || ! is_string($face)) {
    fwrite(STDERR, "Использование: php examples/inside-out.php <граф> <поле через запятую>\n");
    exit(1);
}

$file = __DIR__.'/../tests/Cases/Graphs/'.basename($name).'.php';

if (! is_file($file)) {
    fwrite(STDERR, "Нет такого графа: {$name}\n");
    exit(1);
}

/** @var array<int, array<int, true>> $connections */
$connections = require $file;

echo (new PlanarServiceFactory())->insideOut()
    ->connectionsToSvg($connections, new ZeroSlice(), new OuterFace(array_map(intval(...), explode(',', $face))));
