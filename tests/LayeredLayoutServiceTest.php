<?php

declare(strict_types=1);

namespace Tests;

use DOMDocument;
use EugeneErg\Graphs\Aggregates\SliceAggregate;
use EugeneErg\Graphs\ValueObjects\Orthogonal\LayeredDrawing;
use EugeneErg\Graphs\ValueObjects\Orthogonal\LayerRouting;
use EugeneErg\Graphs\ValueObjects\Orthogonal\PadSize;
use EugeneErg\Graphs\ValueObjects\Point2D;
use EugeneErg\Graphs\ValueObjects\SeededSlice;
use EugeneErg\Graphs\ValueObjects\ZeroSlice;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Рисунок по слоям, как плата. В каждом слое дорожки не касаются друг
 * друга и не заходят на чужие площадки, идут под прямыми углами и
 * упираются в свои площадки; все рёбра графа нарисованы ровно по разу.
 * «Точно» — слоёв столько же, сколько при разборе; «коротко» — не меньше.
 */
final class LayeredLayoutServiceTest extends AbstractTestCase
{
    public function testPlanarGraphIsOneLayer(): void
    {
        $graph = self::getBig1();
        $drawing = self::draw($graph, LayerRouting::Exact);

        self::assertCount(1, $drawing->layers);
        self::assertValid($graph, $drawing);
    }

    /**
     * @param array<int, array<int, true>> $graph
     */
    #[DataProvider('getGraphs')]
    public function testExactKeepsTheNumberOfLayers(array $graph): void
    {
        $drawing = self::draw($graph, LayerRouting::Exact);

        self::assertCount(count(self::factory()->layers()->split($graph)), $drawing->layers);
        self::assertValid($graph, $drawing);
    }

    /**
     * @param array<int, array<int, true>> $graph
     */
    #[DataProvider('getGraphs')]
    public function testShortMayAddLayers(array $graph): void
    {
        $drawing = self::draw($graph, LayerRouting::Short);

        self::assertGreaterThanOrEqual(count(self::factory()->layers()->split($graph)), count($drawing->layers));
        self::assertValid($graph, $drawing);
    }

    /**
     * Остов слоя растёт по настоящему пути дорожек, поэтому неудачных
     * исходов больше нет: K12 с разных срезов выходит длиной до 5000,
     * а раньше доходил до 11109.
     */
    public function testNoSliceMakesTracesMuchLonger(): void
    {
        for ($seed = 1; $seed <= 7; $seed++) {
            $drawing = self::factory()->layered()->connectionsToDrawing(self::complete(12), new SliceAggregate(new SeededSlice($seed)));
            $length = 0.0;

            foreach (array_merge(...array_map(array_values(...), $drawing->layers)) as $polyline) {
                for ($i = 1; $i < count($polyline); $i++) {
                    $length += abs($polyline[$i]->x - $polyline[$i - 1]->x) + abs($polyline[$i]->y - $polyline[$i - 1]->y);
                }
            }

            self::assertLessThan(5500, $length, 'Срез '.$seed);
        }
    }

    /**
     * Трассировка платит за излом: без этого K8 выходил с 42 изломами
     * и длиной дорожек 715, с ценой излома — 32 и 536.
     */
    public function testRoutingAvoidsNeedlessBends(): void
    {
        $drawing = self::factory()->layered()->connectionsToDrawing(self::complete(8), new SliceAggregate(new ZeroSlice()));
        $bends = 0;
        $length = 0.0;

        foreach (array_slice($drawing->layers, 1) as $layer) {
            foreach ($layer as $points) {
                $bends += count($points) - 2;

                for ($i = 0; $i + 1 < count($points); $i++) {
                    $length += abs($points[$i]->x - $points[$i + 1]->x) + abs($points[$i]->y - $points[$i + 1]->y);
                }
            }
        }

        self::assertLessThanOrEqual(36, $bends);
        self::assertLessThan(600, $length);
    }

