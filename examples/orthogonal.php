<?php

declare(strict_types=1);

/**
 * Ортогональный рисунок графа: целая сетка, рёбра под прямыми углами.
 *
 *   php examples/orthogonal.php Big1 > big1-orthogonal.svg
 *   php examples/orthogonal.php Big1 7,13,14,8 > big1-orthogonal.svg   # внешнее поле
 */

use EugeneErg\Graphs\Aggregates\SliceAggregate;
use EugeneErg\Graphs\PlanarServiceFactory;
use EugeneErg\Graphs\ValueObjects\Constraint\OuterFace;
use EugeneErg\Graphs\ValueObjects\ZeroSlice;

require __DIR__.'/../vendor/autoload.php';

[, $name, $face] = $argv + [null, null, null];

if (! is_string($name)) {
    fwrite(STDERR, "Использование: php examples/orthogonal.php <граф> [поле через запятую]\n");
    exit(1);
}

$file = __DIR__.'/../tests/Cases/Graphs/'.basename($name).'.php';

if (! is_file($file)) {
    fwrite(STDERR, "Нет такого графа: {$name}\n");
    exit(1);
}

/** @var array<int, array<int, true>> $connections */
$connections = require $file;
$outerFace = is_string($face) ? new OuterFace(array_map(intval(...), explode(',', $face))) : null;

echo (new PlanarServiceFactory())->orthogonal()
    ->connectionsToSvg($connections, new SliceAggregate(new ZeroSlice()), $outerFace);
