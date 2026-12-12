<?php

declare(strict_types=1);

/**
 * Рисует граф из tests/Cases/Graphs в анимированный SVG.
 *
 * Использование:
 *   php examples/render.php Big1 > big1.svg
 *   php examples/render.php TriangleInTriangle > nested.svg
 */

use EugeneErg\Graphs\Aggregates\SliceAggregate;
use EugeneErg\Graphs\PlanarServiceFactory;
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

$planarService = (new PlanarServiceFactory())->create();

echo $planarService->connectionsToSvg($connections, new SliceAggregate(new ZeroSlice()));
