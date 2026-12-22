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
 * концах. В развилке каждый провод — дуга, перпендикулярная её кругу. Это
 * прямые Лобачевского в круге: если концы двух дуг не чередуются, дуги не
 * пересекаются. А чередоваться концам не даёт порядок проводов, поэтому
 * пересечений нет по построению, а не по проверке.
 */
final readonly class HarnessGeometryService
{
    /** Просвет между развилками, чужими трассами и вершинами. */
    private const float GAP = 4.0;

    /**
     * @param float $spacing длина средней трассы
     * @param float $pitch шаг проводов в трассе
     * @param float $vertexRadius радиус вершины
     */
    public function __construct(
        private GeometryService $geometry,
        private float $spacing = 95.0,
        private float $pitch = 3.4,
        private float $vertexRadius = 13.0,
    ) {
    }

    /**
     * @param array<int, Point2D> $places места узлов каркаса, масштаб любой
     */
    public function draw(Harness $harness, array $places): HarnessDrawing
    {
        $bundles = $this->getBundles($harness, $places);
        $isHub = array_flip($harness->hubs);
        $places = $this->scale($places, $this->getUnit($bundles, $places));
        $radii = [];

        foreach ($harness->rotation as $node => $around) {
            $radii[$node] = $this->getRadius($node, $around, $bundles, $places, isset($isHub[$node]));
        }

        // Не хватает места — растягивается весь рисунок, форма та же.
        $places = $this->scale($places, $this->getStretch($bundles, $places, $radii));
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
            $this->getTies($bundles, $places, $radii),
            array_values(array_map(static fn (array $bundle): array => $bundle[2], $bundles)),
            $trench,
            $wire,
        );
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
     * @return array<string, array{int, int, list<string>}>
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

        return $result;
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
     * @param array<string, array{int, int, list<string>}> $bundles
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
     * @param array<string, array{int, int, list<string>}> $bundles
     * @param array<int, Point2D> $places
     */
    private function getRadius(int $node, array $around, array $bundles, array $places, bool $isHub): float
    {
        $trunks = [];

        foreach ($around as $other) {
            $width = count($bundles[min($node, $other).'-'.max($node, $other)][2]);
            $trunks[] = [$this->getAngle($places[$node], $places[$other]), $width];
        }

        usort($trunks, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $widest = max([1, ...array_column($trunks, 1)]) * $this->pitch;
        $radius = $isHub ? $widest * 1.3 + $this->vertexRadius : max($this->vertexRadius, $widest * 0.65);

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
     * Во сколько раз растянуть, чтобы круги узлов не задевали ни друг друга,
     * ни чужие трассы.
     *
     * @param array<string, array{int, int, list<string>}> $bundles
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
                    $need = $radii[$node] + count($edges) * $this->pitch / 2 + self::GAP;
                    $result = max($result, $need / max($this->geometry->distanceToSegment($place, $places[$a], $places[$b]), 1e-9));
                }
            }
        }

        return $result;
    }

    /**
     * @param non-empty-list<int> $route
     * @param array<string, array{int, int, list<string>}> $bundles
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
            $offset = $this->getOffset($edge, $a, $b, $bundles);
            $along = $this->getDirection($places[$a], $places[$b]);
            $from = self::shift($places[$a], $along, sqrt($radii[$a] ** 2 - $offset ** 2), $offset);
            $to = self::shift($places[$b], $along, -sqrt($radii[$b] ** 2 - $offset ** 2), $offset);
            // От вершины провода расходятся веером, в развилке — дугой.
            $result[] = $previous === null ? new WirePiece($from) : $this->getArc($places[$a], $radii[$a], $previous, $from);
            $result[] = new WirePiece($to);
            $previous = $to;
        }

        $result[] = new WirePiece($places[$route[count($route) - 1]]);

        return $result;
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
     * @param array<string, array{int, int, list<string>}> $bundles
     */
    private function getOffset(string $edge, int $from, int $to, array $bundles): float
    {
        $edges = $bundles[min($from, $to).'-'.max($from, $to)][2];
        $offset = ((int) array_search($edge, $edges, true) - (count($edges) - 1) / 2) * $this->pitch;

        return $from < $to ? $offset : -$offset;
    }

    /**
     * @param array<string, array{int, int, list<string>}> $bundles
     * @param array<int, Point2D> $places
     * @param array<int, float> $radii
     *
     * @return list<array{Point2D, Point2D}>
     */
    private function getTies(array $bundles, array $places, array $radii): array
    {
        $result = [];

        foreach ($bundles as [$a, $b, $edges]) {
            $free = $this->geometry->distance($places[$a], $places[$b]) - $radii[$a] - $radii[$b];

            if (count($edges) < 2 || $free < 10) {
                continue;
            }

            $along = $this->getDirection($places[$a], $places[$b]);
            $half = count($edges) * $this->pitch / 2 + 1.6;
            $count = max(1, (int) round($free / 75));

            for ($i = 0; $i < $count; $i++) {
                $distance = $radii[$a] + $free * ($i + 0.5) / $count;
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
