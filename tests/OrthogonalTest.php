<?php

declare(strict_types=1);

namespace Tests;

use DOMDocument;
use EugeneErg\Graphs\Aggregates\SliceAggregate;
use EugeneErg\Graphs\Services\EmbeddingService;
use EugeneErg\Graphs\Services\MinCostFlowService;
use EugeneErg\Graphs\ValueObjects\Constraint\OuterFace;
use EugeneErg\Graphs\ValueObjects\Orthogonal\OrthogonalDrawing;
use EugeneErg\Graphs\ValueObjects\Point2D;
use EugeneErg\Graphs\ValueObjects\ZeroSlice;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Ортогональный рисунок: целая сетка, отрезки по осям, без пересечений,
 * наименьшее число изломов при данной укладке.
 */
final class OrthogonalTest extends AbstractTestCase
{
    /**
     * @param array<int, array<int, true>> $connections
     */
    #[DataProvider('getGraphs')]
    public function testDrawingIsOnGridWithoutCrossings(array $connections): void
    {
        $drawing = self::factory()->orthogonal()->connectionsToDrawing($connections, new SliceAggregate(new ZeroSlice()));

        self::assertSame(array_keys($connections), array_keys($drawing->vertexes));
        self::assertValid($drawing);
    }

    /**
     * @return iterable<string, array{array<int, array<int, true>>}>
     */
    public static function getGraphs(): iterable
    {
        yield 'треугольник' => [self::getSimpleTriangle()];
        yield 'квадрат' => [self::getRectangle()];
        yield 'отрезок' => [self::getLine()];
        yield 'путь' => [self::getThreeLines()];
        yield 'точка' => [self::getDot()];
        yield 'треугольник в треугольнике' => [self::getTriangleInTriangle()];
        yield 'три вложенных треугольника' => [self::getTriangleInTriangleInTriangle()];
        yield 'дерево' => [self::getSmallTree()];
        yield 'развилка' => [self::getForkedTree()];
        yield 'несвязный' => [self::getSimpleTriangle() + self::getRectangle(3)];

        // Случайные плоские графы до десяти вершин; у кого рёбер больше
        // четырёх, тот прямоугольник.
        for ($seed = 0; $seed < 200; $seed++) {
            [$kind, $connections] = (new RandomGraphs($seed))->planar();

            if (count($connections) <= 10) {
                yield sprintf('seed %d, %s', $seed, $kind) => [$connections];
            }
        }
    }

    /**
     * @return array<string, array{array<int, array<int, true>>, int}>
     */
    public static function getMinimalBends(): array
    {
        return [
            // На сетке треугольник без излома не нарисовать: у него три угла.
            'треугольник' => [self::getSimpleTriangle(), 1],
            'квадрат' => [self::getRectangle(), 0],
            // Решётка 3×3 и есть ортогональный рисунок: изломов не нужно.
            'решётка' => [self::edgesToConnections([
                [0, 1], [1, 2], [3, 4], [4, 5], [6, 7], [7, 8],
                [0, 3], [3, 6], [1, 4], [4, 7], [2, 5], [5, 8],
            ]), 0],
            // Куб: у каждой вершины три ребра, поэтому снаружи угол у неё не
            // больше 180°, а внешняя грань должна обойти рисунок, повернув
            // на 360°, — четыре излома, по одному на сторону.
            'куб' => [self::edgesToConnections([
                [0, 1], [1, 2], [2, 3], [3, 0], [4, 5], [5, 6], [6, 7], [7, 4], [0, 4], [1, 5], [2, 6], [3, 7],
            ]), 4],
            'дерево' => [self::getSmallTree(), 0],
        ];
    }

    /**
     * @param array<int, array<int, true>> $connections
     */
    #[DataProvider('getMinimalBends')]
    public function testBendsAreMinimal(array $connections, int $bends): void
    {
        $drawing = self::factory()->orthogonal()->connectionsToDrawing($connections, new SliceAggregate(new ZeroSlice()));

        self::assertSame($bends, $drawing->bends);
        self::assertSame(
            $bends,
            array_sum(array_map(static fn (array $polyline): int => count($polyline) - 2, $drawing->edges)),
        );
    }

    /**
     * У вершины больше четырёх рёбер — она прямоугольник, рёбра подходят
     * к его краю, внутрь прямоугольника ничего не заходит.
     *
     * @param array<int, array<int, true>> $connections
     */
    #[DataProvider('getCrowdedGraphs')]
    public function testCrowdedVertexBecomesABox(array $connections): void
    {
        $drawing = self::factory()->orthogonal()->connectionsToDrawing($connections, new SliceAggregate(new ZeroSlice()));
        $crowded = array_keys(array_filter($connections, static fn (array $neighbours): bool => count($neighbours) > 4));

        self::assertNotSame([], $crowded);
        self::assertSame($crowded, array_keys($drawing->boxes));
        self::assertValid($drawing);
    }

