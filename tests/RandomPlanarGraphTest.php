<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\Graphs\Aggregates\SliceAggregate;
use EugeneErg\Graphs\ValueObjects\Edge;
use EugeneErg\Graphs\ValueObjects\ZeroSlice;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Укладка на случайных плоских графах (`RandomGraphs`).
 *
 * Seed зафиксированы, поэтому прогон воспроизводится: упавший случай
 * называется по seed, и `--filter` с ним повторяет ровно этот граф.
 */
final class RandomPlanarGraphTest extends AbstractTestCase
{
    /**
     * Поиск граней дешёвый, и на нём жили все три найденные ошибки, поэтому
     * графов много и любого размера.
     */
    private const int FACE_COUNT = 1000;

    /**
     * Полная укладка дорогая: расслабление на плотном графе из двадцати
     * вершин идёт секунды, а на отдельных — двадцать. Поэтому укладываются
     * только графы до `LAYOUT_MAX_VERTEXES` вершин из первых `LAYOUT_COUNT`
     * seed: около сотни графов за десяток секунд.
     */
    private const int LAYOUT_COUNT = 200;

    private const int LAYOUT_MAX_VERTEXES = 12;

    /**
     * @param array<int, array<int, true>> $connections
     */
    #[DataProvider('getSmallGraphs')]
    public function testGraphIsLaidOutWithoutCrossings(array $connections): void
    {
        $coordinates = $this->getPlanarService()
            ->connectionsToCoordinates($connections, new SliceAggregate(new ZeroSlice()));

        self::assertSame(array_keys($connections), array_keys($coordinates), 'Не все вершины получили место.');
        self::assertSame(0, self::countCrossings($connections, $coordinates));
    }

    /**
     * Граней `E − V + 2` на связный кусок, и каждое ребро ровно в двух.
     * Это проверяет шаги 1–4 отдельно от построения: укладка ещё может
     * вытянуть неверный набор граней, а инвариант — нет.
     *
     * @param array<int, array<int, true>> $connections
     */
    #[DataProvider('getGraphs')]
    public function testFacesCoverEveryEdgeTwice(array $connections): void
    {
        $graphService = $this->getGraphService();
        $planarService = $this->getPlanarService();
        $components = $graphService->splitGraphOnDisconnected($graphService->createFromConnections($connections));
        self::assertNotSame([], $components);

        foreach ($components as $component) {
            $vertexCount = count($component->vertexes);

            if ($vertexCount < 3 || $this->isTriangle($component->vertexes, $connections)) {
                // Точка и отрезок граней не образуют. Одиночный треугольник
                // оставлен одной гранью намеренно
                // (`VertexServiceTest::testMergeTreeKeepsSingleCycleAsOneFace`).
                continue;
            }

            $slice = new SliceAggregate(new ZeroSlice());
            $result = $this->runPrivateMethod([$planarService, 'getComponentFaces'], $component, $slice);
            self::assertIsArray($result);
            [$outer, $faces] = $result;
            self::assertIsArray($faces);
            $uses = [];

            foreach ([$outer, ...$faces] as $face) {
                self::assertInstanceOf(Edge::class, $face);
                $walk = $face->vertexes;
                $count = count($walk);

                for ($i = 0; $i < $count; $i++) {
                    $a = $walk[$i];
                    $b = $walk[($i + 1) % $count];
                    $key = min($a, $b).'-'.max($a, $b);
                    $uses[$key] = ($uses[$key] ?? 0) + 1;
                }
            }

            self::assertSame([], array_filter($uses, static fn (int $times): bool => $times !== 2), 'Рёбра не ровно в двух гранях.');
            self::assertCount(count($uses) - $vertexCount + 2, [$outer, ...$faces], 'Граней не E − V + 2.');
        }
    }

    /**
     * @param int[] $vertexes
     * @param array<int, array<int, true>> $connections
     */
    private function isTriangle(array $vertexes, array $connections): bool
    {
        if (count($vertexes) !== 3) {
            return false;
        }

        foreach ($vertexes as $vertex) {
            if (count($connections[$vertex] ?? []) !== 2) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return iterable<string, array{array<int, array<int, true>>}>
     */
    public static function getGraphs(): iterable
    {
        return self::generate(self::FACE_COUNT, PHP_INT_MAX);
    }

    /**
     * @return iterable<string, array{array<int, array<int, true>>}>
     */
    public static function getSmallGraphs(): iterable
    {
        return self::generate(self::LAYOUT_COUNT, self::LAYOUT_MAX_VERTEXES);
    }

    /**
     * @return iterable<string, array{array<int, array<int, true>>}>
     */
    private static function generate(int $count, int $maxVertexes): iterable
    {
        for ($seed = 0; $seed < $count; $seed++) {
            [$kind, $connections] = (new RandomGraphs($seed))->planar();

            if (count($connections) <= $maxVertexes) {
                yield sprintf('seed %d, %s, %d вершин', $seed, $kind, count($connections)) => [$connections];
            }
        }
    }
}
