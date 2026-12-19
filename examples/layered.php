<?php

declare(strict_types=1);

/**
 * Рисунок по слоям, как плата: для непланарных графов.
 *
 *   php examples/layered.php 8 > k8.svg          # полный граф K8, «точно»
 *   php examples/layered.php 8 short > k8.svg    # то же «коротко»
 */

use EugeneErg\Graphs\Aggregates\SliceAggregate;
use EugeneErg\Graphs\PlanarServiceFactory;
use EugeneErg\Graphs\ValueObjects\Orthogonal\LayerRouting;
use EugeneErg\Graphs\ValueObjects\ZeroSlice;

require __DIR__.'/../vendor/autoload.php';

[, $size, $mode] = $argv + [null, null, 'exact'];

if (! is_numeric($size) || (int) $size < 2) {
    fwrite(STDERR, "Использование: php examples/layered.php <число вершин полного графа> [exact|short]\n");
    exit(1);
}

$connections = [];

for ($a = 0; $a < (int) $size; $a++) {
    for ($b = 0; $b < (int) $size; $b++) {
        if ($a !== $b) {
            $connections[$a][$b] = true;
        }
    }
}

echo (new PlanarServiceFactory())->layered()->connectionsToSvg(
    $connections,
    new SliceAggregate(new ZeroSlice()),
    $mode === 'short' ? LayerRouting::Short : LayerRouting::Exact,
);
