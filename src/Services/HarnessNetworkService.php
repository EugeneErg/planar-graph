<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\ValueObjects\Point2D;

/**
 * Сеть возможных трасс между вершинами, которые уже стоят.
 *
 * Плоскость режется на треугольники, и трасса может идти от треугольника
 * к соседнему через середину их общей стороны: так она обходит чужие
 * вершины, где бы те ни стояли. Вершина с размерами — дыра в сети: её
 * стороны — обязательные стороны треугольников, а внутрь входят только
 * свои провода, через середины кусков её края.
 *
 * Прежние трассы тоже становятся обязательными сторонами, поэтому новый
 * провод может примкнуть к любой из них или пересечь её — в развилке.
 *
 * @phpstan-import-type Box from GeometryService
 */
final readonly class HarnessNetworkService
{
    /** Насколько рамка вокруг вершин шире их самих. */
    private const float MARGIN = 0.35;

    /** Ближе этой доли размера рисунка точки считаются одной. */
    private const float SAME = 1e-7;

    public function __construct(private TriangulationService $triangulation, private GeometryService $geometry)
    {
    }

    /**
     * @param array<int, Point2D> $places
     * @param array<int, Box> $boxes прямоугольники вершин: лево, верх, право, низ; между собой не касаются
     * @param array<int, Point2D> $hubs развилки прежнего каркаса
     * @param list<array{int, int}> $trunks прежние трассы; не пересекаются, чужих прямоугольников не задевают
     *
     * @return array{array<int, array<int, float>>, array<int, Point2D>, array<string, list<int>>}
     *     связи с длинами, места узлов и прежняя трасса «a-b» => узлы сети между её концами
     */
    public function create(array $places, array $boxes = [], array $hubs = [], array $trunks = []): array
    {
        [$x0, $y0, $x1, $y1] = $this->getFrame($places, $boxes, $hubs);
        $next = max([0, ...array_keys($places), ...array_keys($hubs)]) + 1;
        $corners = [$next, $next + 1, $next + 2, $next + 3];
        $next += 4;
        $points = $places + $hubs;
        $known = array_diff_key($places, $boxes) + $hubs;
        $all = $known + array_combine($corners, [new Point2D($x0, $y0), new Point2D($x1, $y0), new Point2D($x1, $y1), new Point2D($x0, $y1)]);
        [$rims, $doors] = $this->getRims($places, $boxes, $hubs, $trunks, self::SAME * ($x1 - $x0));
        $inside = [];
        $segments = [];
        $ports = [];

        foreach ($rims as $vertex => $rim) {
            $numbers = [];

            foreach ($rim as $index => $point) {
                $numbers[$index] = $next;
                $all[$next] = $point;
                $inside[$next++] = $vertex;
            }

            foreach ($numbers as $index => $number) {
                $segments[] = [$number, $numbers[($index + 1) % count($numbers)]];
            }

            foreach ($doors[$vertex] ?? [] as $other => $index) {
                $ports[$vertex][$other] = $numbers[$index];
            }
        }

        $ways = [];
        $kept = [];

        foreach ($trunks as [$a, $b]) {
            [$from, $to] = [$ports[$a][$b] ?? $a, $ports[$b][$a] ?? $b];
            $ways[$a.'-'.$b] = [$from, $to];

            if ($from !== $to) {
                $segments[] = [$from, $to];
                $kept[min($from, $to).'-'.max($from, $to)] = true;
            }
        }

        $links = [];
        $sides = [];
        $link = function (int $a, int $b) use (&$links, &$points): void {
            $links[$a][$b] = $links[$b][$a] = $this->geometry->distance($points[$a], $points[$b]);
        };

        foreach ($ports as $vertex => $others) {
            foreach ($others as $other => $port) {
                // Узел чуть дальше самого края, как и у остальных выходов.
                [$from, $to] = [$all[$port], $all[$ports[$other][$vertex] ?? $other]];
                $points[$port] = new Point2D($from->x + ($to->x - $from->x) / 6, $from->y + ($to->y - $from->y) / 6);
                $link($vertex, $port);
            }
        }

        foreach ($this->triangulation->triangulate($all, $corners, $segments) as $triangle) {
            $owners = array_unique(array_map(static fn (int $node): int => $inside[$node] ?? -1, $triangle));

            // Внутри вершины сети нет.
            if (count($owners) === 1 && $owners[0] !== -1) {
                continue;
            }

            $hub = $next++;
            $points[$hub] = $this->geometry->averagePoint(array_map(static fn (int $node): Point2D => $all[$node], $triangle));

            foreach ($triangle as $index => $a) {
                $b = $triangle[($index + 1) % 3];

                // Через чужой выход не ходят: он на самом краю вершины.
                if (isset($known[$a])) {
                    $link($a, $hub);
                }

                $side = min($a, $b).'-'.max($a, $b);

                if (! isset($sides[$side])) {
                    $sides[$side] = $next++;
                    $points[$sides[$side]] = $this->geometry->averagePoint([$all[$a], $all[$b]]);

                    // По самой стороне провод идёт прямо.
                    if (isset($known[$a], $known[$b]) || isset($kept[$side])) {
                        $link($a, $sides[$side]);
                        $link($b, $sides[$side]);
                    }

                    if (isset($inside[$a], $inside[$b]) && $inside[$a] === $inside[$b]) {
                        $points[$sides[$side]] = $this->getDoorstep($all[$a], $all[$b], $all[$triangle[($index + 2) % 3]]);
                        $link($inside[$a], $sides[$side]);
                    }
                }

                $link($hub, $sides[$side]);
            }
        }

        foreach ($ways as $trunk => [$from, $to]) {
            [$a, $b] = array_map(intval(...), explode('-', $trunk));
            $middle = $sides[min($from, $to).'-'.max($from, $to)] ?? null;
            $way = array_values(array_unique(array_filter([$from, $middle, $to], static fn (?int $node): bool => $node !== null && $node !== $a && $node !== $b)));
            $ways[$trunk] = $way;

            // Округление могло не дать отрезку стать стороной: трасса всё
            // равно остаётся на месте.
            foreach ([$a, ...$way] as $index => $node) {
                $link($node, $way[$index] ?? $b);
            }
        }

        return [$links, $points, $ways];
    }

    /**
     * Узел у выхода из вершины: напротив середины куска её края, но уже
     * снаружи. На самом краю просвета до вершины нет, и непонятно было бы,
     * куда от неё отъезжать.
     */
    private function getDoorstep(Point2D $a, Point2D $b, Point2D $far): Point2D
    {
        [$ex, $ey] = [$b->x - $a->x, $b->y - $a->y];
        $length = max(hypot($ex, $ey), 1e-300);
        $height = ($ex * ($far->y - $a->y) - $ey * ($far->x - $a->x)) / $length;
        $along = ($ex * ($far->x - $a->x) + $ey * ($far->y - $a->y)) / $length;
        // Перпендикуляр из середины упирается в одну из двух других сторон.
        $most = $height * $length / 2 / max($along, $length - $along);
        $step = min($most, $length) / 3;

        return new Point2D(($a->x + $b->x) / 2 - $ey / $length * $step, ($a->y + $b->y) / 2 + $ex / $length * $step);
    }

    /**
     * @param array<int, Point2D> $places
     * @param array<int, Box> $boxes
     * @param array<int, Point2D> $hubs
     *
     * @return Box
     */
    private function getFrame(array $places, array $boxes, array $hubs): array
    {
        $xs = $ys = [];

        foreach ([...$places, ...$hubs] as $point) {
            $xs[] = $point->x;
            $ys[] = $point->y;
        }

        foreach ($boxes as [$left, $top, $right, $bottom]) {
            array_push($xs, $left, $right);
            array_push($ys, $top, $bottom);
        }

        $xs = $xs ?: [0.0];
        $ys = $ys ?: [0.0];
        $margin = self::MARGIN * max(max($xs) - min($xs), max($ys) - min($ys), 1e-9);

        return [min($xs) - $margin, min($ys) - $margin, max($xs) + $margin, max($ys) + $margin];
    }

    /**
     * Край прямоугольника по кругу: углы, выходы прежних трасс и деления,
     * чтобы новым проводам было откуда выйти.
     *
     * @param array<int, Point2D> $places
     * @param array<int, Box> $boxes
     * @param array<int, Point2D> $hubs
     * @param list<array{int, int}> $trunks
     *
     * @return array{array<int, list<Point2D>>, array<int, array<int, int>>} точки и вершина => сосед => номер точки, где к нему выход
     */
    private function getRims(array $places, array $boxes, array $hubs, array $trunks, float $same): array
    {
        $around = [];

        foreach ($trunks as [$a, $b]) {
            $around[$a][] = $b;
            $around[$b][] = $a;
        }

        $rims = $doors = [];

        foreach ($boxes as $vertex => [$left, $top, $right, $bottom]) {
            [$width, $height] = [$right - $left, $bottom - $top];
            $step = max(min($width, $height), max($width, $height) / 6);
            /** @var list<array{float, Point2D, list<int>}> $rim место вдоль края, точка и соседи, к которым там выход */
            $rim = [];

            foreach ([[$left, $top, $right, $top], [$right, $top, $right, $bottom], [$right, $bottom, $left, $bottom], [$left, $bottom, $left, $top]] as $side => [$ax, $ay, $bx, $by]) {
                $count = max(1, (int) round(hypot($bx - $ax, $by - $ay) / $step));

                for ($i = 0; $i < $count; $i++) {
                    $rim[] = [$side + $i / $count, new Point2D($ax + ($bx - $ax) * $i / $count, $ay + ($by - $ay) * $i / $count), []];
                }
            }

            foreach ($around[$vertex] ?? [] as $other) {
                [$place, $point] = $this->getExit($places[$vertex], $places[$other] ?? $hubs[$other], $boxes[$vertex]);

                foreach ($rim as $index => [, $near]) {
                    if ($this->geometry->distance($point, $near) < $same) {
                        $rim[$index][2][] = $other;

                        continue 2;
                    }
                }

                $rim[] = [$place, $point, [$other]];
            }

            usort($rim, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

            foreach ($rim as $index => [, $point, $others]) {
                $rims[$vertex][] = $point;

                foreach ($others as $other) {
                    $doors[$vertex][$other] = $index;
                }
            }
        }

        return [$rims, $doors];
    }

    /**
     * Где луч из вершины выходит из её прямоугольника.
     *
     * @param Box $box
     *
     * @return array{float, Point2D} место вдоль края (сторона и доля) и сама точка
     */
    private function getExit(Point2D $from, Point2D $to, array $box): array
    {
        [$left, $top, $right, $bottom] = $box;
        [$dx, $dy] = [$to->x - $from->x, $to->y - $from->y];
        $across = $dx === 0.0 ? INF : (($dx > 0 ? $right : $left) - $from->x) / $dx;
        $along = $dy === 0.0 ? INF : (($dy > 0 ? $bottom : $top) - $from->y) / $dy;

        if ($across < $along) {
            $y = $from->y + $across * $dy;
            $part = ($y - $top) / ($bottom - $top);

            return $dx > 0 ? [1 + $part, new Point2D($right, $y)] : [4 - $part, new Point2D($left, $y)];
        }

        $x = $from->x + $along * $dx;
        $part = ($x - $left) / ($right - $left);

        return $dy < 0 ? [$part, new Point2D($x, $top)] : [3 - $part, new Point2D($x, $bottom)];
    }
}
