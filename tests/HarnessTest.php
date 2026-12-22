<?php

declare(strict_types=1);

namespace Tests;

use DOMDocument;
use EugeneErg\Graphs\Aggregates\SliceAggregate;
use EugeneErg\Graphs\Exceptions\NotPlanarGraphException;
use EugeneErg\Graphs\Services\EmbeddingService;
use EugeneErg\Graphs\Services\FrameService;
use EugeneErg\Graphs\Services\HarnessTopologyService;
use EugeneErg\Graphs\Services\TriangulationService;
use EugeneErg\Graphs\ValueObjects\Constraint\OuterFace;
use EugeneErg\Graphs\ValueObjects\Harness\Crossed;
use EugeneErg\Graphs\ValueObjects\Harness\Harness;
use EugeneErg\Graphs\ValueObjects\Harness\HarnessDrawing;
use EugeneErg\Graphs\ValueObjects\Harness\WirePiece;
use EugeneErg\Graphs\ValueObjects\Point2D;
use EugeneErg\Graphs\ValueObjects\SeededSlice;
use EugeneErg\Graphs\ValueObjects\ZeroSlice;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Рисунок жгутом: каждое ребро нарисовано своим проводом, провода не
 * пересекаются и не проходят через чужие вершины при любой силе стягивания.
 */
final class HarnessTest extends AbstractTestCase
{
    private const float VERTEX = 13.0;

    /**
     * @param array<int, array<int, true>> $connections
     */
    #[DataProvider('getGraphs')]
    public function testWiresDoNotCross(array $connections, float $force, int $seed): void
    {
        $slice = new SliceAggregate($seed === 0 ? new ZeroSlice() : new SeededSlice($seed));
        $drawing = self::factory()->harness()->connectionsToDrawing($connections, $slice, $force);
        $edges = [];

        foreach ($connections as $a => $neighbours) {
            foreach (array_keys($neighbours) as $b) {
                if ($a < $b) {
                    $edges[] = $a.'-'.$b;
                }
            }
        }

        self::assertEqualsCanonicalizing($edges, array_keys($drawing->wires));
        self::assertEqualsCanonicalizing(array_keys($connections), array_keys($drawing->vertexes));
        self::assertClean($drawing);
    }

    /**
     * @return iterable<string, array{array<int, array<int, true>>, float, int}>
     */
    public static function getGraphs(): iterable
    {
        foreach ([0.0, 0.8, 1.0] as $force) {
            yield 'Big1, сила '.$force => [self::getBig1(), $force, 0];
            yield 'отрезок, сила '.$force => [self::getLine(), $force, 0];
            yield 'точка, сила '.$force => [self::getDot(), $force, 0];
            yield 'треугольник, сила '.$force => [self::getSimpleTriangle(), $force, 0];
            yield 'развилка, сила '.$force => [self::getForkedTree(), $force, 0];
            yield 'три вложенных треугольника, сила '.$force => [self::getTriangleInTriangleInTriangle(), $force, 0];
            yield 'несвязный, сила '.$force => [self::getSimpleTriangle() + self::getRectangle(3), $force, 0];

            for ($seed = 1; $seed <= 25; $seed++) {
                yield sprintf('seed %d, сила %s', $seed, $force) => [(new RandomGraphs($seed))->planar()[1], $force, $seed];
            }
        }
    }

    public function testWithoutForceWiresAreStraight(): void
    {
        $harness = self::getHarness(0.0);

        self::assertSame([], $harness->hubs);

        foreach ($harness->routes as $edge => $route) {
            self::assertSame($edge, implode('-', $route));
        }
    }

    /**
     * На Big1 каждая вершина стоит у открытого поля самое меньшее при
     * четырёх открытых из четырнадцати, и такой набор один.
     */
    public function testFullForceClosesAllFieldsItCan(): void
    {
        $harness = self::getHarness(1.0);
        $embedding = (new EmbeddingService())->fromRotation($harness->rotation, ...$harness->outer);

        self::assertCount(4, $embedding->faces);
    }

    /**
     * Чем сильнее стянуто, тем толще общие трассы.
     */
    public function testForceMakesTrunksThicker(): void
    {
        $widest = array_map(
            static fn (float $force): int => max([0, ...array_values(self::getHarness($force)->widths())]),
            [0.0, 0.8, 1.0],
        );

        self::assertSame([1, 2, 4], $widest);
    }