    /**
     * Места заданы: площадки стоят в том же порядке по обеим осям, вершины
     * с одной координатой — на одной линии, а дорожки верны в каждом слое,
     * и в первом тоже.
     *
     * @param array<int, array<int, true>> $graph
     * @param array<int, Point2D> $places
     */
    #[DataProvider('getPlaced')]
    public function testGivenPlacesKeepTheirOrder(array $graph, array $places, LayerRouting $routing): void
    {
        $drawing = self::factory()->layered()->connectionsToDrawing($graph, new SliceAggregate(new ZeroSlice()), $routing, places: $places);
        $layers = count(self::factory()->layers()->split($graph));

        if ($routing === LayerRouting::Exact) {
            self::assertCount($layers, $drawing->layers);
        } else {
            self::assertGreaterThanOrEqual($layers, count($drawing->layers));
        }

        self::assertValid($graph, $drawing, 0);
        self::assertEqualsCanonicalizing(array_keys($graph), array_keys($drawing->vertexes));

        foreach ($places as $a => $first) {
            foreach ($places as $b => $second) {
                foreach (['x', 'y'] as $axis) {
                    // Почти равные координаты могут слиться в одну линию,
                    // но поменяться местами — нет.
                    if ($first->{$axis} <= $second->{$axis}) {
                        self::assertLessThanOrEqual($drawing->vertexes[$b]->{$axis}, $drawing->vertexes[$a]->{$axis});
                    }
                }

                if ($a !== $b) {
                    self::assertFalse(
                        self::touches(...$drawing->pads[$a], ...$drawing->pads[$b]),
                        sprintf('Площадки %d и %d касаются.', $a, $b),
                    );
                }
            }
        }
    }

    /**
     * @return iterable<string, array{array<int, array<int, true>>, array<int, Point2D>, LayerRouting}>
     */
    public static function getPlaced(): iterable
    {
        foreach (LayerRouting::cases() as $routing) {
            foreach ([4, 6, 8] as $size) {
                yield sprintf('K%d сеткой, %s', $size, $routing->name) => [self::complete($size), self::getRows(range(0, $size - 1)), $routing];
            }

            for ($seed = 1; $seed <= 12; $seed++) {
                $graphs = new RandomGraphs($seed);
                $graph = ($seed % 2 === 0 ? $graphs->nonPlanar() : $graphs->planar())[1];

                if (count($graph) <= 14) {
                    yield sprintf('seed %d, %s', $seed, $routing->name) => [$graph, self::getScattered(array_keys($graph), $seed), $routing];
                }
            }
        }

        yield 'одна вершина' => [[5 => []], [5 => new Point2D(3.5, -2)], LayerRouting::Exact];
        yield 'без рёбер' => [[1 => [], 2 => []], [1 => new Point2D(0, 0), 2 => new Point2D(0.1, 0)], LayerRouting::Exact];
    }

    /**
     * Места, на которых граф уже нарисован без пересечений, почти не
     * заставляют дорожки делать крюки.
     */
    public function testGoodPlacesGiveShortTraces(): void
    {
        $graph = self::getBig1();
        $places = self::factory()->create()->connectionsToCoordinates($graph, new SliceAggregate(new ZeroSlice()));
        $drawing = self::factory()->layered()->connectionsToDrawing($graph, new SliceAggregate(new ZeroSlice()), places: $places);
        $length = 0.0;
        $straight = 0.0;

        foreach ($drawing->layers[0] as $key => $points) {
            [$a, $b] = array_map(intval(...), explode('-', $key));
            $straight += abs($drawing->vertexes[$a]->x - $drawing->vertexes[$b]->x) + abs($drawing->vertexes[$a]->y - $drawing->vertexes[$b]->y);

            for ($i = 1; $i < count($points); $i++) {
                $length += abs($points[$i]->x - $points[$i - 1]->x) + abs($points[$i]->y - $points[$i - 1]->y);
            }
        }

        self::assertCount(1, $drawing->layers);
        self::assertLessThan($straight, $length);
    }

    /**
     * @param array<int, Point2D> $places
     */
    #[DataProvider('getWrongPlaces')]
    public function testWrongPlacesAreRejected(array $places, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        self::factory()->layered()->connectionsToDrawing([0 => [1 => true], 1 => [0 => true]], new SliceAggregate(new ZeroSlice()), places: $places);
    }

    /**
     * @return iterable<string, array{array<int, Point2D>, string}>
     */
    public static function getWrongPlaces(): iterable
    {
        yield 'не всем' => [[0 => new Point2D()], 'Места нужны всем'];
        yield 'лишняя' => [self::getRows([0, 1, 2]), 'Места нужны всем'];
        yield 'одно на двоих' => [[0 => new Point2D(1, 1), 1 => new Point2D(1, 1)], 'на одном месте'];
    }

