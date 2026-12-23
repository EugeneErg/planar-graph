<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\ValueObjects\Harness\Harness;
use EugeneErg\Graphs\ValueObjects\Harness\HarnessDrawing;
use EugeneErg\Graphs\ValueObjects\Harness\WirePiece;
use EugeneErg\Graphs\ValueObjects\Point2D;

/**
 * Провода по каркасу, у которого уже есть места.
 *
 * В трассе провода лежат вплотную, в том порядке, в каком расходятся на её
 * концах. Трасса (`Bundle`) — её концы, провода по порядку и плотность: какую
 * долю обычного шага они занимают. В развилке каждый провод — дуга, перпендикулярная её кругу. Это
 * прямые Лобачевского в круге: если концы двух дуг не чередуются, дуги не
 * пересекаются, а если чередуются — пересекаются ровно раз. В плоском жгуте
 * чередоваться концам не даёт порядок проводов, поэтому пересечений нет
 * по построению, а не по проверке. У проводов в изоляции порядок подбирает
 * `WireOrderService`, а у нижнего провода на пересечении остаётся разрыв.
 *
 * @phpstan-import-type Box from GeometryService
 *
 * @phpstan-type Bundle array{int, int, list<string>, float}
 */
final readonly class HarnessGeometryService
{
    /** Просвет между развилками, чужими трассами и вершинами. */
    private const float GAP = 4.0;

    /** Плотнее этой доли обычного шага провода не лежат: на глаз это уже одна линия. */
    private const float THINNEST = 0.02;

    /**
     * @param float $spacing длина средней трассы
     * @param float $pitch шаг проводов в трассе
     * @param float $vertexRadius радиус вершины
     * @param float $wireWidth толщина провода
     */
    public function __construct(
        private GeometryService $geometry,
        private WireOrderService $order,
        private float $spacing = 95.0,
        private float $pitch = 3.4,
        private float $vertexRadius = 13.0,
        private float $wireWidth = 2.1,
    ) {
    }

    /**
     * @param array<int, Point2D> $places места узлов каркаса, масштаб любой
     * @param array<int, Box> $boxes прямоугольники вершин в том же масштабе: чужие провода их обходят
     * @param bool $isTight растягивать рисунок только под необходимое: плавные повороты — где для них есть место
     * @param float|null $scale во сколько раз растянуть места. Где проводам при этом тесно, они лежат плотнее,
     *     а остальные — как обычно. null — столько, чтобы тесно не было нигде
     */
    public function draw(Harness $harness, array $places, array $boxes = [], bool $isTight = false, ?float $scale = null): HarnessDrawing
    {
        $bundles = $this->getBundles($harness, $places);
        $isHub = array_flip($harness->hubs);
        $unit = $scale ?? $this->getUnit($bundles, $places);
        [$places, $boxes] = [$this->scale($places, $unit), self::scaleBoxes($boxes, $unit)];
        $radii = $wanted = [];

        foreach ($harness->rotation as $node => $around) {
            $widest = max([1, ...array_map(static fn (int $other): int => count($bundles[min($node, $other).'-'.max($node, $other)][2]), $around)]);
            $least = $this->getNodeRadius($widest, isset($isHub[$node]));
            $radii[$node] = $this->getRadius($node, $around, $bundles, $places, $least);
            // Такой круг нужен, чтобы провода в развилке поворачивали плавно.
            $wanted[$node] = isset($isHub[$node])
                ? $this->getRadius($node, $around, $bundles, $places, $widest * $this->pitch * 1.3 + $this->vertexRadius)
                : $radii[$node];
        }

        $radii = $isTight ? $radii : $wanted;

        if ($scale === null) {
            // Не хватает места — растягивается весь рисунок, форма та же.
            $stretch = $this->getStretch($bundles, $places, $radii);
            $stretch = max($stretch, $this->getBoxStretch($harness, $bundles, $places, $radii, $boxes, $stretch));
            [$places, $boxes] = [$this->scale($places, $stretch), self::scaleBoxes($boxes, $stretch)];
        } else {
            [$bundles, $radii] = $this->squeeze($harness, $bundles, $places, $radii, $boxes);
        }

        $radii = $this->widen($radii, $wanted, $bundles, $places, $isHub, $boxes);
        $wires = [];

        foreach ($harness->routes as $edge => $route) {
            $wires[$edge] = $this->getWire($edge, $route, $bundles, $places, $radii);
        }

        $trench = 0.0;
        $wire = 0.0;

        foreach ($bundles as [$a, $b, $edges]) {
            $length = $this->geometry->distance($places[$a], $places[$b]);
            $trench += $length;
            $wire += $length * count($edges);
        }

        return new HarnessDrawing(
            array_diff_key($places, $isHub),
            $wires,
            $this->getTies($bundles, $places, $radii, $boxes),
            array_values(array_map(static fn (array $bundle): array => $bundle[2], $bundles)),
            $trench,
            $wire,
            $this->getBridges($harness, $bundles, $places, $radii),
            array_intersect_key($places, $isHub),
            $harness->routes,
        );
    }

    /**
     * Наименьший радиус узла, у которого самая широкая трасса — в столько
     * проводов: меньше в круг не войдут её края.
     */
    public function getNodeRadius(int $widest, bool $isHub): float
    {
        $width = $widest * $this->pitch;

        return $isHub ? $width * 0.65 + self::GAP : max($this->vertexRadius, $width * 0.65);
    }

    /**
     * Сколько места от оси трассы до чужого узла.
     */
    public function getTrunkHalf(int $width): float
    {
        return $width * $this->pitch / 2 + self::GAP;
    }

    /**
     * Трассы и порядок проводов в них — слева направо, если смотреть
     * от младшего узла к старшему в осях SVG.
     *
     * Два провода идут рядом, пока не разойдутся: кто дальше сворачивает
     * левее, тот левее и лежит. Не разошлись впереди — смотрим назад.
     *
     * @param array<int, Point2D> $places
     *
     * @return array<string, Bundle> плотность пока у всех обычная
     */
    private function getBundles(Harness $harness, array $places): array
    {
        $result = [];

        foreach ($harness->routes as $edge => $route) {
            for ($i = 1; $i < count($route); $i++) {
                [$a, $b] = [min($route[$i - 1], $route[$i]), max($route[$i - 1], $route[$i])];
                $result[$a.'-'.$b] ??= [$a, $b, []];
                $result[$a.'-'.$b][2][] = $edge;
            }
        }

        foreach ($result as $key => [$a, $b, $edges]) {
            $keys = [];

            foreach ($edges as $edge) {
                $keys[$edge] = [
                    $this->getTurns($harness->routes[$edge], $a, $b, $places),
                    // Назад смотрим лицом в другую сторону: право и лево меняются.
                    array_map(static fn (float $turn): float => -$turn, $this->getTurns($harness->routes[$edge], $b, $a, $places)),
                ];
            }

            usort($edges, static fn (string $x, string $y): int => self::compare($keys[$x][0], $keys[$y][0])
                ?: self::compare($keys[$x][1], $keys[$y][1])
                ?: $x <=> $y);
            $result[$key][2] = $edges;
        }

        $around = [];

        foreach ($harness->rotation as $node => $others) {
            $angles = array_map(fn (int $other): float => $this->getAngle($places[$node], $places[$other]), array_combine($others, $others));
            asort($angles);
            $around[$node] = array_keys($angles);
        }

        return array_map(static fn (array $bundle): array => [...$bundle, 1.0], $this->order->order($harness->routes, $result, $around));
    }

    /**
     * @param list<float> $a
     * @param list<float> $b
     */
    private static function compare(array $a, array $b): int
    {
        foreach ($a as $index => $turn) {
            if (! isset($b[$index])) {
                return 1;
            }

            if ($turn !== $b[$index]) {
                return $turn <=> $b[$index];
            }
        }

        return count($a) <=> count($b);
    }

    /**
     * Повороты провода после отрезка `$from → $to`, положительные — направо.
     *
     * @param non-empty-list<int> $route
     * @param array<int, Point2D> $places
     *
     * @return list<float>
     */
    private function getTurns(array $route, int $from, int $to, array $places): array
    {
        $index = (int) array_search($to, $route, true);

        if (($route[$index - 1] ?? null) !== $from) {
            $route = array_reverse($route);
            $index = count($route) - 1 - $index;
        }

        $result = [];

        for (; $index + 1 < count($route); $index++) {
            $before = $this->getAngle($places[$route[$index - 1]], $places[$route[$index]]);
            $after = $this->getAngle($places[$route[$index]], $places[$route[$index + 1]]);
            $result[] = self::normalize($after - $before + M_PI) - M_PI;
        }

        return $result;
    }

    /**
     * Во сколько раз увеличить, чтобы средняя трасса стала нужной длины.
     *
     * @param array<string, Bundle> $bundles
     * @param array<int, Point2D> $places
     */
    private function getUnit(array $bundles, array $places): float
    {
        $lengths = array_map(
            fn (array $bundle): float => $this->geometry->distance($places[$bundle[0]], $places[$bundle[1]]),
            array_values($bundles),
        );
        sort($lengths);

        return $this->spacing / max($lengths[intdiv(count($lengths), 2)] ?? 1.0, 1e-9);
    }

    /**
     * Радиус круга, на краю которого трассы узла уже не налезают друг
     * на друга: чем теснее угол, тем дальше.
     *
     * @param list<int> $around
     * @param array<string, Bundle> $bundles
     * @param array<int, Point2D> $places
     * @param float $radius меньше нельзя
     */
    private function getRadius(int $node, array $around, array $bundles, array $places, float $radius): float
    {
        $trunks = [];

        foreach ($around as $other) {
            $width = count($bundles[min($node, $other).'-'.max($node, $other)][2]);
            $trunks[] = [$this->getAngle($places[$node], $places[$other]), $width];
        }

        usort($trunks, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        foreach ($trunks as $index => [$angle, $width]) {
            [$nextAngle, $nextWidth] = $trunks[($index + 1) % count($trunks)];
            $gap = self::normalize($nextAngle - $angle) ?: 2 * M_PI;
            // Полширины каждой трассы и чуть больше: крайние провода не
            // должны даже касаться.
            [$half, $nextHalf] = [($width + 0.6) * $this->pitch / 2, ($nextWidth + 0.6) * $this->pitch / 2];

            while (asin(min(1, $half / $radius)) + asin(min(1, $nextHalf / $radius)) > $gap * 0.95 && $radius < 1e6) {
                $radius *= 1.05;
            }
        }

        return $radius;
    }

    /**
     * Дать развилкам плавные повороты там, где для них есть место: рисунок
     * растягивается только под самое необходимое.
     *
     * @param array<int, float> $radii
     * @param array<int, float> $wanted
     * @param array<string, Bundle> $bundles
     * @param array<int, Point2D> $places
     * @param array<int, int> $isHub
     * @param array<int, Box> $boxes
     *
     * @return array<int, float>
     */
    private function widen(array $radii, array $wanted, array $bundles, array $places, array $isHub, array $boxes): array
    {
        $result = $radii;

        foreach (array_intersect_key($places, $isHub) as $node => $place) {
            $more = $wanted[$node] - $radii[$node];
            $part = 1.0;

            // Соседи делят просвет между собой: каждый получает одну и ту же
            // долю того, чего ему не хватает.
            foreach ($places as $other => $point) {
                if ($other !== $node) {
                    $free = $this->geometry->distance($place, $point) - $radii[$node] - $radii[$other] - self::GAP;
                    $part = min($part, $free / max($more + $wanted[$other] - $radii[$other], 1e-9));
                }
            }

            foreach ($bundles as [$a, $b, $edges, $density]) {
                if ($node !== $a && $node !== $b) {
                    $free = $this->geometry->distanceToSegment($place, $places[$a], $places[$b]) - $radii[$node] - $density * $this->getTrunkHalf(count($edges));
                    $part = min($part, $free / max($more, 1e-9));
                }
            }

            foreach ($boxes as $box) {
                $part = min($part, (sqrt($this->geometry->getBoxGap($place, $place, $box)[0]) - $radii[$node]) / max($more, 1e-9));
            }

            $result[$node] = $radii[$node] + max($part, 0.0) * $more;
        }

        return $result;
    }

    /**
     * Во сколько раз растянуть, чтобы круги узлов не задевали ни друг друга,
     * ни чужие трассы.
     *
     * @param array<string, Bundle> $bundles
     * @param array<int, Point2D> $places
     * @param array<int, float> $radii
     */
    private function getStretch(array $bundles, array $places, array $radii): float
    {
        $result = 1.0;

        foreach ($places as $node => $place) {
            foreach ($places as $other => $point) {
                if ($node < $other) {
                    $result = max($result, ($radii[$node] + $radii[$other] + self::GAP) / max($this->geometry->distance($place, $point), 1e-9));
                }
            }

            foreach ($bundles as [$a, $b, $edges]) {
                if ($node !== $a && $node !== $b) {
                    $need = $radii[$node] + $this->getTrunkHalf(count($edges));
                    $result = max($result, $need / max($this->geometry->distanceToSegment($place, $places[$a], $places[$b]), 1e-9));
                }
            }
        }

        return $result;
    }

    /**
     * Уложиться в те места, что есть: где тесно, круг развилки меньше,
     * а провода его трасс плотнее. Остальных это не касается.
     *
     * Каждое требование — «сумма размеров не больше расстояния», а размеры
     * только убывают, поэтому выполненное однажды уже не нарушится, и хватает
     * одного прохода.
     *
     * @param array<string, Bundle> $bundles
     * @param array<int, Point2D> $places
     * @param array<int, float> $radii
     * @param array<int, Box> $boxes
     *
     * @return array{array<string, Bundle>, array<int, float>} трассы с плотностью и радиусы узлов
     */
    private function squeeze(Harness $harness, array $bundles, array $places, array $radii, array $boxes): array
    {
        $isHub = array_flip($harness->hubs);
        $parts = $room = array_fill_keys(array_keys($places), 1.0);

        // Круг вершины бывает шире, чем нужно её проводам: запас уходит первым.
        foreach (array_diff_key($harness->rotation, $isHub) as $node => $around) {
            $widest = max([1, ...array_map(static fn (int $other): int => count($bundles[min($node, $other).'-'.max($node, $other)][2]), $around)]);
            $room[$node] = $radii[$node] / $this->getRadius($node, $around, $bundles, $places, $widest * $this->pitch * 0.65);
        }

        foreach ($places as $node => $place) {
            foreach ($places as $other => $point) {
                if ($node < $other) {
                    $part = $this->geometry->distance($place, $point) / ($parts[$node] * $radii[$node] + $parts[$other] * $radii[$other] + min($parts[$node], $parts[$other]) * self::GAP);

                    if ($part < 1) {
                        $parts[$node] *= $part;
                        $parts[$other] *= $part;
                    }
                }
            }
        }

        foreach ($bundles as $key => [$a, $b, $edges]) {
            $half = $this->getTrunkHalf(count($edges));

            foreach ($places as $node => $place) {
                // Вершину с размерами обходят по её прямоугольнику.
                if ($node === $a || $node === $b || isset($boxes[$node])) {
                    continue;
                }

                $density = min($bundles[$key][3], $parts[$a] * $room[$a], $parts[$b] * $room[$b]);
                $part = $this->geometry->distanceToSegment($place, $places[$a], $places[$b]) / ($parts[$node] * $radii[$node] + $density * $half);

                if ($part < 1) {
                    $parts[$node] *= $part;
                    $bundles[$key][3] = $density * $part;
                }
            }

            foreach ($boxes as $vertex => $box) {
                if ($vertex !== $a && $vertex !== $b) {
                    $bundles[$key][3] = min($bundles[$key][3], sqrt($this->geometry->getBoxGap($places[$a], $places[$b], $box)[0]) / $half);
                }
            }
        }

        foreach ($harness->hubs as $hub) {
            $near = [];

            foreach ($boxes as $vertex => $box) {
                $gap = sqrt($this->geometry->getBoxGap($places[$hub], $places[$hub], $box)[0]);

                if ($gap < $parts[$hub] * $radii[$hub]) {
                    $near[$hub][$vertex] = INF;
                }
            }

            while ($near !== [] && $parts[$hub] > self::THINNEST
                && $this->isUnderBox($harness, ...[...$this->press($bundles, $places, $radii, $parts, $room), $boxes, $near, 1.0])) {
                $parts[$hub] *= 0.9;
            }
        }

        [$bundles, , $radii] = $this->press($bundles, $places, $radii, $parts, $room);

        return [$bundles, $radii];
    }

    /**
     * Радиусы узлов и плотность трасс, если узлы ужались до своих долей.
     *
     * @param array<string, Bundle> $bundles
     * @param array<int, Point2D> $places
     * @param array<int, float> $radii
     * @param array<int, float> $parts
     * @param array<int, float> $room
     *
     * @return array{array<string, Bundle>, array<int, Point2D>, array<int, float>}
     */
    private function press(array $bundles, array $places, array $radii, array $parts, array $room): array
    {
        foreach ($bundles as $key => [$a, $b, , $density]) {
            $bundles[$key][3] = max(self::THINNEST / 2, min($density, $parts[$a] * $room[$a], $parts[$b] * $room[$b]));
        }

        foreach ($radii as $node => $radius) {
            $radii[$node] = $radius * max($parts[$node], self::THINNEST / 2);
        }

        return [$bundles, $places, $radii];
    }

    /**
     * Во сколько раз растянуть, чтобы провода не заходили под чужие вершины.
     *
     * Круг развилки бывает большим из-за острого угла между двумя трассами,
     * а провода занимают в нём лишь полосу. Поэтому прямоугольник сверяется
     * с самими дугами, а не с кругом.
     *
     * @param array<string, Bundle> $bundles
     * @param array<int, Point2D> $places
     * @param array<int, float> $radii
     * @param array<int, Box> $boxes
     */
    private function getBoxStretch(Harness $harness, array $bundles, array $places, array $radii, array $boxes, float $least): float
    {
        $result = $most = $least;
        $near = [];

        foreach ($boxes as $vertex => $box) {
            foreach ($bundles as [$a, $b, $edges]) {
                if ($vertex !== $a && $vertex !== $b) {
                    $result = max($result, $this->getTrunkHalf(count($edges)) / max(sqrt($this->geometry->getBoxGap($places[$a], $places[$b], $box)[0]), 1e-9));
                }
            }

            foreach ($harness->hubs as $hub) {
                $need = $radii[$hub] / max(sqrt($this->geometry->getBoxGap($places[$hub], $places[$hub], $box)[0]), 1e-9);

                if ($need > $least) {
                    $near[$hub][$vertex] = $need;
                    $most = max($most, $need);
                }
            }
        }

        while ($result < $most && $this->isUnderBox($harness, $bundles, $this->scale($places, $result), $radii, self::scaleBoxes($boxes, $result), $near, $result)) {
            $result = min($most, $result * 1.06);
        }

        return $result;
    }

    /**
     * @param array<string, Bundle> $bundles
     * @param array<int, Point2D> $places
     * @param array<int, float> $radii
     * @param array<int, Box> $boxes
     * @param array<int, array<int, float>> $near развилка => вершина => растяжка, при которой круг её уже не задевает
     */
    private function isUnderBox(Harness $harness, array $bundles, array $places, array $radii, array $boxes, array $near, float $stretch): bool
    {
        foreach ($harness->routes as $edge => $route) {
            for ($i = 1; $i < count($route) - 1; $i++) {
                $hub = $route[$i];
                $close = array_filter($near[$hub] ?? [], static fn (float $need): bool => $need > $stretch);

                if ($close === []) {
                    continue;
                }

                $from = $this->getGate($edge, $hub, $route[$i - 1], $bundles, $places, $radii);
                $arc = $this->getArc($places[$hub], $radii[$hub], $from, $this->getGate($edge, $hub, $route[$i + 1], $bundles, $places, $radii));

                foreach (array_keys($close) as $vertex) {
                    // Под своей вершиной проводу быть можно.
                    if (in_array($vertex, [$route[0], $route[count($route) - 1]], true)) {
                        continue;
                    }

                    foreach ($this->getPoints($from, $arc) as $point) {
                        if ($this->geometry->getBoxGap($point, $point, $boxes[$vertex])[0] < $this->wireWidth ** 2) {
                            return true;
                        }
                    }
                }
            }
        }

        return false;
    }

    /**
     * Точки вдоль куска провода.
     *
     * @return list<Point2D>
     */
    private function getPoints(Point2D $from, WirePiece $piece): array
    {
        $to = $piece->to;
        $length = $this->geometry->distance($from, $to);
        $radius = $piece->radius;
        // Насколько дуга выгнута в сторону от хорды.
        $bow = $radius === null || $length <= 0.0 ? 0.0 : $radius - sqrt(max(0.0, $radius ** 2 - $length ** 2 / 4));
        $side = $piece->clockwise ? 1 : -1;
        $along = $this->getDirection($from, $to);
        $result = [];

        for ($i = 0; $i <= 12; $i++) {
            $part = $i / 12;
            // Парабола вместо дуги: дуги развилок не длиннее четверти круга.
            $result[] = self::shift($from, $along, $length * $part, -$side * $bow * 4 * $part * (1 - $part));
        }

        return $result;
    }

    /**
     * @param non-empty-list<int> $route
     * @param array<string, Bundle> $bundles
     * @param array<int, Point2D> $places
     * @param array<int, float> $radii
     *
     * @return list<WirePiece>
     */
    private function getWire(string $edge, array $route, array $bundles, array $places, array $radii): array
    {
        $result = [];
        $previous = null;

        for ($i = 1; $i < count($route); $i++) {
            [$a, $b] = [$route[$i - 1], $route[$i]];
            $from = $this->getGate($edge, $a, $b, $bundles, $places, $radii);
            $to = $this->getGate($edge, $b, $a, $bundles, $places, $radii);
            // От вершины провода расходятся веером, в развилке — дугой.
            $result[] = $previous === null ? new WirePiece($from) : $this->getArc($places[$a], $radii[$a], $previous, $from);
            $result[] = new WirePiece($to);
            $previous = $to;
        }

        $result[] = new WirePiece($places[$route[count($route) - 1]]);

        return $result;
    }

    /**
     * Где провод выходит из круга узла в трассу к соседу.
     *
     * @param array<string, Bundle> $bundles
     * @param array<int, Point2D> $places
     * @param array<int, float> $radii
     */
    private function getGate(string $edge, int $node, int $other, array $bundles, array $places, array $radii): Point2D
    {
        $offset = $this->getOffset($edge, $node, $other, $bundles);

        return self::shift(
            $places[$node],
            $this->getDirection($places[$node], $places[$other]),
            sqrt($radii[$node] ** 2 - $offset ** 2),
            $offset,
        );
    }

    /**
     * Мостики: где провод проходит поверх другого. Сверху тот, что рисуется
     * позже.
     *
     * Дуги развилки — прямые Лобачевского, а в модели Клейна это просто
     * хорды с теми же концами: пересечение хорд сразу даёт пересечение дуг.
     *
     * @param array<string, Bundle> $bundles
     * @param array<int, Point2D> $places
     * @param array<int, float> $radii
     *
     * @return array<string, list<array{Point2D, Point2D}>>
     */
    private function getBridges(Harness $harness, array $bundles, array $places, array $radii): array
    {
        $arcs = [];
        $result = [];

        foreach ($harness->routes as $edge => $route) {
            for ($i = 1; $i < count($route) - 1; $i++) {
                $node = $route[$i];
                $arc = array_map(function (int $other) use ($edge, $node, $bundles, $places, $radii): Point2D {
                    $gate = $this->getGate($edge, $node, $other, $bundles, $places, $radii);

                    return new Point2D(($gate->x - $places[$node]->x) / $radii[$node], ($gate->y - $places[$node]->y) / $radii[$node]);
                }, [$route[$i - 1], $route[$i + 1]]);

                foreach ($arcs[$node] ?? [] as $lower) {
                    $bridge = $this->getBridge($arc, $lower, $radii[$node]);

                    if ($bridge !== null) {
                        $result[$edge][] = array_map(static fn (Point2D $point): Point2D => new Point2D(
                            $places[$node]->x + $point->x * $radii[$node],
                            $places[$node]->y + $point->y * $radii[$node],
                        ), $bridge);
                    }
                }

                $arcs[$node][] = $arc;
            }
        }

        return $result;
    }

    /**
     * @param array{Point2D, Point2D} $upper концы на круге радиуса 1
     * @param array{Point2D, Point2D} $lower
     *
     * @return array{Point2D, Point2D}|null
     */
    private function getBridge(array $upper, array $lower, float $radius): ?array
    {
        [[$a, $b], [$c, $d]] = [$upper, $lower];
        $u = new Point2D($b->x - $a->x, $b->y - $a->y);
        $v = new Point2D($d->x - $c->x, $d->y - $c->y);
        $w = new Point2D($c->x - $a->x, $c->y - $a->y);
        $cross = $u->x * $v->y - $u->y * $v->x;

        if (abs($cross) < 1e-12) {
            return null;
        }

        $s = ($w->x * $v->y - $w->y * $v->x) / $cross;
        $t = ($w->x * $u->y - $w->y * $u->x) / $cross;

        if ($s <= 0 || $s >= 1 || $t <= 0 || $t >= 1) {
            return null;
        }

        [$x, $y] = [$a->x + $s * $u->x, $a->y + $s * $u->y];
        // Из модели Клейна в модель Пуанкаре.
        $scale = 1 + sqrt(max(0.0, 1 - $x ** 2 - $y ** 2));
        $point = new Point2D($x / $scale, $y / $scale);
        $along = $this->getTangent($a, $b, $point);
        $other = $this->getTangent($c, $d, $point);
        // Чем острее угол, тем дольше провода идут друг по другу.
        $sine = max(abs($along->x * $other->y - $along->y * $other->x), 0.3);
        $half = 1.8 * $this->wireWidth / $sine / $radius;

        return [self::shift($point, $along, -$half, 0.0), self::shift($point, $along, $half, 0.0)];
    }

    /**
     * Куда идёт дуга между точками единичного круга в этой своей точке.
     */
    private function getTangent(Point2D $a, Point2D $b, Point2D $point): Point2D
    {
        $scale = 1 + $a->x * $b->x + $a->y * $b->y;

        if ($scale < 1e-6) {
            return $this->getDirection($a, $b);
        }

        $center = new Point2D(($a->x + $b->x) / $scale, ($a->y + $b->y) / $scale);
        $radial = $this->getDirection($center, $point);

        return new Point2D(-$radial->y, $radial->x);
    }

    /**
     * Дуга от одной точки круга до другой, перпендикулярная ему в обеих.
     */
    private function getArc(Point2D $center, float $radius, Point2D $from, Point2D $to): WirePiece
    {
        [$ax, $ay] = [($from->x - $center->x) / $radius, ($from->y - $center->y) / $radius];
        [$bx, $by] = [($to->x - $center->x) / $radius, ($to->y - $center->y) / $radius];
        $scale = 1 + $ax * $bx + $ay * $by;

        // Концы напротив друг друга: дуга — диаметр.
        if ($scale < 1e-6) {
            return new WirePiece($to);
        }

        $squared = (($ax + $bx) ** 2 + ($ay + $by) ** 2) / $scale ** 2 - 1;

        return new WirePiece($to, sqrt(max($squared, 0.0)) * $radius, $ax * $by - $ay * $bx < 0);
    }

    /**
     * Насколько провод сдвинут вправо от середины трассы, если идти
     * от `$from` к `$to`.
     *
     * @param array<string, Bundle> $bundles
     */
    private function getOffset(string $edge, int $from, int $to, array $bundles): float
    {
        [, , $edges, $density] = $bundles[min($from, $to).'-'.max($from, $to)];
        $offset = ((int) array_search($edge, $edges, true) - (count($edges) - 1) / 2) * $this->pitch * $density;

        return $from < $to ? $offset : -$offset;
    }

    /**
     * @param array<string, Bundle> $bundles
     * @param array<int, Point2D> $places
     * @param array<int, float> $radii
     * @param array<int, Box> $boxes
     *
     * @return list<array{Point2D, Point2D}>
     */
    private function getTies(array $bundles, array $places, array $radii, array $boxes): array
    {
        $result = [];

        foreach ($bundles as [$a, $b, $edges, $density]) {
            $along = $this->getDirection($places[$a], $places[$b]);
            // Под самой вершиной стяжки не видно.
            $start = max($radii[$a], $this->getExit($places[$a], $along, $boxes[$a] ?? null));
            $end = max($radii[$b], $this->getExit($places[$b], $this->getDirection($places[$b], $places[$a]), $boxes[$b] ?? null));
            $free = $this->geometry->distance($places[$a], $places[$b]) - $start - $end;

            if (count($edges) < 2 || $free < 10) {
                continue;
            }

            $half = count($edges) * $this->pitch * $density / 2 + 1.6;
            $count = max(1, (int) round($free / 75));

            for ($i = 0; $i < $count; $i++) {
                $distance = $start + $free * ($i + 0.5) / $count;
                $result[] = [self::shift($places[$a], $along, $distance, -$half), self::shift($places[$a], $along, $distance, $half)];
            }
        }

        return $result;
    }

    /**
     * @param array<int, Point2D> $places
     *
     * @return array<int, Point2D>
     */
    private function scale(array $places, float $factor): array
    {
        return array_map(static fn (Point2D $point): Point2D => new Point2D($point->x * $factor, $point->y * $factor), $places);
    }

    /**
     * @param array<int, Box> $boxes
     *
     * @return array<int, Box>
     */
    private static function scaleBoxes(array $boxes, float $factor): array
    {
        return array_map(static fn (array $box): array => [$box[0] * $factor, $box[1] * $factor, $box[2] * $factor, $box[3] * $factor], $boxes);
    }

    /**
     * Сколько идти из вершины до края её прямоугольника.
     *
     * @param Box|null $box
     */
    private function getExit(Point2D $from, Point2D $along, ?array $box): float
    {
        if ($box === null) {
            return 0.0;
        }

        [$left, $top, $right, $bottom] = $box;

        return min(
            max(($left - $from->x) / ($along->x ?: 1e-300), ($right - $from->x) / ($along->x ?: 1e-300)),
            max(($top - $from->y) / ($along->y ?: 1e-300), ($bottom - $from->y) / ($along->y ?: 1e-300)),
        );
    }

    private function getDirection(Point2D $from, Point2D $to): Point2D
    {
        $length = max($this->geometry->distance($from, $to), 1e-12);

        return new Point2D(($to->x - $from->x) / $length, ($to->y - $from->y) / $length);
    }

    private static function shift(Point2D $from, Point2D $along, float $forward, float $right): Point2D
    {
        return new Point2D($from->x + $along->x * $forward - $along->y * $right, $from->y + $along->y * $forward + $along->x * $right);
    }

    private function getAngle(Point2D $from, Point2D $to): float
    {
        return atan2($to->y - $from->y, $to->x - $from->x);
    }

    /**
     * Угол от 0 до оборота.
     */
    private static function normalize(float $angle): float
    {
        return fmod(fmod($angle, 2 * M_PI) + 2 * M_PI, 2 * M_PI);
    }
}
