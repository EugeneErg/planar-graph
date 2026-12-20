<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\Graphs\Aggregates\SliceAggregate;
use EugeneErg\Graphs\Exceptions\IncompatibleConstraintException;
use EugeneErg\Graphs\ValueObjects\Constraint\OuterFace;
use EugeneErg\Graphs\ValueObjects\Edge;
use EugeneErg\Graphs\ValueObjects\Point2D;
use EugeneErg\Graphs\ValueObjects\ZeroSlice;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Поле, которое пользователь назвал внешним.
 */
final class OuterFaceTest extends AbstractTestCase
{
    /**
     * Решётка 3×3: вершины 0…8 построчно, четыре квадрата внутри.
     */
    private const array GRID = [
        [0, 1], [1, 2], [3, 4], [4, 5], [6, 7], [7, 8],
        [0, 3], [3, 6], [1, 4], [4, 7], [2, 5], [5, 8],
    ];

    /**
     * @param int[] $walk
     */
    #[DataProvider('getSameWalks')]
    public function testFaceMatchesFromAnyStartAndInAnyDirection(array $walk): void
    {
        self::assertTrue((new OuterFace($walk))->matches(new Edge([4, 5, 8, 7])));
    }

    /**
     * @return array<string, array{int[]}>
     */
    public static function getSameWalks(): array
    {
        return [
            'как есть' => [[4, 5, 8, 7]],
            'с другой вершины' => [[8, 7, 4, 5]],
            'в другую сторону' => [[7, 8, 5, 4]],
        ];
    }

    public function testOtherWalkOverSameVertexesDoesNotMatch(): void
    {
        self::assertFalse((new OuterFace([4, 8, 5, 7]))->matches(new Edge([4, 5, 8, 7])));
    }

    public function testFaceNeedsThreeVertexes(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new OuterFace([1, 2]);
    }

    /**
     * Внешнее поле обходит весь рисунок: остальные вершины лежат строго
     * внутри его многоугольника.
     */
    public function testChosenFaceIsOutside(): void
    {
        $connections = self::connect(self::GRID);
        $face = [4, 5, 8, 7];
        $layout = $this->getPlanarService()
            ->connectionsToCoordinates($connections, new SliceAggregate(new ZeroSlice()), outerFace: new OuterFace($face));

        self::assertSame(0, self::countCrossings($connections, $layout));
        $polygon = array_map(static fn (int $vertex): Point2D => $layout[$vertex], $face);

        foreach (array_diff(array_keys($layout), $face) as $vertex) {
            self::assertTrue(self::isInside($layout[$vertex], $polygon), sprintf('Вершина %d снаружи поля.', $vertex));
        }
    }

    /**
     * У Nested на точках сочленения висят K4 и хвост с треугольником. Пока
     * Татт считался без звёзд в гранях, он сплющивал такие куски, а догадка,
     * которую брали вместо него, бывала с пересечениями: с этими внешними
     * полями укладка выходила с 4 и 2 пересечениями, а часть вершин лежала
     * в одной точке.
     *
     * @param int[] $face
     */
    #[DataProvider('getNestedFaces')]
    public function testHangingPiecesStayApartWithAnyOuterFace(array $face): void
    {
        $connections = self::loadGraph('Nested');
        $layout = $this->getPlanarService()
            ->connectionsToCoordinates($connections, new SliceAggregate(new ZeroSlice()), outerFace: new OuterFace($face));

        self::assertSame(0, self::countCrossings($connections, $layout));

        foreach ($layout as $vertex => $point) {
            foreach ($layout as $other => $otherPoint) {
                if ($vertex < $other) {
                    self::assertGreaterThan(1.0, hypot($point->x - $otherPoint->x, $point->y - $otherPoint->y), sprintf('Вершины %d и %d слиплись.', $vertex, $other));
                }
            }
        }
    }

    /**
     * @return iterable<string, array{int[]}>
     */
    public static function getNestedFaces(): iterable
    {
        yield '1-2-6-5' => [[1, 2, 6, 5]];
        yield '3-16-15-12' => [[3, 16, 15, 12]];
    }