    /**
     * С шагом дорожек площадки стоят ровно там, где указано, а рисунок —
     * в тех же единицах.
     *
     * @param array<int, array<int, true>> $graph
     */
    #[DataProvider('getPinned')]
    public function testPitchPinsThePads(array $graph, int $seed): void
    {
        $pitch = 0.25;
        $places = self::getPinnedPlaces(array_keys($graph), $seed, $pitch);
        $drawing = self::factory()->layered()->connectionsToDrawing(
            $graph,
            new SliceAggregate(new ZeroSlice()),
            LayerRouting::Short,
            places: $places,
            pitch: $pitch,
        );

        foreach ($places as $vertex => $place) {
            self::assertEqualsWithDelta($place, $drawing->vertexes[$vertex], 1e-9);
            [$low, $high] = $drawing->pads[$vertex];
            self::assertEqualsWithDelta([2 * $pitch, 2 * $pitch], [$high->x - $low->x, $high->y - $low->y], 1e-9);
        }

        self::assertValid($graph, $drawing, 0);

        // Дорожки одного слоя не ближе шага.
        foreach ($drawing->layers as $layer) {
            foreach ($layer as $first => $trace) {
                foreach ($layer as $second => $other) {
                    for ($i = 1; $first < $second && $i < count($trace); $i++) {
                        for ($j = 1; $j < count($other); $j++) {
                            [$p, $q] = [self::low($trace[$i - 1], $trace[$i]), self::high($trace[$i - 1], $trace[$i])];
                            [$r, $s] = [self::low($other[$j - 1], $other[$j]), self::high($other[$j - 1], $other[$j])];
                            self::assertGreaterThan($pitch - 1e-9, max($r->x - $q->x, $p->x - $s->x, $r->y - $q->y, $p->y - $s->y));
                        }
                    }
                }
            }
        }
    }

    /**
     * @return iterable<string, array{array<int, array<int, true>>, int}>
     */
    public static function getPinned(): iterable
    {
        yield 'Big1' => [self::getBig1(), 1];
        yield 'K8' => [self::complete(8), 2];

        for ($seed = 1; $seed <= 12; $seed++) {
            $graphs = new RandomGraphs($seed);
            yield 'seed '.$seed => [($seed % 2 === 0 ? $graphs->nonPlanar() : $graphs->planar())[1], $seed];
        }
    }

    /**
     * Плата датчика: экран (5) и процессор (0) стоят рядом, между ними пусто,
     * а кнопки (6) держатся только на них двоих. Раньше укладка клала кнопки
     * между ними, и дорожка обходила их кругом, а остальные обвивали плату
     * по спирали: вся длина была в 3,3 раза больше расстояний между
     * площадками.
     */
    public function testTracesDoNotWindAroundForTheOrder(): void
    {
        [$graph, $places] = self::getSensor();
        $drawing = self::factory()->layered()->connectionsToDrawing($graph, new SliceAggregate(new ZeroSlice()), places: $places);

        self::assertValid($graph, $drawing, 0);
        self::assertCount(2, $drawing->layers);
        self::assertLessThan(1.35, self::getDetour($drawing));
        self::assertLessThan(1.25, self::getDetour($drawing, '0-5'));
    }

    /**
     * Чем дешевле слой, тем их больше и тем короче дорожки.
     */
    public function testLayersCanBePaidForShorterTraces(): void
    {
        $graph = self::complete(8);
        $places = array_map(static fn (int $vertex): Point2D => new Point2D($vertex % 4, -intdiv($vertex, 4)), range(0, 7));
        $layered = self::factory()->layered();
        $few = $layered->connectionsToDrawing($graph, new SliceAggregate(new ZeroSlice()), places: $places);
        $many = $layered->connectionsToDrawing($graph, new SliceAggregate(new ZeroSlice()), places: $places, layerPrice: 0.1);

        self::assertCount(2, $few->layers);
        self::assertGreaterThan(2, count($many->layers));
        self::assertLessThan(self::getDetour($few), self::getDetour($many));
        self::assertValid($graph, $many, 0);
    }

