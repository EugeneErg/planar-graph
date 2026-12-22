<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\Graphs\Aggregates\SliceAggregate;
use EugeneErg\Graphs\Services\SheetPathService;
use EugeneErg\Graphs\ValueObjects\Orthogonal\LayeredDrawing;
use EugeneErg\Graphs\ValueObjects\Orthogonal\PadSize;
use EugeneErg\Graphs\ValueObjects\Point2D;
use EugeneErg\Graphs\ValueObjects\ZeroSlice;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Правка платы: рисунок остаётся верным после любой правки, а чего правка
 * не касалась, стоит точно там же.
 */
final class LayeredPatchServiceTest extends AbstractTestCase
{
    /**
     * Площадку уводят на свободное место: чужие площадки и дорожки не
     * сдвинулись ни на волос.
     */
    public function testNothingElseMoves(): void
    {
        [$graph, $sizes] = [self::getChain(6), array_fill(0, 6, new PadSize(6, 3))];
        $drawing = self::draw($graph, $sizes);
        [, $high] = $drawing->bounds();
        $result = self::factory()->layeredPatch()->patch($drawing, $graph, [5 => new Point2D($high->x + 8, $high->y + 8)], $sizes);

        self::assertValid($graph, $result);

        foreach (range(0, 4) as $vertex) {
            self::assertEquals($drawing->pads[$vertex], $result->pads[$vertex]);
        }

        foreach (['0-1', '1-2', '2-3', '3-4'] as $edge) {
            self::assertEquals($drawing->layers[0][$edge], $result->layers[0][$edge]);
        }

        self::assertEqualsWithDelta($high->x + 8, $result->vertexes[5]->x, 1e-6);
    }

