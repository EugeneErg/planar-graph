<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\Graphs\Aggregates\SliceAggregate;
use EugeneErg\Graphs\Exceptions\NotPlanarGraphException;
use EugeneErg\Graphs\ValueObjects\ZeroSlice;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Разбор по плоским слоям: каждый слой плоский, рёбра делятся между
 * слоями без остатка и без повторов, а в первый слой больше ни одно ребро
 * не добавить.
 */
final class LayerServiceTest extends AbstractTestCase
{
    public function testPlanarGraphIsOneLayer(): void
    {
        $graph = self::getBig1();

        self::assertSame([$graph], self::split($graph));
    }

    /**
     * Толщина полного графа известна: до K8 — два слоя, K9 и K10 — три.
     */
    #[DataProvider('getCompleteGraphs')]
    public function testCompleteGraphNeedsAsFewLayersAsPossible(int $size, int $layers): void
    {
        $graph = [];

        for ($a = 0; $a < $size; $a++) {
            for ($b = 0; $b < $size; $b++) {
                if ($a !== $b) {
                    $graph[$a][$b] = true;
                }
            }
        }

        $result = self::split($graph);

        self::assertCount($layers, $result);
        self::assertLayers($graph, $result);
    }

    /**
     * @return array<string, array{int, int}>
     */
    public static function getCompleteGraphs(): array
    {
        return ['K5' => [5, 2], 'K6' => [6, 2], 'K8' => [8, 2], 'K9' => [9, 3], 'K10' => [10, 3]];
    }

    /**
     * @param array<int, array<int, true>> $connections
     */
    #[DataProvider('getNonPlanarGraphs')]
    public function testNonPlanarGraphSplitsIntoPlanarLayers(array $connections): void
    {
        self::assertLayers($connections, self::split($connections));
    }

    /**
     * @return iterable<string, array{array<int, array<int, true>>}>
     */
    public static function getNonPlanarGraphs(): iterable
    {
        yield 'K3,3' => [self::getK33()];

        for ($seed = 0; $seed < 150; $seed++) {
            [$kind, $connections] = (new RandomGraphs($seed))->nonPlanar();

            yield sprintf('seed %d, %s', $seed, $kind) => [$connections];
        }
    }

    /**
     * Непланарный граф отвергается с ребром, которому не нашлось грани:
     * на этом и держится разбор.
     */
    public function testRejectionNamesTheEdge(): void
    {
        $connections = self::getK5();

        try {
            $this->getPlanarService()->assertPlanar($connections, new SliceAggregate(new ZeroSlice()));
            self::fail('K5 принят как плоский.');
        } catch (NotPlanarGraphException $exception) {
            self::assertNotNull($exception->edge);
            [$a, $b] = $exception->edge;
            self::assertArrayHasKey($b, $connections[$a]);
        }
    }

    /**
     * @param array<int, array<int, true>> $connections
     *
     * @return list<array<int, array<int, true>>>
     */
    private static function split(array $connections): array
    {
        return self::factory()->layers()->split($connections);
    }

    /**
     * @param array<int, array<int, true>> $graph
     * @param list<array<int, array<int, true>>> $layers
     */
    private static function assertLayers(array $graph, array $layers): void
    {
        $planar = self::factory()->create();
        $seen = [];

        foreach ($layers as $number => $layer) {
            self::assertSame(array_keys($graph), array_keys($layer), 'В слое не все вершины.');
            $planar->assertPlanar($layer, new SliceAggregate(new ZeroSlice()));

            foreach ($layer as $a => $neighbours) {
                foreach (array_keys($neighbours) as $b) {
                    self::assertArrayHasKey($b, $graph[$a], sprintf('В слое %d ребро, которого нет в графе.', $number));

                    if ($a < $b) {
                        self::assertArrayNotHasKey($a.'-'.$b, $seen, 'Ребро в двух слоях.');
                        $seen[$a.'-'.$b] = true;
                    }
                }
            }
        }

        self::assertCount(intdiv(array_sum(array_map('count', $graph)), 2), $seen, 'Не все рёбра легли в слои.');

        // Первый слой нельзя дополнить: любое ребро другого слоя делает его
        // непланарным.
        foreach (array_slice($layers, 1) as $layer) {
            foreach ($layer as $a => $neighbours) {
                foreach (array_keys($neighbours) as $b) {
                    if ($a > $b) {
                        continue;
                    }

                    $grown = $layers[0];
                    $grown[$a][$b] = true;
                    $grown[$b][$a] = true;

                    try {
                        $planar->assertPlanar($grown, new SliceAggregate(new ZeroSlice()));
                        self::fail(sprintf('Ребро %d-%d поместилось бы в первый слой.', $a, $b));
                    } catch (NotPlanarGraphException) {
                        // Так и должно быть.
                    }
                }
            }
        }
    }
}