    /**
     * @return array<string, array{array<int, array<int, true>>}>
     */
    public static function getCrowdedGraphs(): array
    {
        return [
            'звезда из пяти' => [self::edgesToConnections([[0, 1], [0, 2], [0, 3], [0, 4], [0, 5]])],
            'колесо из шести' => [self::edgesToConnections([
                [0, 1], [0, 2], [0, 3], [0, 4], [0, 5], [0, 6],
                [1, 2], [2, 3], [3, 4], [4, 5], [5, 6], [6, 1],
            ])],
            // Две большие вершины рядом: ребро между ними идёт от края до края.
            'две звезды' => [self::edgesToConnections([
                [0, 1], [0, 2], [0, 3], [0, 4], [0, 5],
                [5, 6], [5, 7], [5, 8], [5, 9],
            ])],
            'два колеса бок о бок' => [self::edgesToConnections([
                [0, 1], [0, 2], [0, 3], [0, 4], [0, 5], [1, 2], [2, 3], [3, 4], [4, 5], [5, 1],
                [6, 2], [6, 3], [6, 7], [6, 8], [6, 9], [2, 7], [7, 8], [8, 9], [9, 3],
            ])],
        ];
    }

    public function testChosenOuterFaceIsKept(): void
    {
        $drawing = self::factory()->orthogonal()->connectionsToDrawing(
            self::getTriangleInTriangle(),
            new SliceAggregate(new ZeroSlice()),
            new OuterFace([2, 0, 3, 5]),
        );

        self::assertValid($drawing);
    }

    /**
     * Грани укладки: по Эйлеру E − V + 2, каждое полуребро ровно в одной,
     * внешняя обходится по часовой стрелке, остальные — против.
     */
    public function testEmbeddingFacesCoverEveryHalfEdgeOnce(): void
    {
        $connections = self::getBig1();
        $layout = $this->getPlanarService()->connectionsToCoordinates($connections, new SliceAggregate(new ZeroSlice()));
        $embedding = (new EmbeddingService($this->getGeometryService()))->fromLayout($layout, $connections);
        $edges = array_sum(array_map(count(...), $connections)) / 2;
        $seen = [];

        self::assertCount((int) $edges - count($connections) + 2, $embedding->faces);

        foreach (array_keys($embedding->faces) as $face) {
            foreach ($embedding->halfEdges($face) as [$from, $to]) {
                self::assertArrayNotHasKey($from.'>'.$to, $seen);
                $seen[$from.'>'.$to] = true;
            }

            $area = $this->getGeometryService()->doubleArea(array_map(
                static fn (int $vertex): Point2D => $layout[$vertex],
                $embedding->faces[$face],
            ));
            self::assertSame($face === $embedding->outer, $area < 0);
        }

        self::assertCount((int) $edges * 2, $seen);
    }

    public function testMinCostFlowTakesTheCheapWay(): void
    {
        // Из 0 в 3 две дороги: через 1 по 1 + 1 и через 2 по 5 + 0.
        // Ёмкость дешёвой — 2, поэтому третья единица идёт дорогой.
        $flow = (new MinCostFlowService())->solve(4, [0 => 3, 3 => -3], [
            [0, 1, 0, 2, 1],
            [1, 3, 0, 9, 1],
            [0, 2, 0, 9, 5],
            [2, 3, 0, 9, 0],
        ]);

        self::assertSame([2, 2, 1, 1], $flow);
    }

    public function testSvgDrawsEveryVertexAndEdge(): void
    {
        $connections = self::getTriangleInTriangle();
        $svg = self::factory()->orthogonal()->connectionsToSvg($connections, new SliceAggregate(new ZeroSlice()));
        $document = new DOMDocument();

        self::assertTrue($document->loadXML($svg));
        self::assertSame(9, substr_count($svg, '<path class="edge"'));
        self::assertSame(6, substr_count($svg, '<g class="vertex"'));
    }