    #[DataProvider('getWrongPrices')]
    public function testWrongLayerPriceIsRejected(float $price, LayerRouting $routing): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Цена слоя');
        self::factory()->layered()->connectionsToDrawing(self::complete(4), new SliceAggregate(new ZeroSlice()), $routing, layerPrice: $price);
    }

    /**
     * @return iterable<string, array{float, LayerRouting}>
     */
    public static function getWrongPrices(): iterable
    {
        yield 'меньше нуля' => [-0.1, LayerRouting::Exact];
        yield 'не число' => [NAN, LayerRouting::Exact];
        yield 'способ «коротко»' => [0.5, LayerRouting::Short];
    }

    /**
     * Площадки — не меньше заданных, дорожки по-прежнему верны и упираются
     * в край, а лишнего площадка берёт, только если этого требуют выходы.
     *
     * @param array<int, array<int, true>> $graph
     * @param array<int, Point2D>|null $places
     */
    #[DataProvider('getSized')]
    public function testPadsFitTheirSizes(array $graph, ?array $places, LayerRouting $routing): void
    {
        $sizes = [];

        foreach (array_keys($graph) as $index => $vertex) {
            $sizes[$vertex] = new PadSize(3 + $index * 7 % 11, 2 + $index * 5 % 4);
        }

        $drawing = self::factory()->layered()->connectionsToDrawing(
            $graph,
            new SliceAggregate(new ZeroSlice()),
            $routing,
            places: $places,
            sizes: $sizes,
        );
        // Своими местами первый слой рисуется ортогонально, от середины площадки.
        self::assertValid($graph, $drawing, $places === null ? 1 : 0);

        foreach ($sizes as $vertex => $size) {
            [$low, $high] = $drawing->pads[$vertex];
            self::assertGreaterThanOrEqual($size->width - 1e-6, $high->x - $low->x);
            self::assertGreaterThanOrEqual($size->height - 1e-6, $high->y - $low->y);

            if (count($graph[$vertex]) < 2) {
                self::assertEqualsWithDelta($size->width, $high->x - $low->x, 1e-6);
                self::assertEqualsWithDelta($size->height, $high->y - $low->y, 1e-6);
            }
        }
    }

    /**
     * @return iterable<string, array{array<int, array<int, true>>, array<int, Point2D>|null, LayerRouting}>
     */
    public static function getSized(): iterable
    {
        [$sensor, $places] = self::getSensor();

        foreach (LayerRouting::cases() as $routing) {
            yield 'датчик, '.$routing->name => [$sensor, null, $routing];
            yield 'датчик на местах, '.$routing->name => [$sensor, $places, $routing];
            yield 'K9, '.$routing->name => [self::complete(9), null, $routing];
            yield 'Big1, '.$routing->name => [self::getBig1(), null, $routing];
            yield 'одна вершина, '.$routing->name => [[4 => []], [4 => new Point2D(0, 0)], $routing];

            for ($seed = 1; $seed <= 15; $seed++) {
                $graph = (new RandomGraphs($seed))->nonPlanar()[1];

                yield 'случайный '.$seed.', '.$routing->name => [$graph, self::getScattered(array_keys($graph), $seed), $routing];
            }
        }
    }

    public function testSizesNeedRoom(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('без шага дорожек');
        self::factory()->layered()->connectionsToDrawing(
            [0 => [1 => true], 1 => [0 => true]],
            new SliceAggregate(new ZeroSlice()),
            LayerRouting::Short,
            places: [new Point2D(0, 0), new Point2D(10, 0)],
            pitch: 0.5,
            sizes: [0 => new PadSize(4, 2)],
        );
    }

    /**
     * Во сколько раз дорожки длиннее расстояний между их площадками.
     */
    private static function getDetour(LayeredDrawing $drawing, ?string $only = null): float
    {
        $length = $direct = 0.0;

        foreach (array_merge(...$drawing->layers) as $key => $points) {
            if ($only !== null && $key !== $only) {
                continue;
            }

            [$a, $b] = array_map(intval(...), explode('-', $key));
            [[$lowA, $highA], [$lowB, $highB]] = [$drawing->pads[$a], $drawing->pads[$b]];
            $direct += max(0, $lowB->x - $highA->x, $lowA->x - $highB->x) + max(0, $lowB->y - $highA->y, $lowA->y - $highB->y);

            for ($i = 1; $i < count($points); $i++) {
                $length += abs($points[$i]->x - $points[$i - 1]->x) + abs($points[$i]->y - $points[$i - 1]->y);
            }
        }

        return $length / $direct;
    }

    /**
     * @return array{array<int, array<int, true>>, array<int, Point2D>}
     */
    private static function getSensor(): array
    {
        $graph = [];

        foreach ([
            [0, 1], [0, 2], [0, 3], [0, 4], [0, 5], [0, 6], [0, 7], [0, 8], [1, 2], [2, 3], [2, 4], [2, 5],
            [2, 7], [2, 8], [2, 9], [0, 9], [1, 3], [4, 8], [5, 6], [1, 7], [3, 7], [5, 9], [1, 5],
        ] as [$a, $b]) {
            $graph[$a][$b] = $graph[$b][$a] = true;
        }

        return [$graph, array_map(static fn (array $place): Point2D => new Point2D($place[0], -$place[1]), [
            [33, 24], [54, 11], [12, 24], [33, 6], [12, 42], [54, 40], [33, 43], [64, 24], [6, 9], [20, 13],
        ])];
    }

    /**
     * @param array<int, Point2D>|null $places
     */
    #[DataProvider('getWrongPitch')]
    public function testWrongPitchIsRejected(?array $places, float $pitch, LayerRouting $routing, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        self::factory()->layered()->connectionsToDrawing(
            [0 => [1 => true], 1 => [0 => true]],
            new SliceAggregate(new ZeroSlice()),
            $routing,
            places: $places,
            pitch: $pitch,
        );
    }

    /**
     * @return iterable<string, array{array<int, Point2D>|null, float, LayerRouting, string}>
     */
    public static function getWrongPitch(): iterable
    {
        yield 'мимо сетки' => [[new Point2D(0, 0), new Point2D(10.3, 0)], 0.5, LayerRouting::Short, 'Ближайшее место на сетке — (10.5; 0)'];
        yield 'вплотную' => [[new Point2D(0, 0), new Point2D(1, 0)], 0.5, LayerRouting::Short, 'слишком близко'];
        yield 'способ «точно»' => [[new Point2D(0, 0), new Point2D(10, 0)], 0.5, LayerRouting::Exact, 'LayerRouting::Short'];
        yield 'без мест' => [null, 0.5, LayerRouting::Short, 'только вместе с местами'];
        yield 'ноль' => [[new Point2D(0, 0), new Point2D(10, 0)], 0.0, LayerRouting::Short, 'положительное'];
    }

    /**
     * Случайные места на сетке, не ближе четырёх шагов.
     *
     * @param int[] $vertexes
     *
     * @return array<int, Point2D>
     */
    private static function getPinnedPlaces(array $vertexes, int $seed, float $pitch): array
    {
        $random = new Randomizer(new Mt19937($seed));
        $cells = array_slice($random->shuffleArray(range(0, 63)), 0, count($vertexes));
        $result = [];

        foreach (array_values($vertexes) as $number => $vertex) {
            $result[$vertex] = new Point2D(
                -3.1 + $pitch * (6 * ($cells[$number] % 8) + $random->getInt(0, 2)),
                7.7 + $pitch * (6 * intdiv($cells[$number], 8) + $random->getInt(0, 2)),
            );
        }

        return $result;
    }

    /**
     * @param int[] $vertexes
     *
     * @return array<int, Point2D>
     */
    private static function getRows(array $vertexes): array
    {
        $result = [];

        foreach (array_values($vertexes) as $number => $vertex) {
            $result[$vertex] = new Point2D(10 * ($number % 3), 10 * intdiv($number, 3));
        }

        return $result;
    }

    /**
     * @param int[] $vertexes
     *
     * @return array<int, Point2D>
     */
    private static function getScattered(array $vertexes, int $seed): array
    {
        $random = new Randomizer(new Mt19937($seed));
        $result = [];

        foreach ($vertexes as $vertex) {
            $result[$vertex] = new Point2D($random->getInt(-500, 500) / 7, $random->getInt(-500, 500) / 7);
        }

        return $result;
    }

    public function testSvgIsWellFormed(): void
    {
        $svg = self::factory()->layered()->connectionsToSvg(self::complete(6), new SliceAggregate(new ZeroSlice()));
        $document = new DOMDocument();

        self::assertTrue($document->loadXML($svg));
        self::assertSame(2, $document->getElementsByTagName('g')->length - 6);
    }

    /**
     * @return iterable<string, array{array<int, array<int, true>>}>
     */
    public static function getGraphs(): iterable
    {
        yield 'K3,3' => [self::getK33()];

        foreach ([5, 6, 8, 10] as $size) {
            yield 'K'.$size => [self::complete($size)];
        }

        for ($seed = 0; $seed < 25; $seed++) {
            [$kind, $connections] = (new RandomGraphs($seed))->nonPlanar();

            yield sprintf('seed %d, %s', $seed, $kind) => [$connections];
        }
    }

    /**
     * @return array<int, array<int, true>>
     */
    private static function complete(int $size): array
    {
        $graph = [];

        for ($a = 0; $a < $size; $a++) {
            for ($b = 0; $b < $size; $b++) {
                if ($a !== $b) {
                    $graph[$a][$b] = true;
                }
            }
        }

        return $graph;
    }

    /**
     * @param array<int, array<int, true>> $graph
     */
    private static function draw(array $graph, LayerRouting $routing): LayeredDrawing
    {
        return self::factory()->layered()->connectionsToDrawing($graph, new SliceAggregate(new ZeroSlice()), $routing);
    }

    /**
     * @param array<int, array<int, true>> $graph
     * @param int $from с какого слоя проверять дорожки
     */
    private static function assertValid(array $graph, LayeredDrawing $drawing, int $from = 1): void
    {
        $seen = [];

        foreach ($drawing->layers as $number => $layer) {
            foreach (array_keys($layer) as $key) {
                self::assertArrayNotHasKey($key, $seen, sprintf('Ребро %s нарисовано дважды.', $key));
                $seen[$key] = true;
                [$a, $b] = array_map(intval(...), explode('-', $key));
                self::assertArrayHasKey($b, $graph[$a], sprintf('Ребра %s нет в графе.', $key));
            }

            if ($number < $from) {
                // Первый слой — ортогональный рисунок, его проверяет свой тест.
                continue;
            }

            $segments = [];

            foreach ($layer as $key => $trace) {
                [$a, $b] = array_map(intval(...), explode('-', $key));
                self::assertOnRim($trace[0], $drawing->pads[$a], $key);
                self::assertOnRim($trace[count($trace) - 1], $drawing->pads[$b], $key);

                for ($k = 0; $k + 1 < count($trace); $k++) {
                    [$p, $q] = [$trace[$k], $trace[$k + 1]];
                    self::assertTrue(self::same($p->x, $q->x) || self::same($p->y, $q->y), sprintf('У %s косой отрезок.', $key));
                    $segments[] = [$key, $p, $q];

                    foreach ($drawing->pads as $vertex => $pad) {
                        if ($vertex !== $a && $vertex !== $b) {
                            self::assertFalse(self::touches($p, $q, ...$pad), sprintf('%s задевает площадку %d.', $key, $vertex));
                        }
                    }
                }
            }

            foreach ($segments as $i => [$first, $p, $q]) {
                foreach ($segments as $j => [$second, $r, $s]) {
                    if ($j > $i && $first !== $second) {
                        self::assertFalse(
                            self::touches($p, $q, self::low($r, $s), self::high($r, $s)),
                            sprintf('В слое %d касаются %s и %s.', $number, $first, $second),
                        );
                    }
                }
            }
        }

        self::assertCount(intdiv(array_sum(array_map('count', $graph)), 2), $seen, 'Нарисованы не все рёбра.');
    }

    /**
     * @param array{Point2D, Point2D} $pad
     */
    private static function assertOnRim(Point2D $point, array $pad, string $key): void
    {
        [$low, $high] = $pad;
        $inside = $point->x >= $low->x - 1e-9 && $point->x <= $high->x + 1e-9
            && $point->y >= $low->y - 1e-9 && $point->y <= $high->y + 1e-9;
        $onEdge = self::same($point->x, $low->x) || self::same($point->x, $high->x)
            || self::same($point->y, $low->y) || self::same($point->y, $high->y);

        self::assertTrue($inside && $onEdge, sprintf('Дорожка %s не упирается в край своей площадки.', $key));
    }

    /**
     * Касается ли отрезок прямоугольника (с краем).
     */
    private static function touches(Point2D $p, Point2D $q, Point2D $low, Point2D $high): bool
    {
        return max($p->x, $q->x) >= $low->x - 1e-9 && min($p->x, $q->x) <= $high->x + 1e-9
            && max($p->y, $q->y) >= $low->y - 1e-9 && min($p->y, $q->y) <= $high->y + 1e-9;
    }

    private static function low(Point2D $a, Point2D $b): Point2D
    {
        return new Point2D(min($a->x, $b->x), min($a->y, $b->y));
    }

    private static function high(Point2D $a, Point2D $b): Point2D
    {
        return new Point2D(max($a->x, $b->x), max($a->y, $b->y));
    }

    private static function same(float $a, float $b): bool
    {
        return abs($a - $b) < 1e-9;
    }
}