    /**
     * Рама держит окружность, внутренние грани — простые циклы, каждое
     * ребро ровно в двух гранях: то, что нужно Татту.
     */
    public function testFrameMakesTheHarnessBiconnected(): void
    {
        $harness = self::getHarness(1.0);
        [$outer, $faces] = (new FrameService())->wrap((new EmbeddingService())->fromRotation($harness->rotation, ...$harness->outer));
        $count = [];

        foreach ([$outer, ...$faces] as $face) {
            self::assertCount(count($face->vertexes), array_unique($face->vertexes));

            foreach ($face->vertexes as $index => $vertex) {
                $next = $face->getVertex($index + 1);
                $key = min($vertex, $next).'-'.max($vertex, $next);
                $count[$key] = ($count[$key] ?? 0) + 1;
            }
        }

        self::assertSame([2], array_values(array_unique($count)));
        self::assertSame([], array_intersect($outer->vertexes, array_keys($harness->rotation)));
    }

    /**
     * Ранняя остановка подбора почти не удлиняет трассы.
     */
    public function testEarlyStopKeepsTheDrawingShort(): void
    {
        $lengths = array_map(function (float $tolerance): float {
            $service = self::factory()->harness($tolerance);
            $drawing = $service->connectionsToDrawing(self::getBig1(), new SliceAggregate(new ZeroSlice()), 1.0);

            return $drawing->trench;
        }, [0.0, 0.001]);

        self::assertEqualsWithDelta(1.0, $lengths[1] / $lengths[0], 0.05);
    }

    public function testSvgDrawsEveryWireAndVertex(): void
    {
        $svg = self::factory()->harness()->connectionsToSvg(self::getBig1(), new SliceAggregate(new ZeroSlice()));
        $document = new DOMDocument();

        self::assertTrue($document->loadXML($svg));
        self::assertSame(32, substr_count($svg, '<path class="wire'));
        self::assertSame(20, substr_count($svg, '<g class="vertex"'));
    }

    public function testChosenOuterFaceStaysOpen(): void
    {
        $drawing = self::factory()->harness()->connectionsToDrawing(
            self::getTriangleInTriangle(),
            new SliceAggregate(new ZeroSlice()),
            1.0,
            new OuterFace([2, 0, 3, 5]),
        );

        self::assertClean($drawing);
    }

    public function testForceIsFromZeroToOne(): void
    {
        $this->expectException(InvalidArgumentException::class);
        self::factory()->harness()->connectionsToDrawing(self::getLine(), new SliceAggregate(new ZeroSlice()), 1.5);
    }

    public function testNonPlanarGraphIsRejected(): void
    {
        $this->expectException(NotPlanarGraphException::class);
        self::factory()->harness()->connectionsToDrawing(self::getComplete(5), new SliceAggregate(new ZeroSlice()));
    }

    /**
     * В изоляции рисуется и непланарный граф: все провода на месте, через
     * чужие вершины не идёт ни один, провода с общим концом не пересекаются,
     * остальные — не больше раза, и на каждом пересечении верхний один.
     *
     * @param array<int, array<int, true>> $connections
     */
    #[DataProvider('getInsulated')]
    public function testInsulatedWiresCrossOnce(array $connections, float $force): void
    {
        $drawing = self::factory()->harness()->connectionsToDrawing(
            $connections,
            new SliceAggregate(new ZeroSlice()),
            $force,
            insulated: true,
        );
        $count = 0;

        self::assertCount(intdiv(array_sum(array_map(count(...), $connections)), 2), $drawing->wires);
        self::assertEqualsCanonicalizing(array_keys($connections), array_keys($drawing->vertexes));

        foreach (self::getCrossings($drawing) as $pair => $crossings) {
            $ends = array_merge(...array_map(static fn (string $edge): array => explode('-', $edge), explode(' ', $pair)));

            self::assertSame(1, $crossings, sprintf('Провода %s пересекаются %d раза.', $pair, $crossings));
            self::assertCount(4, array_unique($ends), sprintf('Провода %s с общим концом пересекаются.', $pair));
            $count++;
        }

        self::assertGreaterThan(0, $count);
        self::assertSame($count, array_sum(array_map(count(...), $drawing->bridges)));
    }

    /**
     * @return iterable<string, array{array<int, array<int, true>>, float}>
     */
    public static function getInsulated(): iterable
    {
        foreach ([0.0, 0.6, 1.0] as $force) {
            foreach ([5, 6, 7, 8] as $size) {
                yield sprintf('K%d, сила %s', $size, $force) => [self::getComplete($size), $force];
            }

            for ($seed = 1; $seed <= 15; $seed++) {
                yield sprintf('seed %d, сила %s', $seed, $force) => [(new RandomGraphs($seed))->nonPlanar()[1], $force];
            }
        }
    }

    /**
     * Плоскому графу изоляция ничего не меняет.
     */
    public function testInsulationDoesNotChangeAPlanarGraph(): void
    {
        $svg = array_map(static fn (bool $insulated): string => self::factory()->harness()->connectionsToSvg(
            self::getBig1(),
            new SliceAggregate(new ZeroSlice()),
            1.0,
            insulated: $insulated,
        ), [false, true]);

        self::assertSame($svg[0], $svg[1]);
        self::assertStringNotContainsString('class="gap"', $svg[0]);
    }

