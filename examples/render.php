<?php

declare(strict_types=1);

/**
 * Рисует граф из tests/Cases/Graphs в анимированный SVG.
 *
 * Использование:
 *   php examples/render.php Big1 > big1.svg
 *   php examples/render.php TriangleInTriangle > nested.svg
 *   php examples/render.php Big1 7,13,14,8 > big1-inside-out.svg   # внешнее поле
 */

use EugeneErg\Graphs\Aggregates\SliceAggregate;
use EugeneErg\Graphs\PlanarServiceFactory;
use EugeneErg\Graphs\ValueObjects\Constraint\OuterFace;
use EugeneErg\Graphs\ValueObjects\ZeroSlice;

require __DIR__.'/../vendor/autoload.php';

$name = $argv[1] ?? 'Big1';
$file = __DIR__.'/../tests/Cases/Graphs/'.$name.'.php';

if (! is_file($file)) {
    fwrite(STDERR, sprintf("Нет такого графа: %s\n", $name));

    exit(1);
}

/** @var array<int, array<int, true>> $connections */
$connections = require $file;

$outerFace = isset($argv[2]) ? new OuterFace(array_map(intval(...), explode(',', $argv[2]))) : null;

echo (new PlanarServiceFactory())->animation()
    ->connectionsToSvg($connections, new SliceAggregate(new ZeroSlice()), outerFace: $outerFace);