    /**
     * Целые координаты, отрезки по осям, вершины не совпадают, рёбра не
     * пересекаются и не касаются друг друга нигде, кроме общих вершин,
     * вершина не лежит на чужом ребре.
     */
    private static function assertValid(OrthogonalDrawing $drawing): void
    {
        $segments = [];

        foreach ($drawing->edges as $key => $polyline) {
            [$a, $b] = array_map(intval(...), explode('-', $key));
            self::assertEndsAt($drawing, $a, $polyline[0]);
            self::assertEndsAt($drawing, $b, $polyline[count($polyline) - 1]);

            for ($i = 0; $i + 1 < count($polyline); $i++) {
                [$from, $to] = [$polyline[$i], $polyline[$i + 1]];
                self::assertTrue($from->x === $to->x || $from->y === $to->y, sprintf('Ребро %s идёт не по оси.', $key));
                $segments[] = [$key, $from, $to];
            }
        }

        $places = [];

        foreach ($drawing->vertexes as $vertex => $point) {
            if (isset($drawing->boxes[$vertex])) {
                [$low, $high] = $drawing->boxes[$vertex];

                foreach ($segments as [$key, $from, $to]) {
                    $own = in_array($vertex, array_map(intval(...), explode('-', $key)), true);
                    // Своё ребро касается края, чужое — не касается вовсе.
                    self::assertFalse(
                        $own ? self::entersBox($from, $to, $low, $high) : self::touches($from, $to, $low, $high),
                        sprintf('Ребро %s заходит в прямоугольник %d.', $key, $vertex),
                    );
                }

                foreach ($drawing->vertexes as $other => $place) {
                    if ($other !== $vertex) {
                        self::assertFalse(self::touches($place, $place, $low, $high), sprintf('Вершина %d в прямоугольнике %d.', $other, $vertex));
                    }
                }

                continue;
            }

            self::assertSame(round($point->x), $point->x);
            self::assertSame(round($point->y), $point->y);
            $place = $point->x.','.$point->y;
            self::assertArrayNotHasKey($place, $places, sprintf('Вершины %d и %s в одной точке.', $vertex, $places[$place] ?? ''));
            $places[$place] = $vertex;

            foreach ($segments as [$key, $from, $to]) {
                if (! in_array($vertex, array_map(intval(...), explode('-', $key)), true)) {
                    self::assertFalse(self::touches($point, $point, $from, $to), sprintf('Вершина %d на ребре %s.', $vertex, $key));
                }
            }
        }

        $count = count($segments);

        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                [$first, $a, $b] = $segments[$i];
                [$second, $c, $d] = $segments[$j];

                if ($first === $second || ! self::touches($a, $b, $c, $d)) {
                    continue;
                }

                $shared = array_intersect(explode('-', $first), explode('-', $second));
                $allowed = false;

                foreach ($shared as $vertex) {
                    $point = $drawing->vertexes[(int) $vertex];
                    $allowed = $allowed || (! isset($drawing->boxes[(int) $vertex])
                        && ($a == $point || $b == $point) && ($c == $point || $d == $point));
                }

                self::assertTrue($allowed, sprintf('Рёбра %s и %s пересекаются.', $first, $second));
            }
        }
    }

    /**
     * Конец ребра — в самой вершине или, если она прямоугольник, на его краю.
     */
    private static function assertEndsAt(OrthogonalDrawing $drawing, int $vertex, Point2D $end): void
    {
        if (! isset($drawing->boxes[$vertex])) {
            self::assertEquals($drawing->vertexes[$vertex], $end);

            return;
        }

        [$low, $high] = $drawing->boxes[$vertex];
        $inside = $end->x >= $low->x && $end->x <= $high->x && $end->y >= $low->y && $end->y <= $high->y;
        $edge = in_array($end->x, [$low->x, $high->x], true) || in_array($end->y, [$low->y, $high->y], true);
        self::assertTrue($inside && $edge, sprintf('Ребро начинается не на краю прямоугольника %d.', $vertex));
    }

    /**
     * Заходит ли отрезок внутрь прямоугольника (край не в счёт).
     */
    private static function entersBox(Point2D $a, Point2D $b, Point2D $low, Point2D $high): bool
    {
        return max(min($a->x, $b->x), $low->x) < min(max($a->x, $b->x), $high->x)
            && max(min($a->y, $b->y), $low->y) < min(max($a->y, $b->y), $high->y)
            || ($a->x === $b->x && $a->x > $low->x && $a->x < $high->x
                && max(min($a->y, $b->y), $low->y) < min(max($a->y, $b->y), $high->y))
            || ($a->y === $b->y && $a->y > $low->y && $a->y < $high->y
                && max(min($a->x, $b->x), $low->x) < min(max($a->x, $b->x), $high->x));
    }

    /**
     * Пересекаются ли (или касаются) два отрезка, идущих по осям.
     */
    private static function touches(Point2D $a, Point2D $b, Point2D $c, Point2D $d): bool
    {
        return max(min($a->x, $b->x), min($c->x, $d->x)) <= min(max($a->x, $b->x), max($c->x, $d->x))
            && max(min($a->y, $b->y), min($c->y, $d->y)) <= min(max($a->y, $b->y), max($c->y, $d->y));
    }
}