    /**
     * Места заданы: вершины стоят так же, с точностью до масштаба, провода
     * обходят чужие вершины, а пары пересекаются не больше раза.
     *
     * @param array<int, array<int, true>> $connections
     * @param array<int, Point2D> $places
     */
    #[DataProvider('getPlaced')]
    public function testGivenPlacesAreKept(array $connections, array $places, float $force): void
    {
        $drawing = self::factory()->harness()->connectionsToDrawing(
            $connections,
            new SliceAggregate(new ZeroSlice()),
            $force,
            insulated: true,
            places: $places,
        );

        self::assertCount(intdiv(array_sum(array_map(count(...), $connections)), 2), $drawing->wires);
        self::assertEqualsCanonicalizing(array_keys($connections), array_keys($drawing->vertexes));

        foreach (self::getCrossings($drawing) as $pair => $crossings) {
            $ends = array_merge(...array_map(static fn (string $edge): array => explode('-', $edge), explode(' ', $pair)));

            self::assertSame(1, $crossings, sprintf('Провода %s пересекаются %d раза.', $pair, $crossings));
            self::assertCount(4, array_unique($ends), sprintf('Провода %s с общим концом пересекаются.', $pair));
        }

        [$first] = array_keys($places);
        $scale = null;

        foreach ($places as $vertex => $place) {
            $given = [$place->x - $places[$first]->x, $place->y - $places[$first]->y];
            $drawn = [
                $drawing->vertexes[$vertex]->x - $drawing->vertexes[$first]->x,
                $drawing->vertexes[$vertex]->y - $drawing->vertexes[$first]->y,
            ];

            if ($vertex !== $first) {
                $scale ??= hypot(...$drawn) / hypot(...$given);
                self::assertEqualsWithDelta([$given[0] * $scale, $given[1] * $scale], $drawn, 1e-6 * $scale * hypot(...$given));
            }
        }
    }

    /**
     * @return iterable<string, array{array<int, array<int, true>>, array<int, Point2D>, float}>
     */
    public static function getPlaced(): iterable
    {
        foreach ([0.0, 0.6, 1.0] as $force) {
            yield 'K6 сеткой, сила '.$force => [self::getComplete(6), self::getGrid(range(0, 5), 3), $force];
            // Провод 0-2 обязан обойти вершину 1.
            yield 'K5 на одной прямой, сила '.$force => [self::getComplete(5), self::getGrid(range(0, 4), 5), $force];
            yield 'несвязный, сила '.$force => [[[1 => true], [0 => true], [3 => true], [2 => true], []], self::getGrid(range(0, 4), 2), $force];

            for ($seed = 1; $seed <= 12; $seed++) {
                $graphs = new RandomGraphs($seed);
                $graph = ($seed % 2 === 0 ? $graphs->nonPlanar() : $graphs->planar())[1];
                $cells = (new Randomizer(new Mt19937($seed)))->shuffleArray(range(0, 48));
                $grid = self::getGrid($cells, 7);
                yield sprintf('seed %d, сила %s', $seed, $force) => [
                    $graph,
                    array_combine(array_keys($graph), array_map(static fn (int $number): Point2D => $grid[$number], range(0, count($graph) - 1))),
                    $force,
                ];
            }
        }
    }

    public function testPlacesNeedInsulation(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('insulated');
        self::factory()->harness()->connectionsToDrawing(self::getComplete(3), new SliceAggregate(new ZeroSlice()), places: self::getGrid([0, 1, 2], 3));
    }

    /**
     * Точки на одной прямой, на одном круге и просто сеткой: треугольники
     * покрывают весь прямоугольник, и у каждого есть площадь.
     */
    public function testTriangulationCoversTheFrame(): void
    {
        $points = self::getGrid(range(0, 24), 5);
        $corners = [100 => new Point2D(-5, -5), 101 => new Point2D(45, -5), 102 => new Point2D(45, 45), 103 => new Point2D(-5, 45)];
        $all = $points + $corners;
        $triangles = (new TriangulationService())->triangulate($all, [100, 101, 102, 103]);
        $area = 0.0;

        foreach ($triangles as [$a, $b, $c]) {
            $double = ($all[$b]->x - $all[$a]->x) * ($all[$c]->y - $all[$a]->y) - ($all[$b]->y - $all[$a]->y) * ($all[$c]->x - $all[$a]->x);
            self::assertGreaterThan(0.0, $double);
            $area += $double / 2;
        }

        // Треугольников 2n − 2 − (вершин на краю).
        self::assertCount(2 * 29 - 2 - 4, $triangles);
        self::assertEqualsWithDelta(2500.0, $area, 1e-6);
    }

