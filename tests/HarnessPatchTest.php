<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\Graphs\Aggregates\SliceAggregate;
use EugeneErg\Graphs\Services\TriangulationService;
use EugeneErg\Graphs\ValueObjects\Harness\HarnessDrawing;
use EugeneErg\Graphs\ValueObjects\Harness\WirePiece;
use EugeneErg\Graphs\ValueObjects\Orthogonal\PadSize;
use EugeneErg\Graphs\ValueObjects\Point2D;
use EugeneErg\Graphs\ValueObjects\ZeroSlice;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Жгут между вершинами с размерами и его правка: провода не заходят под
 * чужие вершины, а незадетое остаётся на месте.
 */
final class HarnessPatchTest extends AbstractTestCase
{
    /**
     * Правки подряд: сдвиги, новые и убранные связи, удаление вершин.
     */
    #[DataProvider('getSeeds')]
    public function testEditsStayClean(int $seed): void
    {
        $random = new Randomizer(new Mt19937($seed));
        [$connections, $places, $sizes] = self::getScheme($random, 14, 22);
        $harness = self::factory()->harness();
        $drawing = $harness->connectionsToDrawing($connections, new SliceAggregate(new ZeroSlice()), 1.0, insulated: true, places: $places, sizes: $sizes);
        $scale = self::assertClean($drawing, $connections, $places, $sizes);

        for ($step = 0; $step < 12; $step++) {
            $vertex = $random->shuffleArray(array_keys($places))[0];
            $other = $random->shuffleArray(array_keys($places))[0];
            $moved = [];

            if ($step % 4 === 3) {
                foreach (array_keys($connections[$vertex]) as $neighbour) {
                    unset($connections[$neighbour][$vertex]);
                }

                unset($connections[$vertex], $places[$vertex], $sizes[$vertex]);
            } elseif ($step % 4 === 2 && $vertex !== $other) {
                if (isset($connections[$vertex][$other])) {
                    unset($connections[$vertex][$other], $connections[$other][$vertex]);
                } else {
                    $connections[$vertex][$other] = $connections[$other][$vertex] = true;
                }
            } else {
                $moved[$vertex] = self::findPlace($random, $vertex, $places, $sizes);
            }

            // Рисунок правят в его же единицах.
            $still = array_key_first(array_diff_key($places, $moved));
            self::assertNotNull($still);
            [$from, $origin] = [$places[$still], $drawing->vertexes[$still]];
            $places = $moved + $places;
            $drawing = $harness->patch(
                new HarnessDrawing($drawing->vertexes, [], [], [], 0.0, 0.0, hubs: $drawing->hubs, routes: $drawing->routes),
                $connections,
                array_map(static fn (Point2D $place): Point2D => new Point2D(
                    $origin->x + ($place->x - $from->x) * $scale,
                    $origin->y + ($place->y - $from->y) * $scale,
                ), $moved),
                1.0,
                array_map(static fn (PadSize $size): PadSize => new PadSize($size->width * $scale, $size->height * $scale), $sizes),
            );
            $scale = self::assertClean($drawing, $connections, $places, $sizes);
        }
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function getSeeds(): iterable
    {
        for ($seed = 1; $seed <= 15; $seed++) {
            yield 'seed '.$seed => [$seed];
        }
    }

    public function testFarEditDoesNotMoveOtherHubs(): void
    {
        // Две звезды в разных углах, связаны одним проводом.
        $connections = array_fill(0, 12, []);
        $places = $sizes = [];

        foreach ([0, 6] as $first) {
            foreach ([[0, 0], [300, 0], [0, 100], [300, 100], [0, 200], [300, 200]] as $index => [$x, $y]) {
                $places[$first + $index] = new Point2D($x + 200 * $first, $y);
                $sizes[$first + $index] = new PadSize(80, 36);

                foreach (range(0, 5) as $other) {
                    if ($other !== $index) {
                        $connections[$first + $index][$first + $other] = true;
                    }
                }
            }
        }

        $harness = self::factory()->harness();
        $before = $harness->connectionsToDrawing($connections, new SliceAggregate(new ZeroSlice()), 1.0, insulated: true, places: $places, sizes: $sizes);
        $scale = self::getScale($before, $places);
        $after = $harness->patch(
            $before,
            $connections,
            [11 => new Point2D($before->vertexes[11]->x + 40 * $scale, $before->vertexes[11]->y + 60 * $scale)],
            1.0,
            array_map(static fn (PadSize $size): PadSize => new PadSize($size->width * $scale, $size->height * $scale), $sizes),
        );
        $routes = array_filter(array_keys($before->routes), static fn (string $wire): bool => (int) explode('-', $wire)[1] < 6);
        self::assertCount(15, $routes);

        foreach ($routes as $wire) {
            self::assertEqualsWithDelta(self::getHubPlaces($before, $wire), self::getHubPlaces($after, $wire), 1e-6);
        }
    }

    public function testUnchangedDrawingStaysTheSame(): void
    {
        [$connections, $places, $sizes] = self::getScheme(new Randomizer(new Mt19937(3)), 14, 22);
        $harness = self::factory()->harness();
        $before = $harness->connectionsToDrawing($connections, new SliceAggregate(new ZeroSlice()), 1.0, insulated: true, places: $places, sizes: $sizes);
        $scale = self::getScale($before, $places);
        $after = $harness->patch($before, $connections, [], 1.0, array_map(
            static fn (PadSize $size): PadSize => new PadSize($size->width * $scale, $size->height * $scale),
            $sizes,
        ));

        self::assertEqualsWithDelta($before->vertexes, $after->vertexes, 1e-6);
        self::assertEqualsWithDelta($before->trench, $after->trench, 1e-6);
        self::assertCount(count($before->hubs), $after->hubs);
    }

    /**
     * Сколько бы раз ни правили, рисунок не растёт и не сжимается: тесное
     * место сужает только свои трассы.
     */
    public function testEditsKeepTheScale(): void
    {
        $random = new Randomizer(new Mt19937(5));
        [$connections, $places, $sizes] = self::getScheme($random, 14, 26);
        $harness = self::factory()->harness();
        $drawing = $harness->connectionsToDrawing($connections, new SliceAggregate(new ZeroSlice()), 1.0, insulated: true, places: $places, sizes: $sizes, scale: 1.0);

        for ($step = 0; $step < 10; $step++) {
            self::assertEqualsWithDelta(1.0, self::assertClean($drawing, $connections, $places, $sizes), 1e-9);
            $vertex = $random->shuffleArray(array_keys($places))[0];
            $places[$vertex] = self::findPlace($random, $vertex, $places, $sizes);
            $still = array_key_first(array_diff_key($places, [$vertex => true]));
            self::assertNotNull($still);
            // Рисунок могли и подвинуть целиком.
            [$dx, $dy] = [$drawing->vertexes[$still]->x - $places[$still]->x, $drawing->vertexes[$still]->y - $places[$still]->y];
            $drawing = $harness->patch($drawing, $connections, [$vertex => new Point2D($places[$vertex]->x + $dx, $places[$vertex]->y + $dy)], 1.0, $sizes);
        }
    }

    public function testScaleIsPositive(): void
    {
        $this->expectException(InvalidArgumentException::class);
        self::factory()->harness()->connectionsToDrawing([[1 => true], [0 => true]], new SliceAggregate(new ZeroSlice()), insulated: true, places: [new Point2D(), new Point2D(5)], scale: 0.0);
    }

    /**
     * Прежний рисунок мог прийти откуда угодно: с чужими номерами, с трассами
     * поперёк вершин и друг друга.
     */
    public function testBrokenDrawingIsLaidAnew(): void
    {
        $connections = [[1 => true, 2 => true], [0 => true, 3 => true], [0 => true, 3 => true], [1 => true, 2 => true]];
        $places = [new Point2D(0, 0), new Point2D(400, 0), new Point2D(0, 200), new Point2D(400, 200)];
        $sizes = array_fill(0, 4, new PadSize(100, 36));
        $broken = new HarnessDrawing($places, [], [], [], 0.0, 0.0, hubs: [9 => new Point2D(400, 200), 10 => new Point2D(0, 0), 11 => new Point2D(200, 100)], routes: [
            '0-1' => [0, 9, 1],
            '0-2' => [0, 77, 2],
            '1-3' => [1, 10, 11, 10, 3],
            '2-3' => [3, 2],
        ]);
        $drawing = self::factory()->harness()->patch($broken, $connections, [], 1.0, $sizes);

        self::assertClean($drawing, $connections, $places, $sizes);
    }

    public function testOverlappingVertexesAreStillConnected(): void
    {
        $connections = [[1 => true, 2 => true], [0 => true, 2 => true], [0 => true, 1 => true]];
        $places = [new Point2D(0, 0), new Point2D(50, 10), new Point2D(20, 90)];
        $drawing = self::factory()->harness()->connectionsToDrawing(
            $connections,
            new SliceAggregate(new ZeroSlice()),
            1.0,
            insulated: true,
            places: $places,
            sizes: array_fill(0, 3, new PadSize(100, 36)),
        );

        self::assertCount(3, $drawing->wires);
        self::assertLessThan(20, self::getScale($drawing, $places));
    }

    public function testTriangulationKeepsGivenSides(): void
    {
        $points = [];

        for ($i = 0; $i < 60; $i++) {
            $points[$i] = new Point2D(fmod($i * 37.7, 100), fmod($i * 61.3, 100));
        }

        $points += [100 => new Point2D(-50, -50), 101 => new Point2D(150, -50), 102 => new Point2D(150, 150), 103 => new Point2D(-50, 150)];
        // Длинный отрезок поперёк всего: сам он стороной не станет.
        $points += [200 => new Point2D(-20, 41.37), 201 => new Point2D(120, 57.91)];
        $triangles = (new TriangulationService())->triangulate($points, [100, 101, 102, 103], [[200, 201]]);
        $area = 0.0;
        $isSide = false;

        foreach ($triangles as [$a, $b, $c]) {
            $double = ($points[$b]->x - $points[$a]->x) * ($points[$c]->y - $points[$a]->y) - ($points[$b]->y - $points[$a]->y) * ($points[$c]->x - $points[$a]->x);
            self::assertGreaterThan(0.0, $double);
            $area += $double / 2;
            $isSide = $isSide || count(array_intersect([200, 201], [$a, $b, $c])) === 2;
        }

        self::assertTrue($isSide);
        self::assertEqualsWithDelta(40000.0, $area, 1e-6);
    }

    /**
     * @return array{array<int, array<int, true>>, array<int, Point2D>, array<int, PadSize>}
     */
    private static function getScheme(Randomizer $random, int $vertexes, int $edges): array
    {
        $places = $sizes = [];

        for ($vertex = 0; $vertex < $vertexes; $vertex++) {
            $places[$vertex] = new Point2D($vertex % 4 * 230 + $random->getInt(-20, 20), intdiv($vertex, 4) * 90 + $random->getInt(-15, 15));
            $sizes[$vertex] = new PadSize($random->getInt(64, 170), 36);
        }

        $connections = array_fill(0, $vertexes, []);

        for ($left = $edges; $left > 0;) {
            [$a, $b] = [$random->getInt(0, $vertexes - 1), $random->getInt(0, $vertexes - 1)];

            if ($a !== $b && ! isset($connections[$a][$b])) {
                $connections[$a][$b] = $connections[$b][$a] = true;
                $left--;
            }
        }

        return [$connections, $places, $sizes];
    }

    /**
     * @param array<int, Point2D> $places
     * @param array<int, PadSize> $sizes
     */
    private static function findPlace(Randomizer $random, int $vertex, array $places, array $sizes): Point2D
    {
        for ($try = 0; $try < 200; $try++) {
            $place = new Point2D($places[$vertex]->x + $random->getInt(-250, 250), $places[$vertex]->y + $random->getInt(-150, 150));
            $isFree = true;

            foreach (array_diff_key($places, [$vertex => true]) as $other => $point) {
                $isFree = $isFree && (abs($place->x - $point->x) > ($sizes[$vertex]->width + $sizes[$other]->width) / 2 + 20
                    || abs($place->y - $point->y) > ($sizes[$vertex]->height + $sizes[$other]->height) / 2 + 20);
            }

            if ($isFree) {
                return $place;
            }
        }

        return $places[$vertex];
    }

    /**
     * Провода соединяют что нужно и не заходят под чужое, вершины стоят где
     * стояли, а рисунок не растянут без меры.
     *
     * @param array<int, array<int, true>> $connections
     * @param array<int, Point2D> $places
     * @param array<int, PadSize> $sizes
     */
    private static function assertClean(HarnessDrawing $drawing, array $connections, array $places, array $sizes): float
    {
        $scale = self::getScale($drawing, $places);
        [$first] = array_keys($places);
        self::assertLessThan(20, $scale);
        self::assertEqualsCanonicalizing(array_keys($places), array_keys($drawing->vertexes));
        self::assertCount(intdiv(array_sum(array_map(count(...), $connections)), 2), $drawing->wires);

        foreach ($places as $vertex => $place) {
            self::assertEqualsWithDelta(($place->x - $places[$first]->x) * $scale, $drawing->vertexes[$vertex]->x - $drawing->vertexes[$first]->x, 1e-3);
            self::assertEqualsWithDelta(($place->y - $places[$first]->y) * $scale, $drawing->vertexes[$vertex]->y - $drawing->vertexes[$first]->y, 1e-3);
        }

        foreach ($drawing->wires as $wire => $pieces) {
            [$a, $b] = array_map(intval(...), explode('-', $wire));
            self::assertTrue(isset($connections[$a][$b]));
            $from = $drawing->vertexes[$a];
            $under = [];

            foreach ($pieces as $piece) {
                foreach (self::getPoints($from, $piece) as $point) {
                    foreach (array_diff_key($drawing->vertexes, [$a => true, $b => true]) as $vertex => $middle) {
                        if (abs($point->x - $middle->x) < $sizes[$vertex]->width * $scale / 2 && abs($point->y - $middle->y) < $sizes[$vertex]->height * $scale / 2) {
                            $under[$vertex] = true;
                        }
                    }
                }

                $from = $piece->to;
            }

            self::assertSame([], $under, sprintf('Провод %s заходит под чужие вершины.', $wire));
            self::assertEqualsWithDelta($drawing->vertexes[$b], $from, 1e-6);
        }

        return $scale;
    }

    /**
     * @param array<int, Point2D> $places
     */
    private static function getScale(HarnessDrawing $drawing, array $places): float
    {
        [$a, $b] = array_keys($places);

        return hypot($drawing->vertexes[$a]->x - $drawing->vertexes[$b]->x, $drawing->vertexes[$a]->y - $drawing->vertexes[$b]->y)
            / hypot($places[$a]->x - $places[$b]->x, $places[$a]->y - $places[$b]->y);
    }

    /**
     * Точки куска провода; дуга — параболой с тем же прогибом.
     *
     * @return list<Point2D>
     */
    private static function getPoints(Point2D $from, WirePiece $piece): array
    {
        [$dx, $dy] = [$piece->to->x - $from->x, $piece->to->y - $from->y];
        $length = hypot($dx, $dy);
        $bow = $piece->radius === null || $length < 1e-9
            ? 0.0
            : ($piece->clockwise ? 1 : -1) * ($piece->radius - sqrt(max(0.0, $piece->radius ** 2 - $length ** 2 / 4))) / $length;
        $result = [];

        for ($i = 0; $i <= 20; $i++) {
            $part = $i / 20;
            $aside = 4 * $part * (1 - $part) * $bow;
            $result[] = new Point2D($from->x + $dx * $part + $dy * $aside, $from->y + $dy * $part - $dx * $aside);
        }

        return $result;
    }

    /**
     * Развилки провода относительно вершины 0 в долях расстояния до вершины 1:
     * масштаб и сдвиг рисунка могли смениться.
     *
     * @return list<array{float, float}>
     */
    private static function getHubPlaces(HarnessDrawing $drawing, string $wire): array
    {
        [$origin, $next] = [$drawing->vertexes[0], $drawing->vertexes[1]];
        $size = hypot($next->x - $origin->x, $next->y - $origin->y);

        return array_map(static fn (int $hub): array => [
            ($drawing->hubs[$hub]->x - $origin->x) / $size,
            ($drawing->hubs[$hub]->y - $origin->y) / $size,
        ], array_slice($drawing->routes[$wire], 1, -1));
    }
}