    /**
     * Поле в одном несвязном куске не трогает соседний кусок.
     */
    /**
     * С внешним полем, которое огибает висящее кольцо, весь остальной граф
     * держится за три соседние вершины окружности. Пока они стояли поровну
     * с остальными, ему доставался угол круга: просвет — 0,014 поперечника.
     * Подбор весов Татта раздвигает окружность под нагрузку.
     */
    public function testRestOfGraphIsNotCrammedIntoACorner(): void
    {
        $connections = self::loadGraph('Nested');
        $layout = $this->getPlanarService()
            ->connectionsToCoordinates($connections, new SliceAggregate(new ZeroSlice()), outerFace: new OuterFace([3, 12, 13, 14, 2, 7]));
        [$minX, $minY, $maxX, $maxY] = [INF, INF, -INF, -INF];

        foreach ($layout as $point) {
            [$minX, $minY, $maxX, $maxY] = [min($minX, $point->x), min($minY, $point->y), max($maxX, $point->x), max($maxY, $point->y)];
        }

        $edges = [];

        foreach ($connections as $vertex => $around) {
            foreach (array_keys($around) as $other) {
                if ($vertex < $other) {
                    $edges[] = [$vertex, $other];
                }
            }
        }

        $clearance = INF;

        foreach (self::factory()->clearance()->getScore($layout, $edges) as $value) {
            $clearance = min($clearance, $value);
        }

        self::assertGreaterThan(0.04, $clearance / max($maxX - $minX, $maxY - $minY));
    }

    public function testFaceInOneComponentLeavesOtherAlone(): void
    {
        $connections = self::connect([[0, 1], [1, 2], [0, 2], ...self::shift(self::GRID, 3)]);
        $layout = $this->getPlanarService()
            ->connectionsToCoordinates($connections, new SliceAggregate(new ZeroSlice()), outerFace: new OuterFace([7, 8, 11, 10]));

        self::assertCount(12, $layout);
        self::assertSame(0, self::countCrossings($connections, $layout));
    }

    /**
     * @param list<array{int, int}> $edges
     * @param int[] $face
     */
    #[DataProvider('getImpossibleFaces')]
    public function testImpossibleFaceIsExplained(array $edges, array $face, string $reason): void
    {
        $this->expectException(IncompatibleConstraintException::class);
        $this->expectExceptionMessageMatches($reason);

        $this->getPlanarService()->connectionsToCoordinates(
            self::connect($edges),
            new SliceAggregate(new ZeroSlice()),
            outerFace: new OuterFace($face),
        );
    }

    /**
     * @return array<string, array{list<array{int, int}>, int[], string}>
     */
    public static function getImpossibleFaces(): array
    {
        return [
            'нет таких вершин' => [self::GRID, [20, 21, 22], '/вершин в графе нет/'],
            'не все вершины есть' => [self::GRID, [0, 1, 20], '/не все его вершины/'],
            'разные куски' => [[[0, 1], [1, 2], [0, 2], [3, 4], [4, 5], [3, 5]], [0, 1, 3], '/разных несвязных кусках/'],
            // Обход по диагонали квадратов: вершины есть, а такой грани нет.
            'не грань' => [self::GRID, [0, 1, 4, 3, 6, 7], '/не грань укладки\. Грани: .*0-3-4-1/'],
        ];
    }

    /**
     * @param list<array{int, int}> $edges
     *
     * @return array<int, array<int, true>>
     */
    private static function connect(array $edges): array
    {
        $connections = [];

        foreach ($edges as [$a, $b]) {
            $connections[$a][$b] = true;
            $connections[$b][$a] = true;
        }

        ksort($connections);

        return $connections;
    }

    /**
     * @param list<array{int, int}> $edges
     *
     * @return list<array{int, int}>
     */
    private static function shift(array $edges, int $by): array
    {
        return array_map(static fn (array $edge): array => [$edge[0] + $by, $edge[1] + $by], $edges);
    }

    /**
     * @param Point2D[] $polygon
     */
    private static function isInside(Point2D $point, array $polygon): bool
    {
        $inside = false;
        $count = count($polygon);

        for ($i = 0, $j = $count - 1; $i < $count; $j = $i++) {
            $a = $polygon[$i];
            $b = $polygon[$j];

            if (($a->y > $point->y) !== ($b->y > $point->y)
                && $point->x < ($b->x - $a->x) * ($point->y - $a->y) / ($b->y - $a->y) + $a->x
            ) {
                $inside = ! $inside;
            }
        }

        return $inside;
    }
}