    /**
     * @param int[] $cells номера клеток по вершинам
     *
     * @return array<int, Point2D>
     */
    private static function getGrid(array $cells, int $row): array
    {
        return array_map(static fn (int $cell): Point2D => new Point2D(10 * ($cell % $row), 10 * intdiv($cell, $row)), array_values($cells));
    }

    public function testLowerWireHasAGap(): void
    {
        $svg = self::factory()->harness()->connectionsToSvg(self::getComplete(5), new SliceAggregate(new ZeroSlice()), 0.0, insulated: true);

        self::assertSame(1, substr_count($svg, '<path class="gap"'));
    }

    private static function getHarness(float $force): Harness
    {
        [$embedding] = self::factory()->create()->connectionsToEmbeddings(self::getBig1(), new SliceAggregate(new ZeroSlice()));

        return (new HarnessTopologyService())->create(Crossed::planar($embedding), $force);
    }

    /**
     * @return array<int, array<int, true>>
     */
    private static function getComplete(int $size): array
    {
        $result = [];

        for ($vertex = 0; $vertex < $size; $vertex++) {
            $result[$vertex] = array_diff_key(array_fill(0, $size, true), [$vertex => true]);
        }

        return $result;
    }

    private static function assertClean(HarnessDrawing $drawing): void
    {
        self::assertSame([], self::getCrossings($drawing));
        self::assertSame([], $drawing->bridges);
    }

    /**
     * Сколько раз пересекается каждая пара проводов. Заодно проверяет, что
     * провода доходят до своих вершин и не идут через чужие.
     *
     * @return array<string, int>
     */
    private static function getCrossings(HarnessDrawing $drawing): array
    {
        $lines = [];
        $result = [];

        foreach ($drawing->wires as $edge => $pieces) {
            $ends = array_map(intval(...), explode('-', $edge));
            $points = [$drawing->vertexes[$ends[0]]];

            foreach ($pieces as $piece) {
                array_push($points, ...self::getPoints($points[count($points) - 1], $piece));
            }

            self::assertEqualsWithDelta($drawing->vertexes[$ends[1]], $points[count($points) - 1], 1e-6);

            foreach (array_diff_key($drawing->vertexes, array_flip($ends)) as $vertex => $place) {
                for ($i = 1; $i < count($points); $i++) {
                    self::assertGreaterThan(
                        self::VERTEX,
                        self::factory()->geometry()->distanceToSegment($place, $points[$i - 1], $points[$i]),
                        sprintf('Провод %s проходит через вершину %d.', $edge, $vertex),
                    );
                }
            }

            foreach ($lines as $other => $line) {
                for ($i = 1; $i < count($points); $i++) {
                    for ($j = 1; $j < count($line); $j++) {
                        if (self::cross($points[$i - 1], $points[$i], $line[$j - 1], $line[$j])) {
                            $result[$other.' '.$edge] = ($result[$other.' '.$edge] ?? 0) + 1;
                        }
                    }
                }
            }

            $lines[$edge] = $points;
        }

        return $result;
    }

    /**
     * Точки куска провода; дуга — ломаной.
     *
     * @return non-empty-list<Point2D>
     */
    private static function getPoints(Point2D $from, WirePiece $piece): array
    {
        $length = hypot($piece->to->x - $from->x, $piece->to->y - $from->y);

        if ($piece->radius === null || $length < 1e-9) {
            return [$piece->to];
        }

        $side = ($piece->clockwise ? 1 : -1) * sqrt(max(0, $piece->radius ** 2 - $length ** 2 / 4)) / $length;
        $x = ($from->x + $piece->to->x) / 2 - $side * ($piece->to->y - $from->y);
        $y = ($from->y + $piece->to->y) / 2 + $side * ($piece->to->x - $from->x);
        $start = atan2($from->y - $y, $from->x - $x);
        $sweep = fmod(atan2($piece->to->y - $y, $piece->to->x - $x) - $start + 3 * M_PI, 2 * M_PI) - M_PI;
        $result = [];

        for ($i = 1; $i < 12; $i++) {
            $angle = $start + $sweep * $i / 12;
            $result[] = new Point2D($x + $piece->radius * cos($angle), $y + $piece->radius * sin($angle));
        }

        return [...$result, $piece->to];
    }

    private static function cross(Point2D $a, Point2D $b, Point2D $c, Point2D $d): bool
    {
        $turn = static fn (Point2D $p, Point2D $q, Point2D $r): float => ($q->x - $p->x) * ($r->y - $p->y) - ($q->y - $p->y) * ($r->x - $p->x);

        return $turn($a, $b, $c) * $turn($a, $b, $d) < -1e-6 && $turn($c, $d, $a) * $turn($c, $d, $b) < -1e-6;
    }
}
