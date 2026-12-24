<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\Graphs\Aggregates\SliceAggregate;
use EugeneErg\Graphs\ValueObjects\Constraint\OuterFace;
use EugeneErg\Graphs\ValueObjects\Harness\Crossed;
use EugeneErg\Graphs\ValueObjects\Point2D;
use EugeneErg\Graphs\ValueObjects\ZeroSlice;
use PHPUnit\Framework\Attributes\DataProvider;

final class CompactLayoutServiceTest extends AbstractTestCase
{
    #[DataProvider('getSeeds')]
    public function testLinesNeverCross(int $seed): void
    {
        [, $connections] = (new RandomGraphs($seed))->planar();
        // И вершина без рёбер никуда не девается.
        $connections[1000] = [];
        $places = $this->place($connections);
        $lines = $this->getLines($connections);

        self::assertEqualsCanonicalizing(array_keys($connections), array_keys($places));
        self::assertTrue(self::factory()->motion()->isTransitionPlanar($places, $places, $lines));
        // Обещано: ближе единицы никто ни к кому не подходит.
        self::assertGreaterThan(1 - 1e-6, self::factory()->clearance()->getScore($places, $lines)[0]);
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

    public function testTreeIsNotStretchedOverTheCircle(): void
    {
        $tree = $this->connect([[0, 1], [0, 2], [0, 3], [0, 4], [1, 5], [1, 6], [2, 7], [2, 8], [3, 9], [3, 10], [4, 11], [4, 12]]);
        $circle = self::factory()->create()->connectionsToCoordinates($tree, new SliceAggregate(new ZeroSlice()));
        self::assertLessThan($this->getLength($tree, $circle) / 2, $this->getLength($tree, $this->place($tree)));

        // Главная вершина — в середине, а не с краю: ветви расходятся во все стороны.
        $places = $this->place($tree);
        $angles = array_map(static fn (int $end): float => atan2($places[$end]->y - $places[0]->y, $places[$end]->x - $places[0]->x), [1, 2, 3, 4]);
        sort($angles);
        $gaps = [$angles[1] - $angles[0], $angles[2] - $angles[1], $angles[3] - $angles[2], $angles[0] + 2 * M_PI - $angles[3]];
        self::assertLessThan(M_PI, max($gaps));
    }

    public function testOuterFaceCanBeChosen(): void
    {
        // Квадрат с диагональю: снаружи просят треугольник, и четвёртая вершина обязана лечь внутрь.
        $places = self::factory()->compact()->connectionsToCoordinates(
            $this->connect([[0, 1], [1, 2], [2, 3], [3, 0], [0, 2]]),
            new SliceAggregate(new ZeroSlice()),
            new OuterFace([0, 1, 2]),
        );
        $side = static fn (Point2D $a, Point2D $b, Point2D $c): int => ($b->x - $a->x) * ($c->y - $a->y) <=> ($b->y - $a->y) * ($c->x - $a->x);
        $sides = [$side($places[0], $places[1], $places[3]), $side($places[1], $places[2], $places[3]), $side($places[2], $places[0], $places[3])];
        self::assertCount(1, array_unique($sides));
    }

    /**
     * Лишнее ребро не чертится через весь рисунок: место под него есть в укладке.
     */
    public function testExtraEdgesCrossRarely(): void
    {
        $total = 0;

        for ($seed = 1; $seed <= 12; $seed++) {
            [, $connections] = (new RandomGraphs($seed))->nonPlanar();
            $places = self::factory()->compact()->connectionsToCoordinates($connections, new SliceAggregate(new ZeroSlice()), isCrossed: true);
            self::assertEqualsCanonicalizing(array_keys($connections), array_keys($places));
            $total += self::countCrossings($connections, $places) - array_sum(array_map(
                static fn (Crossed $part): int => $part->crossings(),
                self::factory()->crossing()->cross($connections, new SliceAggregate(new ZeroSlice())),
            ));
        }

        // Ломаная выпрямилась не всегда ровно, но в среднем лишних меньше одного на граф.
        self::assertLessThan(12, $total);
    }

    public function testPlanarGraphIsTheSameWithCrossingsAllowed(): void
    {
        $graph = $this->connect([[0, 1], [1, 2], [2, 0], [2, 3], [3, 4], [5, 6]]);
        self::assertEquals($this->place($graph), self::factory()->compact()->connectionsToCoordinates($graph, new SliceAggregate(new ZeroSlice()), isCrossed: true));
    }

    public function testEmptyGraph(): void
    {
        self::assertSame([], $this->place([]));
    }

    /**
     * @param array<int, array<int, true>> $connections
     *
     * @return array<int, Point2D>
     */
    private function place(array $connections): array
    {
        return self::factory()->compact()->connectionsToCoordinates($connections, new SliceAggregate(new ZeroSlice()));
    }

    /**
     * @param list<array{int, int}> $lines
     *
     * @return array<int, array<int, true>>
     */
    private function connect(array $lines): array
    {
        $result = [];

        foreach ($lines as [$a, $b]) {
            $result[$a][$b] = $result[$b][$a] = true;
        }

        return $result;
    }

    /**
     * @param array<int, array<int, true>> $connections
     *
     * @return list<array{int, int}>
     */
    private function getLines(array $connections): array
    {
        $result = [];

        foreach ($connections as $a => $others) {
            foreach (array_keys($others) as $b) {
                if ($a < $b) {
                    $result[] = [$a, $b];
                }
            }
        }

        return $result;
    }

    /**
     * Длина рёбер в просветах.
     *
     * @param array<int, array<int, true>> $connections
     * @param array<int, Point2D> $places
     */
    private function getLength(array $connections, array $places): float
    {
        $lines = $this->getLines($connections);
        $length = array_sum(array_map(static fn (array $line): float => hypot($places[$line[0]]->x - $places[$line[1]]->x, $places[$line[0]]->y - $places[$line[1]]->y), $lines));

        return $length / self::factory()->clearance()->getScore($places, $lines)[0];
    }
}
