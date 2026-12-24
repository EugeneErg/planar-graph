<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\Graphs\Aggregates\SliceAggregate;
use EugeneErg\Graphs\Services\MinCostFlowService;
use EugeneErg\Graphs\Services\TightenService;
use EugeneErg\Graphs\ValueObjects\Harness\Crossed;
use EugeneErg\Graphs\ValueObjects\Orthogonal\OrthogonalDrawing;
use EugeneErg\Graphs\ValueObjects\Orthogonal\PadSize;
use EugeneErg\Graphs\ValueObjects\Point2D;
use EugeneErg\Graphs\ValueObjects\ZeroSlice;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Схема из блоков: блоки ровно там, где их поставили, линии под прямыми
 * углами не заходят под чужие блоки и не ложатся друг на друга.
 */
final class BlockDiagramServiceTest extends AbstractTestCase
{
    /**
     * Правки подряд: сдвиги, новые и убранные связи, удаление блоков.
     */
    #[DataProvider('getSeeds')]
    public function testEditsStayValid(int $seed): void
    {
        $random = new Randomizer(new Mt19937($seed));
        [$connections, $places, $sizes] = self::getScheme($random, 16, 24);
        $service = self::factory()->blockDiagram();
        $drawing = $service->connectionsToDrawing($connections, new SliceAggregate(new ZeroSlice()), $sizes, $places);
        self::assertValid($drawing, $connections, $sizes);
        self::assertEqualsWithDelta($places, $drawing->vertexes, 1e-6);

        for ($step = 0; $step < 16; $step++) {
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
                $places = $moved + $places;
            }

            $drawing = $service->patch($drawing, $connections, $moved, $sizes);
            ksort($places);
            self::assertValid($drawing, $connections, $sizes);
            self::assertEqualsWithDelta($places, $drawing->vertexes, 1e-6);
        }
    }

    /**
     * Без мест рисуется любой граф, и непланарный тоже.
     */
    #[DataProvider('getSeeds')]
    public function testPlacesAreChosen(int $seed): void
    {
        [$connections, , $sizes] = self::getScheme(new Randomizer(new Mt19937($seed)), 16, 26);
        $drawing = self::factory()->blockDiagram()->connectionsToDrawing($connections, new SliceAggregate(new ZeroSlice()), $sizes);

        self::assertValid($drawing, $connections, $sizes);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function getSeeds(): iterable
    {
        for ($seed = 1; $seed <= 20; $seed++) {
            yield 'seed '.$seed => [$seed];
        }
    }

    public function testPlanarGraphHasNoCrossings(): void
    {
        $graph = [[1 => true, 2 => true, 3 => true], [0 => true, 2 => true, 3 => true], [0 => true, 1 => true, 3 => true], [0 => true, 1 => true, 2 => true]];
        $sizes = array_fill(0, 4, new PadSize(12, 3.6));
        $drawing = self::factory()->blockDiagram()->connectionsToDrawing($graph, new SliceAggregate(new ZeroSlice()), $sizes);

        self::assertSame(0, self::assertValid($drawing, $graph, $sizes));
    }

    /**
     * У блока много связей, и на его стороне им тесно: они сходятся к нему
     * веером, а лишних пересечений от этого нет.
     */
    #[DataProvider('getSeeds')]
    public function testFinishingAddsNoCrossings(int $seed): void
    {
        $random = new Randomizer(new Mt19937($seed));
        [$connections, , $sizes] = self::getScheme($random, 18, 22);

        for ($vertex = 3; $vertex < 18; $vertex += 2) {
            $connections[1][$vertex] = $connections[$vertex][1] = true;
        }

        $slice = static fn (): SliceAggregate => new SliceAggregate(new ZeroSlice());
        $least = array_sum(array_map(
            static fn (Crossed $part): int => $part->crossings(),
            self::factory()->crossing()->cross($connections, $slice()),
        ));
        $drawing = self::factory()->blockDiagram()->connectionsToDrawing($connections, $slice(), $sizes);

        self::assertSame($least, self::assertValid($drawing, $connections, $sizes));

        foreach ($drawing->boxes as $vertex => [$low, $high]) {
            self::assertEqualsWithDelta($sizes[$vertex]->width, $high->x - $low->x, 1e-6);
            self::assertEqualsWithDelta($sizes[$vertex]->height, $high->y - $low->y, 1e-6);
        }

        foreach ($drawing->edges as $edge => $points) {
            foreach (array_map(intval(...), explode('-', $edge)) as $end => $vertex) {
                [$low, $high] = $drawing->boxes[$vertex];
                $point = $points[$end === 0 ? 0 : count($points) - 1];
                self::assertEqualsWithDelta(0, min(abs($point->x - $low->x), abs($point->x - $high->x), abs($point->y - $low->y), abs($point->y - $high->y)), 1e-6);
            }
        }
    }

    /**
     * Линии уже коротки: второй раз сжимать нечего, а раздвинутое сходится назад.
     */
    public function testSpreadDrawingIsTightened(): void
    {
        [$connections, , $sizes] = self::getScheme(new Randomizer(new Mt19937(7)), 16, 24);
        $drawing = self::factory()->blockDiagram()->connectionsToDrawing($connections, new SliceAggregate(new ZeroSlice()), $sizes);
        // Просветы втрое шире, а блоки те же.
        $far = static fn (Point2D $point): Point2D => new Point2D($point->x * 3, $point->y * 3);
        $wide = new OrthogonalDrawing(
            array_map($far, $drawing->vertexes),
            array_map(static fn (array $points): array => array_map($far, $points), $drawing->edges),
            $drawing->bends,
            array_map(static fn (array $box): array => [$far($box[0]), $far($box[1])], $drawing->boxes),
        );
        $big = array_map(static fn (PadSize $size): PadSize => new PadSize($size->width * 3, $size->height * 3), $sizes);
        $tight = (new TightenService(new MinCostFlowService()))->tighten($wide);

        self::assertValid($tight, $connections, $big);
        self::assertLessThan(0.9 * self::measure($wide), self::measure($tight));
    }

    private static function measure(OrthogonalDrawing $drawing): float
    {
        $length = 0.0;

        foreach ($drawing->edges as $points) {
            for ($index = 1; $index < count($points); $index++) {
                $length += abs($points[$index]->x - $points[$index - 1]->x) + abs($points[$index]->y - $points[$index - 1]->y);
            }
        }

        return $length;
    }

    public function testEditTouchesOnlyWhatMoved(): void
    {
        [$connections, $places, $sizes] = self::getScheme(new Randomizer(new Mt19937(5)), 16, 24);
        $service = self::factory()->blockDiagram();
        $before = $service->connectionsToDrawing($connections, new SliceAggregate(new ZeroSlice()), $sizes, $places);
        $right = max([0.0, ...array_map(static fn (Point2D $point): float => $point->x, $places)]) + 40;
        $after = $service->patch($before, $connections, [3 => new Point2D($right, 0)], $sizes);
        [$low, $high] = $before->boxes[3];

        foreach ($before->edges as $edge => $points) {
            $isNear = in_array('3', explode('-', $edge), true);

            // Кто обходил блок вплотную, тому крюк больше не нужен.
            for ($index = 1; $index < count($points); $index++) {
                [$p, $q] = [$points[$index - 1], $points[$index]];
                $isNear = $isNear || (min($p->x, $q->x) < $high->x + 1.2 && max($p->x, $q->x) > $low->x - 1.2
                    && min($p->y, $q->y) < $high->y + 1.2 && max($p->y, $q->y) > $low->y - 1.2);
            }

            if (! $isNear) {
                self::assertEquals($points, $after->edges[$edge]);
            }
        }

        self::assertEquals($before, $service->patch($before, $connections, [], $sizes));
    }

    /**
     * Блоки друг на друге, вплотную, один внутри другого: линий столько же.
     */
    public function testCrowdedBlocksAreStillConnected(): void
    {
        $graph = array_fill(0, 5, []);

        foreach (range(0, 4) as $a) {
            foreach (range(0, 4) as $b) {
                if ($a !== $b) {
                    $graph[$a][$b] = true;
                }
            }
        }

        $drawing = self::factory()->blockDiagram()->connectionsToDrawing(
            $graph,
            new SliceAggregate(new ZeroSlice()),
            [new PadSize(10, 4), new PadSize(10, 4), new PadSize(2, 1), new PadSize(10, 4), new PadSize(10, 4)],
            [new Point2D(0, 0), new Point2D(5, 1), new Point2D(0, 0), new Point2D(10, 4.2), new Point2D(-10, 0)],
        );

        self::assertCount(10, $drawing->edges);

        foreach ($drawing->edges as $points) {
            self::assertGreaterThan(1, count($points));
            self::assertStraight($points);
        }
    }

    public function testNewBlockNeedsPlace(): void
    {
        $this->expectException(InvalidArgumentException::class);
        self::factory()->blockDiagram()->patch(new OrthogonalDrawing([], [], 0), [[]]);
    }

    /**
     * @return array{array<int, array<int, true>>, array<int, Point2D>, array<int, PadSize>}
     */
    private static function getScheme(Randomizer $random, int $vertexes, int $edges): array
    {
        $places = $sizes = [];

        for ($vertex = 0; $vertex < $vertexes; $vertex++) {
            $places[$vertex] = new Point2D($vertex % 4 * 23 + $random->getInt(-20, 20) / 10, intdiv($vertex, 4) * 9 + $random->getInt(-15, 15) / 10);
            $sizes[$vertex] = new PadSize($random->getInt(64, 170) / 10, 3.6);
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
            $place = new Point2D($places[$vertex]->x + $random->getInt(-250, 250) / 10, $places[$vertex]->y + $random->getInt(-150, 150) / 10);
            $isFree = true;

            foreach (array_diff_key($places, [$vertex => true]) as $other => $point) {
                $isFree = $isFree && (abs($place->x - $point->x) > ($sizes[$vertex]->width + $sizes[$other]->width) / 2 + 2
                    || abs($place->y - $point->y) > ($sizes[$vertex]->height + $sizes[$other]->height) / 2 + 2);
            }

            if ($isFree) {
                return $place;
            }
        }

        return $places[$vertex];
    }

    /**
     * @param array<int, array<int, true>> $connections
     * @param array<int, PadSize> $sizes
     *
     * @return int сколько пересечений
     */
    private static function assertValid(OrthogonalDrawing $drawing, array $connections, array $sizes): int
    {
        $edges = [];

        foreach ($connections as $a => $neighbours) {
            foreach (array_keys($neighbours) as $b) {
                if ($a < $b) {
                    $edges[] = $a.'-'.$b;
                }
            }
        }

        self::assertEqualsCanonicalizing($edges, array_keys($drawing->edges));
        self::assertEqualsCanonicalizing(array_keys($connections), array_keys($drawing->boxes));
        $segments = [];

        foreach ($drawing->boxes as $vertex => [$low, $high]) {
            self::assertEqualsWithDelta([$sizes[$vertex]->width, $sizes[$vertex]->height], [$high->x - $low->x, $high->y - $low->y], 1e-6);
        }

        foreach ($drawing->edges as $edge => $points) {
            self::assertStraight($points);
            [$a, $b] = array_map(intval(...), explode('-', $edge));

            foreach ([[$a, $points[0]], [$b, $points[count($points) - 1]]] as [$vertex, $end]) {
                [$low, $high] = $drawing->boxes[$vertex];
                $away = [$end->x - $low->x, $high->x - $end->x, $end->y - $low->y, $high->y - $end->y];
                self::assertEqualsWithDelta(0.0, min($away), 1e-6, $edge.' не доходит до края '.$vertex);
            }

            for ($index = 1; $index < count($points); $index++) {
                [$p, $q] = [$points[$index - 1], $points[$index]];
                $box = [min($p->x, $q->x), min($p->y, $q->y), max($p->x, $q->x), max($p->y, $q->y)];

                foreach ($drawing->boxes as $vertex => [$low, $high]) {
                    self::assertFalse(
                        $box[0] < $high->x - 1e-6 && $box[2] > $low->x + 1e-6 && $box[1] < $high->y - 1e-6 && $box[3] > $low->y + 1e-6,
                        $edge.' под блоком '.$vertex,
                    );
                }

                $segments[] = [$edge, $box];
            }
        }

        $crossings = 0;

        foreach ($segments as $number => [$edge, $box]) {
            foreach (array_slice($segments, $number + 1) as [$other, $next]) {
                if ($edge === $other) {
                    continue;
                }

                $isMet = $box[0] < $next[2] + 1e-6 && $next[0] < $box[2] + 1e-6 && $box[1] < $next[3] + 1e-6 && $next[1] < $box[3] + 1e-6;

                if ($isMet) {
                    // Встретиться можно только поперёк, и не на повороте.
                    [$flat, $tall] = $box[1] === $box[3] ? [$box, $next] : [$next, $box];
                    self::assertTrue(
                        $tall[0] > $flat[0] + 1e-6 && $tall[0] < $flat[2] - 1e-6 && $flat[1] > $tall[1] + 1e-6 && $flat[1] < $tall[3] - 1e-6,
                        $edge.' касается '.$other,
                    );
                    $crossings++;
                }
            }
        }

        return $crossings;
    }

    /**
     * @param list<Point2D> $points
     */
    private static function assertStraight(array $points): void
    {
        for ($index = 1; $index < count($points); $index++) {
            self::assertTrue($points[$index - 1]->x === $points[$index]->x || $points[$index - 1]->y === $points[$index]->y);
        }
    }
}