    /**
     * Площадку ставят куда попало, в том числе на чужие дорожки и впритык
     * к соседям, раз за разом.
     */
    #[DataProvider('getSeeds')]
    public function testDrawingStaysValidAfterManyEdits(int $seed): void
    {
        $random = new Randomizer(new Mt19937($seed));
        $graph = (new RandomGraphs($seed))->nonPlanar()[1];
        $sizes = array_map(static fn (): PadSize => new PadSize($random->getInt(3, 9), 3), $graph);
        $drawing = self::draw($graph, $sizes);
        $patch = self::factory()->layeredPatch();

        for ($edit = 0; $edit < 6; $edit++) {
            $vertex = $random->getInt(0, count($graph) - 1);
            [$low, $high] = $drawing->bounds();
            $place = new Point2D(
                $low->x + $random->nextFloat() * ($high->x - $low->x),
                $low->y + $random->nextFloat() * ($high->y - $low->y),
            );
            $drawing = $patch->patch($drawing, $graph, [$vertex => $place], $sizes);
            self::assertValid($graph, $drawing);

            foreach ($sizes as $pad => $size) {
                self::assertGreaterThanOrEqual($size->width - 1e-6, $drawing->pads[$pad][1]->x - $drawing->pads[$pad][0]->x);
            }
        }
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function getSeeds(): iterable
    {
        for ($seed = 1; $seed <= 25; $seed++) {
            yield 'seed '.$seed => [$seed];
        }
    }

    /**
     * Рёбра и вершины появляются и уходят, и плату можно собрать с нуля.
     */
    public function testEdgesAndVertexesComeAndGo(): void
    {
        $patch = self::factory()->layeredPatch();
        $places = [];

        foreach (range(0, 8) as $vertex) {
            $places[$vertex] = new Point2D(10 * ($vertex % 3), 10 * intdiv($vertex, 3));
        }

        $graph = self::getChain(9);
        $drawing = $patch->patch(new LayeredDrawing([], [], []), $graph, $places);
        self::assertValid($graph, $drawing);

        $graph[0][8] = $graph[8][0] = $graph[2][6] = $graph[6][2] = true;
        unset($graph[3][4], $graph[4][3]);
        $drawing = $patch->patch($drawing, $graph);
        self::assertValid($graph, $drawing);

        unset($graph[8], $graph[0][8], $graph[7][8]);
        $drawing = $patch->patch($drawing, $graph);
        self::assertValid($graph, $drawing);
        self::assertArrayNotHasKey(8, $drawing->pads);

        $graph[9] = [4 => true];
        $graph[4][9] = true;
        // Прямо на чужую площадку: разойтись — забота правки.
        self::assertValid($graph, $patch->patch($drawing, $graph, [9 => $drawing->vertexes[1]]));
    }

    /**
     * Площадки уже отступа от угла и вплотную друг к другу.
     */
    public function testTinyPadsAreConnected(): void
    {
        $graph = [0 => [1 => true, 2 => true, 3 => true], 1 => [0 => true, 2 => true], 2 => [0 => true, 1 => true], 3 => [0 => true]];
        $places = [new Point2D(0, 0), new Point2D(0.3, 0), new Point2D(0, 0.3), new Point2D(0.3, 0.3)];
        $sizes = array_fill(0, 4, new PadSize(0.2, 0.2));

        self::assertValid($graph, self::factory()->layeredPatch()->patch(new LayeredDrawing([], [], []), $graph, $places, $sizes));
    }

    public function testNewVertexNeedsPlace(): void
    {
        $this->expectException(InvalidArgumentException::class);
        self::factory()->layeredPatch()->patch(new LayeredDrawing([], [], []), [0 => []]);
    }

    /**
     * @return array<int, array<int, true>>
     */
    private static function getChain(int $size): array
    {
        $graph = array_fill(0, $size, []);

        for ($vertex = 1; $vertex < $size; $vertex++) {
            $graph[$vertex][$vertex - 1] = $graph[$vertex - 1][$vertex] = true;
        }

        return $graph;
    }

    /**
     * @param array<int, array<int, true>> $graph
     * @param array<int, PadSize> $sizes
     */
    private static function draw(array $graph, array $sizes): LayeredDrawing
    {
        $places = [];

        foreach (array_keys($graph) as $index => $vertex) {
            $places[$vertex] = new Point2D($index % 4, intdiv($index, 4));
        }

        return self::factory()->layered()->connectionsToDrawing($graph, new SliceAggregate(new ZeroSlice()), places: $places, sizes: $sizes);
    }

    /**
     * Дорожки прямые, упираются в свои площадки, не касаются чужих и друг
     * друга внутри слоя; площадки порознь; нарисованы все рёбра.
     *
     * @param array<int, array<int, true>> $graph
     */
    private static function assertValid(array $graph, LayeredDrawing $drawing): void
    {
        $box = static fn (Point2D $p, Point2D $q): array => [min($p->x, $q->x), min($p->y, $q->y), max($p->x, $q->x), max($p->y, $q->y)];
        $pads = array_map(static fn (array $pad): array => $box(...$pad), $drawing->pads);
        self::assertEqualsCanonicalizing(array_keys($graph), array_keys($pads));

        foreach ($pads as $a => $first) {
            foreach ($pads as $b => $second) {
                self::assertFalse($a < $b && SheetPathService::isTouching($first, $second), sprintf('Площадки %d и %d наехали друг на друга.', $a, $b));
            }
        }

        $wanted = [];

        foreach ($graph as $a => $neighbours) {
            foreach (array_keys($neighbours) as $b) {
                $wanted[min($a, $b).'-'.max($a, $b)] = true;
            }
        }

        $drawn = [];

        foreach ($drawing->layers as $traces) {
            $segments = [];

            foreach ($traces as $edge => $trace) {
                $drawn[] = $edge;
                [$a, $b] = array_map(intval(...), explode('-', $edge));
                $ends = [[$trace[0], $pads[$a]], [$trace[count($trace) - 1], $pads[$b]]];

                foreach ($ends as [$point, $pad]) {
                    self::assertTrue(SheetPathService::distance($box($point, $point), $pad) < 1e-6, sprintf('%s оторвалась от площадки.', $edge));
                }

                for ($index = 1; $index < count($trace); $index++) {
                    $segment = $box($trace[$index - 1], $trace[$index]);
                    self::assertTrue($segment[2] - $segment[0] < 1e-6 || $segment[3] - $segment[1] < 1e-6, sprintf('У %s косой отрезок.', $edge));

                    foreach ($pads as $vertex => $pad) {
                        self::assertFalse(
                            $vertex !== $a && $vertex !== $b && SheetPathService::isTouching(SheetPathService::grow($segment, 0.1), $pad),
                            sprintf('%s задевает площадку %d.', $edge, $vertex),
                        );
                    }

                    foreach ($segments as [$other, $its]) {
                        self::assertFalse(
                            $other !== $edge && SheetPathService::isTouching(SheetPathService::grow($segment, 0.1), SheetPathService::grow($its, 0.1)),
                            sprintf('%s и %s сошлись в одном слое.', $edge, $other),
                        );
                    }

                    $segments[] = [$edge, $segment];
                }
            }
        }

        self::assertEqualsCanonicalizing(array_keys($wanted), $drawn);
    }
}
