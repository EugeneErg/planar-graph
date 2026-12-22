<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\Graphs\Aggregates\SliceAggregate;
use EugeneErg\Graphs\Aggregates\TutteSystem;
use EugeneErg\Graphs\Services\ShiftService;
use EugeneErg\Graphs\ValueObjects\Constraint\OuterFace;
use EugeneErg\Graphs\ValueObjects\Edge;
use EugeneErg\Graphs\ValueObjects\Point2D;
use EugeneErg\Graphs\ValueObjects\SeededSlice;
use EugeneErg\Graphs\ValueObjects\ZeroSlice;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Глубокие вложения: начальный рисунок не сжимается, каким бы глубоким
 * вложение ни было. С равными весами Татт на каждом уровне становился
 * в несколько раз мельче, и рисунок ломался на точности чисел.
 */
final class NestedGraphTest extends AbstractTestCase
{
    /**
     * Треугольник в треугольнике, и так много раз.
     */
    #[DataProvider('getDepths')]
    public function testDeepNestingDoesNotCollapse(int $depth): void
    {
        $graph = self::getTriangles($depth);
        $model = self::factory()->create()->connectionsToModel($graph, new SliceAggregate(new ZeroSlice()), outerFace: new OuterFace([0, 1, 2]));

        self::assertNotNull($model);
        self::assertSame(0, self::countCrossings($graph, $model['start']));
        // Просвет убывает вместе с числом уровней, а не в разы на каждом.
        self::assertGreaterThan(5.0 / $depth, self::getClearance($graph, $model['start']));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function getDepths(): iterable
    {
        foreach ([5, 20, 40] as $depth) {
            yield $depth.' уровней' => [$depth];
        }
    }

    #[DataProvider('getSeeds')]
    public function testHangingPiecesStartPlanar(int $seed): void
    {
        $graph = (new RandomGraphs($seed))->nested(4 + $seed % 22);
        $model = self::factory()->create()->connectionsToModel($graph, new SliceAggregate(new SeededSlice($seed)));

        self::assertNotNull($model);
        self::assertGreaterThan(1e-3, self::getClearance($graph, $model['start']));
        self::assertSame(0, self::countCrossings($graph, $model['start']));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function getSeeds(): iterable
    {
        for ($seed = 1; $seed <= 200; $seed++) {
            yield 'seed '.$seed => [$seed];
        }
    }

    public function testFinishedDrawingIsPlanarAndReadable(): void
    {
        $graph = self::getTriangles(12);
        $places = self::factory()->create()->connectionsToCoordinates($graph, new SliceAggregate(new ZeroSlice()), outerFace: new OuterFace([0, 1, 2]));

        self::assertSame(0, self::countCrossings($graph, $places));
        self::assertGreaterThan(2.0, self::getClearance($graph, $places));
    }

    /**
     * Вершины стоят на целой сетке, и она не шире удвоенного их числа.
     */
    public function testShiftedDrawingFitsTheGrid(): void
    {
        $places = (new ShiftService())->draw(new Edge([0, 1, 2]), [-1 => [0, 1, 3], -2 => [1, 2, 3], -3 => [2, 0, 3]]);

        self::assertCount(8, $places);
        self::assertCount(8, array_unique(array_map(static fn (Point2D $point): string => $point->x.':'.$point->y, $places)));

        foreach ($places as $point) {
            self::assertSame(floor($point->x), $point->x);
            self::assertGreaterThanOrEqual(0.0, $point->x);
            self::assertLessThanOrEqual(2 * 8 - 4, $point->x);
            self::assertLessThanOrEqual(8 - 2, $point->y);
        }
    }

    /**
     * 4x − y = 7, −2x + 5y = 1 и та же система, где строки стали столбцами.
     */
    public function testSystemIsSolvedBothWays(): void
    {
        $system = new TutteSystem([[1], [0]]);
        $system->factor([4.0, 5.0], [[1 => 1.0], [0 => 2.0]]);

        self::assertEqualsWithDelta([2.0, 1.0], $system->solve([7.0, 1.0]), 1e-12);
        self::assertEqualsWithDelta([2.0, 1.0], $system->solveTransposed([6.0, 3.0]), 1e-12);
    }

    /**
     * @return array<int, array<int, true>>
     */
    private static function getTriangles(int $depth): array
    {
        $result = [];

        for ($level = 0; $level < $depth; $level++) {
            for ($corner = 0; $corner < 3; $corner++) {
                $vertex = 3 * $level + $corner;
                $others = [3 * $level + ($corner + 1) % 3];

                if ($level > 0) {
                    $others[] = $vertex - 3;
                }

                foreach ($others as $other) {
                    $result[$vertex][$other] = true;
                    $result[$other][$vertex] = true;
                }
            }
        }

        return $result;
    }

    /**
     * Самое узкое место: от вершины до чужого ребра.
     *
     * @param array<int, array<int, true>> $graph
     * @param array<int, Point2D> $places
     */
    private static function getClearance(array $graph, array $places): float
    {
        $result = INF;

        foreach ($graph as $a => $others) {
            foreach (array_keys($others) as $b) {
                foreach ($places as $vertex => $place) {
                    if ($a < $b && $vertex !== $a && $vertex !== $b) {
                        $result = min($result, self::factory()->geometry()->distanceToSegment($place, $places[$a], $places[$b]));
                    }
                }
            }
        }

        return $result;
    }
}
