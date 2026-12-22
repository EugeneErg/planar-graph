<?php

declare(strict_types=1);

/**
 * Граф жгутом: рёбра собираются в общие трассы, как проводка.
 *
 *   php examples/harness.php Big1 > big1-harness.svg
 *   php examples/harness.php Big1 1 > big1-harness.svg   # сила стягивания от 0 до 1
 *   php examples/harness.php K8 1 > k8-harness.svg       # полный граф, провода в изоляции
 *
 * Граф из фикстур, который не рисуется без пересечений, или полный граф Kn
 * рисуется проводами в изоляции: они могут пересекаться.
 */

use EugeneErg\Graphs\Aggregates\SliceAggregate;
use EugeneErg\Graphs\PlanarServiceFactory;
use EugeneErg\Graphs\ValueObjects\ZeroSlice;

require __DIR__.'/../vendor/autoload.php';

[, $name, $force] = $argv + [null, null, '0.8'];

if (! is_string($name) || ! is_numeric($force) || $force < 0 || $force > 1) {
    fwrite(STDERR, "Использование: php examples/harness.php <граф> [сила от 0 до 1]\n");
    exit(1);
}

if (preg_match('/^K(\d+)$/', $name, $match) === 1) {
    $connections = [];

    for ($vertex = 0; $vertex < (int) $match[1]; $vertex++) {
        $connections[$vertex] = array_diff_key(array_fill(0, (int) $match[1], true), [$vertex => true]);
    }
} else {
    $file = __DIR__.'/../tests/Cases/Graphs/'.basename($name).'.php';

    if (! is_file($file)) {
        fwrite(STDERR, "Нет такого графа: {$name}\n");
        exit(1);
    }

    /** @var array<int, array<int, true>> $connections */
    $connections = require $file;
}

echo (new PlanarServiceFactory())->harness()
    ->connectionsToSvg($connections, new SliceAggregate(new ZeroSlice()), (float) $force, insulated: true);
