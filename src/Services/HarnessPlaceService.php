<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\Aggregates\WireNet;
use EugeneErg\Graphs\ValueObjects\Harness\Harness;
use EugeneErg\Graphs\ValueObjects\Point2D;

/**
 * Каркас жгута между вершинами, которые уже стоят.
 *
 * Плоскость между вершинами режется на треугольники (Делоне), и трасса может
 * идти от треугольника к соседнему через их общую сторону: так она обходит
 * чужие вершины, где бы те ни стояли. Провода прокладываются по этой сети
 * (`WireNet`), лишние трассы убираются, а развилки потом сдвигаются туда,
 * где трассы короче, — не задевая ничего по дороге. Вершины не двигаются.
 *
 * Провода пересекаются, но только в развилках.
 */
final readonly class HarnessPlaceService
{
    /** Насколько рамка вокруг вершин шире их самих. */
    private const float MARGIN = 0.35;

    /** Степень гладкого минимума просветов, как в `TutteWeightsRelaxation`. */
    private const float POWER = 8.0;

    private const int ROUNDS = 6;

    public function __construct(
        private TriangulationService $triangulation,
        private MinimizerService $minimizer,
        private MotionService $motion,
        private GeometryService $geometry,
        private HarnessGeometryService $harness,
    ) {
    }

    /**
     * @param array<int, array<int, true>> $connections
     * @param array<int, Point2D> $places
     *
     * @return array{Harness, array<int, Point2D>} каркас и места его узлов
     */
    public function create(array $connections, array $places, float $force): array
    {
        [$links, $points] = $this->getNetwork($places);
        $net = new WireNet($links, array_fill_keys(array_keys($places), true), $force);
        $wires = [];

        foreach ($connections as $a => $others) {
            foreach (array_keys($others) as $b) {
                if ($a < $b) {
                    $wires[$a.'-'.$b] = [$a, $b, $this->geometry->distance($places[$a], $places[$b])];
                }
            }
        }

        // Длинные первыми: они и станут стволами, а короткие к ним примкнут.
        uasort($wires, static fn (array $x, array $y): int => $y[2] <=> $x[2]);

        foreach ($wires as $wire => [$a, $b]) {
            $net->lay($wire, $a, $b);
        }

        $net->reroute();
        $net->thin();
        /** @var array<string, non-empty-list<int>> $routes */
        $routes = $net->routes();

        for ($round = 0; $round < self::ROUNDS; $round++) {
            $before = $routes;
            [$routes, $points] = $this->straighten($routes, $points, $places);
            $points = $this->move($routes, $points, $places, $force);
            [$routes, $points] = $this->contract($routes, $points, $places, $force);
            // Развилки переехали, длины другие: какая-то трасса могла
            // стать лишней.
            $routes = $this->thin($routes, $points, $places, $force);

            if ($routes === $before) {
                break;
            }
        }

        ksort($routes);

        return [$this->toHarness($routes, $points, $places), $points];
    }

    /**
     * Сеть возможных трасс: середины треугольников, связанные через
     * середины общих сторон, и вершины, связанные с серединами своих
     * треугольников.
     *
     * @param array<int, Point2D> $places
     *
     * @return array{array<int, array<int, float>>, array<int, Point2D>}
     */
    private function getNetwork(array $places): array
    {
        $xs = array_map(static fn (Point2D $place): float => $place->x, array_values($places)) ?: [0.0];
        $ys = array_map(static fn (Point2D $place): float => $place->y, array_values($places)) ?: [0.0];
        $margin = self::MARGIN * max(max($xs) - min($xs), max($ys) - min($ys), 1e-9);
        [$x0, $y0, $x1, $y1] = [min($xs) - $margin, min($ys) - $margin, max($xs) + $margin, max($ys) + $margin];
        $next = max([0, ...array_keys($places)]) + 1;
        $corners = [$next, $next + 1, $next + 2, $next + 3];
        $all = $places + array_combine($corners, [new Point2D($x0, $y0), new Point2D($x1, $y0), new Point2D($x1, $y1), new Point2D($x0, $y1)]);
        $next += 4;
        $points = $places;
        $links = [];
        $sides = [];
        $link = function (int $a, int $b) use (&$links, &$points): void {
            $links[$a][$b] = $links[$b][$a] = $this->geometry->distance($points[$a], $points[$b]);
        };

        foreach ($this->triangulation->triangulate($all, $corners) as $triangle) {
            $hub = $next++;
            $points[$hub] = $this->geometry->averagePoint(array_map(static fn (int $vertex): Point2D => $all[$vertex], $triangle));

            foreach ($triangle as $index => $a) {
                $b = $triangle[($index + 1) % 3];

                if (isset($places[$a])) {
                    $link($a, $hub);
                }

                $side = min($a, $b).'-'.max($a, $b);

                if (! isset($sides[$side])) {
                    $sides[$side] = $next++;
                    $points[$sides[$side]] = $this->geometry->averagePoint([$all[$a], $all[$b]]);

                    // По самой стороне провод идёт прямо.
                    if (isset($places[$a], $places[$b])) {
                        $link($a, $sides[$side]);
                        $link($b, $sides[$side]);
                    }
                }

                $link($hub, $sides[$side]);
            }
        }

        return [$links, $points];
    }

    /**
     * Узел на два конца — просто изгиб. Он убирается, если в треугольнике,
     * который он срезает, ничего не стоит: тогда новая прямая ничего
     * не заденет.
     *
     * @param array<string, non-empty-list<int>> $routes
     * @param array<int, Point2D> $points
     * @param array<int, Point2D> $places
     *
     * @return array{array<string, non-empty-list<int>>, array<int, Point2D>}
     */
    private function straighten(array $routes, array $points, array $places): array
    {
        do {
            $changed = false;
            $around = $this->getAround($routes);
            $points = array_intersect_key($points, $places + $around);

            foreach ($around as $node => $others) {
                if (isset($places[$node]) || count($others) !== 2) {
                    continue;
                }

                [$a, $b] = array_keys($others);

                if (isset($around[$a][$b]) || ! $this->isEmpty($points, $a, $node, $b)) {
                    continue;
                }

                $routes = array_map(
                    static fn (array $route): array => array_values(array_filter($route, static fn (int $other): bool => $other !== $node)) ?: $route,
                    $routes,
                );
                $changed = true;

                break;
            }
        } while ($changed);

        return [$routes, $points];
    }

    /**
     * @param array<int, Point2D> $points
     */
    private function isEmpty(array $points, int $a, int $b, int $c): bool
    {
        $size = max($this->geometry->distance($points[$a], $points[$c]), 1e-300);
        $turn = static fn (Point2D $p, Point2D $q, Point2D $r): float => ($q->x - $p->x) * ($r->y - $p->y) - ($q->y - $p->y) * ($r->x - $p->x);

        foreach ($points as $node => $point) {
            if (in_array($node, [$a, $b, $c], true)) {
                continue;
            }

            $signs = [
                $turn($points[$a], $points[$b], $point),
                $turn($points[$b], $points[$c], $point),
                $turn($points[$c], $points[$a], $point),
            ];

            // Точка на самой прямой мешает так же, как точка внутри.
            if (min($signs) >= -1e-9 * $size ** 2 || max($signs) <= 1e-9 * $size ** 2) {
                return false;
            }

            if ($this->geometry->distanceToSegment($point, $points[$a], $points[$c]) < 1e-6 * $size) {
                return false;
            }
        }

        return true;
    }

    /**
     * Сдвинуть развилки: трассы короче, просветы не уже, чем нужно
     * проводам. Масштаб рисунка подберётся сам, поэтому важно только
     * отношение длины к самому тесному месту.
     *
     * @param array<string, non-empty-list<int>> $routes
     * @param array<int, Point2D> $points
     * @param array<int, Point2D> $places
     *
     * @return array<int, Point2D>
     */
    private function move(array $routes, array $points, array $places, float $force): array
    {
        $free = array_values(array_diff(array_keys($points), array_keys($places)));

        if ($free === []) {
            return $points;
        }

        $trunks = $this->getTrunks($routes);
        $needs = $this->getNeeds($trunks, $points, $places);
        $lines = array_map(static fn (array $trunk): array => [$trunk[0], $trunk[1]], $trunks);
        $size = max($this->getSize($points), 1e-300);

        // Запрещённое — то, до чего не доехать, ничего не задев; считается
        // от начала круга, поэтому круги повторяются.
        for ($round = 0; $round < 3; $round++) {
            $start = $points;
            $moved = $this->minimizer->minimize(
                function (array $values) use ($start, $free, $trunks, $needs, $lines, $force, $size): array {
                    $next = $start;

                    foreach ($free as $index => $node) {
                        $next[$node] = new Point2D($values[2 * $index] * $size, $values[2 * $index + 1] * $size);
                    }

                    if (! $this->motion->isTransitionPlanar($start, $next, $lines)) {
                        return [INF, null];
                    }

                    [$value, $pull] = $this->getCost($next, $trunks, $needs, $force);
                    $gradient = [];

                    foreach ($free as $node) {
                        array_push($gradient, $pull[$node][0] * $size, $pull[$node][1] * $size);
                    }

                    return [$value, $gradient];
                },
                array_merge(...array_map(static fn (int $node): array => [$start[$node]->x / $size, $start[$node]->y / $size], $free)),
                1e-5,
                150,
            );

            foreach ($free as $index => $node) {
                $points[$node] = new Point2D($moved[2 * $index] * $size, $moved[2 * $index + 1] * $size);
            }
        }

        return $points;
    }

    /**
     * Слить соседние развилки, если вместе они дешевле: короткая трасса
     * между двумя кругами развилок требует больше места, чем один круг.
     *
     * @param array<string, non-empty-list<int>> $routes
     * @param array<int, Point2D> $points
     * @param array<int, Point2D> $places
     *
     * @return array{array<string, non-empty-list<int>>, array<int, Point2D>}
     */
    private function contract(array $routes, array $points, array $places, float $force): array
    {
        do {
            $changed = false;
            $trunks = $this->getTrunks($routes);
            $lines = array_map(static fn (array $trunk): array => [$trunk[0], $trunk[1]], $trunks);
            [$value] = $this->getCost($points, $trunks, $this->getNeeds($trunks, $points, $places), $force);
            usort($lines, fn (array $x, array $y): int => $this->geometry->distance($points[$x[0]], $points[$x[1]])
                <=> $this->geometry->distance($points[$y[0]], $points[$y[1]]));

            foreach ($lines as [$a, $b]) {
                if (isset($places[$a]) || isset($places[$b])) {
                    continue;
                }

                foreach ([$points[$a], $this->geometry->averagePoint([$points[$a], $points[$b]]), $points[$b]] as $target) {
                    // Почти в одну точку: ребро между ними ещё есть.
                    $near = fn (Point2D $from): Point2D => new Point2D(
                        $target->x + ($from->x - $target->x) * 1e-3,
                        $target->y + ($from->y - $target->y) * 1e-3,
                    );

                    if (! $this->motion->isTransitionPlanar($points, [$a => $near($points[$a]), $b => $near($points[$b])] + $points, $lines)) {
                        continue;
                    }

                    $nextRoutes = array_map(fn (array $route): array => $this->cutLoops(
                        array_map(static fn (int $node): int => $node === $a ? $b : $node, $route),
                    ), $routes);
                    $nextPoints = [$b => $target] + $points;
                    unset($nextPoints[$a]);
                    $nextTrunks = $this->getTrunks($nextRoutes);
                    $nextPoints = array_intersect_key($nextPoints, $places + $this->getAround($nextRoutes));
                    [$next] = $this->getCost($nextPoints, $nextTrunks, $this->getNeeds($nextTrunks, $nextPoints, $places), $force);

                    if ($next < $value - 1e-6) {
                        [$routes, $points, $changed] = [$nextRoutes, $nextPoints, true];

                        break 2;
                    }
                }
            }
        } while ($changed);

        return [$routes, $points];
    }

    /**
     * @param array<string, non-empty-list<int>> $routes
     * @param array<int, Point2D> $points
     * @param array<int, Point2D> $places
     *
     * @return array<string, non-empty-list<int>>
     */
    private function thin(array $routes, array $points, array $places, float $force): array
    {
        $links = [];

        foreach ($this->getTrunks($routes) as [$a, $b]) {
            $links[$a][$b] = $links[$b][$a] = $this->geometry->distance($points[$a], $points[$b]);
        }

        $net = new WireNet($links, array_fill_keys(array_keys($places), true), $force);

        foreach ($routes as $wire => $route) {
            $net->put($wire, $route);
        }

        $net->reroute();
        $net->thin();
        /** @var array<string, non-empty-list<int>> $result */
        $result = $net->routes();

        return $result;
    }

    /**
     * Логарифм длины трасс, измеренной в просветах, и его градиент —
     * та же цель, что у проводки без заданных мест
     * (`TutteWeightsRelaxation::relaxWires`), только просвет каждому нужен
     * свой: толстым больше.
     *
     * @param array<int, Point2D> $points
     * @param list<array{int, int, int}> $trunks
     * @param array{array<int, float>, list<float>} $needs радиусы узлов и полуширины трасс
     *
     * @return array{float, array<int, array{float, float}>}
     */
    private function getCost(array $points, array $trunks, array $needs, float $force): array
    {
        [$radii, $halves] = $needs;
        $nodes = array_keys($points);
        $pull = array_fill_keys($nodes, [0.0, 0.0]);
        $length = 0.0;

        foreach ($trunks as [$a, $b, $width]) {
            $length += ($force + (1 - $force) * $width) * $this->geometry->distance($points[$a], $points[$b]);
        }

        $length = max($length, 1e-300);

        foreach ($trunks as [$a, $b, $width]) {
            $distance = max($this->geometry->distance($points[$a], $points[$b]), 1e-300);
            $weight = ($force + (1 - $force) * $width) / ($length * $distance);
            [$dx, $dy] = [$weight * ($points[$a]->x - $points[$b]->x), $weight * ($points[$a]->y - $points[$b]->y)];
            $pull[$a] = [$pull[$a][0] + $dx, $pull[$a][1] + $dy];
            $pull[$b] = [$pull[$b][0] - $dx, $pull[$b][1] - $dy];
        }

        // Тесные места: [узел, конец, конец, место на трассе, dx, dy, квадрат, теснота].
        $tight = [];
        $most = 0.0;

        foreach ($nodes as $index => $a) {
            foreach (array_slice($nodes, $index + 1) as $b) {
                [$dx, $dy] = [$points[$a]->x - $points[$b]->x, $points[$a]->y - $points[$b]->y];
                $square = max($dx * $dx + $dy * $dy, 1e-300);
                $ratio = ($radii[$a] + $radii[$b]) ** 2 / $square;
                $most = max($most, $ratio);
                $tight[] = [$a, $b, $b, 0.0, $dx, $dy, $square, $ratio];
            }
        }

        foreach ($trunks as $number => [$a, $b]) {
            [$ex, $ey] = [$points[$b]->x - $points[$a]->x, $points[$b]->y - $points[$a]->y];
            $along = max($ex * $ex + $ey * $ey, 1e-300);

            foreach ($nodes as $node) {
                if ($node === $a || $node === $b) {
                    continue;
                }

                [$dx, $dy] = [$points[$node]->x - $points[$a]->x, $points[$node]->y - $points[$a]->y];
                $place = min(1.0, max(0.0, ($dx * $ex + $dy * $ey) / $along));
                [$dx, $dy] = [$dx - $place * $ex, $dy - $place * $ey];
                $square = max($dx * $dx + $dy * $dy, 1e-300);
                $ratio = ($radii[$node] + $halves[$number]) ** 2 / $square;
                $most = max($most, $ratio);
                $tight[] = [$node, $a, $b, $place, $dx, $dy, $square, $ratio];
            }
        }

        if ($most <= 0.0) {
            return [log($length), $pull];
        }

        $half = self::POWER / 2;
        $sum = 0.0;

        foreach ($tight as [, , , , , , , $ratio]) {
            $sum += ($ratio / $most) ** $half;
        }

        foreach ($tight as [$node, $a, $b, $place, $dx, $dy, $square, $ratio]) {
            $weight = -($ratio / $most) ** $half / ($sum * $square);
            [$gx, $gy] = [$weight * $dx, $weight * $dy];
            $pull[$node] = [$pull[$node][0] + $gx, $pull[$node][1] + $gy];
            $pull[$a] = [$pull[$a][0] - (1 - $place) * $gx, $pull[$a][1] - (1 - $place) * $gy];
            $pull[$b] = [$pull[$b][0] - $place * $gx, $pull[$b][1] - $place * $gy];
        }

        return [log($length) + log($most) / 2 + log($sum) / self::POWER, $pull];
    }

    /**
     * Сколько места нужно узлам и трассам.
     *
     * @param list<array{int, int, int}> $trunks
     * @param array<int, Point2D> $points
     * @param array<int, Point2D> $places
     *
     * @return array{array<int, float>, list<float>}
     */
    private function getNeeds(array $trunks, array $points, array $places): array
    {
        $widest = array_fill_keys(array_keys($points), 1);

        foreach ($trunks as [$a, $b, $width]) {
            $widest[$a] = max($widest[$a], $width);
            $widest[$b] = max($widest[$b], $width);
        }

        $radii = [];

        foreach ($widest as $node => $width) {
            $radii[$node] = $this->harness->getNodeRadius($width, ! isset($places[$node]));
        }

        return [$radii, array_map(fn (array $trunk): float => $this->harness->getTrunkHalf($trunk[2]), $trunks)];
    }

    /**
     * @param array<string, non-empty-list<int>> $routes
     *
     * @return list<array{int, int, int}> концы и число проводов
     */
    private function getTrunks(array $routes): array
    {
        $result = [];

        foreach ($routes as $route) {
            for ($i = 1; $i < count($route); $i++) {
                [$a, $b] = [min($route[$i - 1], $route[$i]), max($route[$i - 1], $route[$i])];
                $result[$a.'-'.$b] = [$a, $b, ($result[$a.'-'.$b][2] ?? 0) + 1];
            }
        }

        return array_values($result);
    }

    /**
     * @param array<string, non-empty-list<int>> $routes
     *
     * @return array<int, array<int, true>>
     */
    private function getAround(array $routes): array
    {
        $result = [];

        foreach ($this->getTrunks($routes) as [$a, $b]) {
            $result[$a][$b] = true;
            $result[$b][$a] = true;
        }

        return $result;
    }

    /**
     * @param non-empty-list<int> $route
     *
     * @return non-empty-list<int>
     */
    private function cutLoops(array $route): array
    {
        $result = [$route[0]];

        foreach (array_slice($route, 1) as $node) {
            $place = array_search($node, $result, true);
            $result = [$result[0], ...array_slice($result, 1, $place === false ? null : $place)];

            if ($place === false) {
                $result[] = $node;
            }
        }

        return $result;
    }

    /**
     * @param array<int, Point2D> $points
     */
    private function getSize(array $points): float
    {
        $xs = array_map(static fn (Point2D $point): float => $point->x, array_values($points)) ?: [0.0];
        $ys = array_map(static fn (Point2D $point): float => $point->y, array_values($points)) ?: [0.0];

        return max(max($xs) - min($xs), max($ys) - min($ys));
    }

    /**
     * @param array<string, non-empty-list<int>> $routes
     * @param array<int, Point2D> $points
     * @param array<int, Point2D> $places
     */
    private function toHarness(array $routes, array $points, array $places): Harness
    {
        $rotation = array_fill_keys(array_keys($points), []);

        foreach ($this->getAround($routes) as $node => $others) {
            $angles = [];

            foreach (array_keys($others) as $other) {
                // Против часовой стрелки на картинке, где ось y вниз.
                $angles[$other] = -atan2($points[$other]->y - $points[$node]->y, $points[$other]->x - $points[$node]->x);
            }

            asort($angles);
            $rotation[$node] = array_keys($angles);
        }

        $first = array_key_first(array_filter($rotation)) ?? 0;

        return new Harness(
            $rotation,
            $routes,
            array_values(array_diff(array_keys($points), array_keys($places))),
            [$first, $rotation[$first][0] ?? $first],
        );
    }
}
