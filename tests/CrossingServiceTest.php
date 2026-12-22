<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\Graphs\Aggregates\SliceAggregate;
use EugeneErg\Graphs\Services\CrossingService;
use EugeneErg\Graphs\Services\EmbeddingService;
use EugeneErg\Graphs\ValueObjects\Harness\Crossed;
use EugeneErg\Graphs\ValueObjects\ZeroSlice;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Непланарный граф с пересечениями-вершинами: снова плоский, все рёбра
 * на месте, лишних пересечений нет.
 */
final class CrossingServiceTest extends AbstractTestCase
{
    /**
     * У полных графов до K12 наименьшее число пересечений известно.
     */
    #[DataProvider('getComplete')]
    public function testCompleteGraphHasTheLeastCrossings(int $size, int $crossings): void
    {
        $connections = [];

        for ($vertex = 0; $vertex < $size; $vertex++) {
            $connections[$vertex] = array_diff_key(array_fill(0, $size, true), [$vertex => true]);
        }

        [$crossed] = self::cross($connections);

        self::assertSame($crossings, $crossed->crossings());
        self::assertCrossed($connections, [$crossed]);
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function getComplete(): iterable
    {
        foreach ([4 => 0, 5 => 1, 6 => 3, 7 => 9, 8 => 18, 9 => 36, 10 => 60] as $size => $crossings) {
            yield 'K'.$size => [$size, $crossings];
        }
    }

    #[DataProvider('getSeeds')]
    public function testRandomGraphKeepsItsEdges(int $seed): void
    {
        $connections = (new RandomGraphs($seed))->nonPlanar()[1];

        self::assertCrossed($connections, self::cross($connections));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function getSeeds(): iterable
    {
        for ($seed = 1; $seed <= 60; $seed++) {
            yield 'seed '.$seed => [$seed];
        }
    }

    public function testPlanarGraphHasNoCrossings(): void
    {
        [$crossed] = self::cross(self::getBig1());

        self::assertSame(0, $crossed->crossings());
    }

    /**
     * @param array<int, array<int, true>> $connections
     *
     * @return list<Crossed>
     */
    private static function cross(array $connections): array
    {
        $factory = self::factory();

        return (new CrossingService($factory->layers(), $factory->create(), new EmbeddingService()))
            ->cross($connections, new SliceAggregate(new ZeroSlice()));
    }

    /**
     * @param array<int, array<int, true>> $connections
     * @param list<Crossed> $parts
     */
    private static function assertCrossed(array $connections, array $parts): void
    {
        $edges = 0;

        foreach ($parts as $crossed) {
            $rotation = $crossed->embedding->rotation;
            $pairs = [];
            $through = [];

            foreach ($crossed->chains as $edge => $chain) {
                [$a, $b] = array_map(intval(...), explode('-', $edge));
                self::assertTrue(isset($connections[$a][$b]));
                self::assertSame([$a, $b], [$chain[0], $chain[count($chain) - 1]]);
                $edges++;

                for ($i = 1; $i < count($chain); $i++) {
                    self::assertContains($chain[$i], $rotation[$chain[$i - 1]]);
                }

                foreach (array_slice($chain, 1, -1) as $crossing) {
                    self::assertArrayNotHasKey($crossing, $crossed->vertexes());
                    $through[$crossing][] = $edge;
                }
            }

            foreach ($through as $wires) {
                self::assertCount(2, $wires);
                self::assertCount(4, array_unique(explode('-', implode('-', $wires))), 'Рёбра с общим концом пересекаются.');
                $pairs[] = implode(' ', $wires);
            }

            self::assertCount($crossed->crossings(), $through);
            self::assertCount(count($pairs), array_unique($pairs), 'Рёбра пересекаются дважды.');
            // Формула Эйлера: укладка плоская.
            $links = intdiv(array_sum(array_map(count(...), $rotation)), 2);
            self::assertSame(2, count($rotation) - $links + count($crossed->embedding->faces));
        }

        self::assertSame(intdiv(array_sum(array_map(count(...), $connections)), 2), $edges);
    }
}
