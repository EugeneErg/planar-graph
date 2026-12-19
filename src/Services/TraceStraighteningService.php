<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\ValueObjects\Orthogonal\LayeredDrawing;
use EugeneErg\Graphs\ValueObjects\Point2D;

/**
 * Спрямление дорожек верхних слоёв.
 *
 * По эскизу дорожка обязана пересекать стороны его клеток под прямым углом,
 * поэтому там, где она идёт наискосок через несколько клеток, выходит
 * лесенка: «направо — налево — направо». В рисунке эти углы не нужны.
 * Средний отрезок ступеньки сдвигается вдоль соседних, пока одна из них не
 * исчезнет: у лесенки («направо, потом налево») пропадают оба излома,
 * у петли («направо, потом ещё направо») дорожка укорачивается.
 *
 * Сдвиг разрешён, только если прямоугольник, который отрезок заметает,
 * пуст в этом слое: ни чужих дорожек, ни площадок, ни других кусков самой
 * дорожки. Пустой прямоугольник ничего не огибает, поэтому топология
 * остаётся той же, а дорожки по-прежнему ничего не касаются.
 */
final readonly class TraceStraighteningService
{
    private const float EPSILON = 1e-9;

    public function straighten(LayeredDrawing $drawing): LayeredDrawing
    {
        $layers = [$drawing->layers[0] ?? []];

        foreach (array_slice($drawing->layers, 1) as $layer) {
            $layers[] = $this->straightenLayer($layer, $drawing->pads);
        }

        return new LayeredDrawing($drawing->vertexes, $drawing->pads, $layers);
    }

    /**
     * @param array<string, list<Point2D>> $layer
     * @param array<int, array{Point2D, Point2D}> $pads
     *
     * @return array<string, list<Point2D>>
     */
    private function straightenLayer(array $layer, array $pads): array
    {
        $layer = array_map($this->simplify(...), $layer);

        do {
            $changed = false;

            foreach (array_keys($layer) as $key) {
                while (($better = $this->improve($key, $layer, $pads)) !== null) {
                    $layer[$key] = $better;
                    $changed = true;
                }
            }
        } while ($changed);

        return $layer;
    }

    /**
     * Первая ступенька дорожки `$key`, которую можно спрямить, — уже
     * спрямлённая; null — спрямлять нечего.
     *
     * @param array<string, list<Point2D>> $layer
     * @param array<int, array{Point2D, Point2D}> $pads
     *
     * @return list<Point2D>|null
     */
    private function improve(string $key, array $layer, array $pads): ?array
    {
        $points = $layer[$key];
        $count = count($points);
        [$from, $to] = array_map(intval(...), explode('-', $key));

        for ($k = 1; $k + 2 < $count; $k++) {
            [$a, $b, $c, $d] = [$points[$k - 1], $points[$k], $points[$k + 1], $points[$k + 2]];
            $first = $this->direction($a, $b);
            $last = $this->direction($c, $d);
            $zigzag = $this->same($first, $last);
            $loop = $this->same($first, [-$last[0], -$last[1]]);

            if (! $zigzag && ! $loop) {
                continue;
            }

            // Сдвинуть средний отрезок к началу первой ступени или к концу
            // последней; у петли — только на длину более короткой.
            $options = [];
            $toStart = new Point2D($a->x - $b->x, $a->y - $b->y);
            $toEnd = new Point2D($d->x - $c->x, $d->y - $c->y);

            if ($zigzag || $this->length($a, $b) <= $this->length($c, $d)) {
                $options[] = [$toStart, [$a, new Point2D($c->x + $toStart->x, $c->y + $toStart->y), $d]];
            }

            if ($zigzag || $this->length($c, $d) <= $this->length($a, $b)) {
                $options[] = [$toEnd, [$a, new Point2D($b->x + $toEnd->x, $b->y + $toEnd->y), $d]];
            }

            foreach ($options as [$shift, $replacement]) {
                $sweep = $this->box([$b, $c, new Point2D($b->x + $shift->x, $b->y + $shift->y), new Point2D($c->x + $shift->x, $c->y + $shift->y)]);
                $ends = [$points[0], $points[$count - 1]];

                if ($this->isFree($sweep, $key, $layer, $pads, [$from, $to], $k, $ends, [$a, $d])) {
                    return $this->simplify([...array_slice($points, 0, $k - 1), ...$replacement, ...array_slice($points, $k + 3)]);
                }
            }
        }

        return null;
    }

    /**
     * Пуст ли прямоугольник: его можно касаться только самой дорожке
     * в точках, где ступенька к ней крепится, и своим площадкам —
     * в концах дорожки.
     *
     * @param array{Point2D, Point2D} $sweep
     * @param array<string, list<Point2D>> $layer
     * @param array<int, array{Point2D, Point2D}> $pads
     * @param array{int, int} $own
     * @param array{Point2D, Point2D} $ends концы дорожки
     * @param array{Point2D, Point2D} $anchors точки, которыми ступенька крепится к остальной дорожке
     */
    private function isFree(array $sweep, string $key, array $layer, array $pads, array $own, int $k, array $ends, array $anchors): bool
    {
        foreach ($pads as $vertex => $pad) {
            $common = $this->intersect($sweep, $pad);

            if ($common !== null && ! (in_array($vertex, $own, true) && $this->isOnePointOf($common, $ends))) {
                return false;
            }
        }

        foreach ($layer as $other => $points) {
            for ($i = 0; $i + 1 < count($points); $i++) {
                if ($other === $key && $i >= $k - 1 && $i <= $k + 1) {
                    continue;
                }

                $common = $this->intersect($sweep, $this->box([$points[$i], $points[$i + 1]]));

                if ($common !== null && ! ($other === $key && $this->isOnePointOf($common, $anchors))) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param list<Point2D> $points
     *
     * @return array{Point2D, Point2D}
     */
    private function box(array $points): array
    {
        $xs = array_map(static fn (Point2D $point): float => $point->x, $points);
        $ys = array_map(static fn (Point2D $point): float => $point->y, $points);

        return [new Point2D(min([INF, ...$xs]), min([INF, ...$ys])), new Point2D(max([-INF, ...$xs]), max([-INF, ...$ys]))];
    }

    /**
     * Общая часть двух прямоугольников (с краями) или null.
     *
     * @param array{Point2D, Point2D} $a
     * @param array{Point2D, Point2D} $b
     *
     * @return array{Point2D, Point2D}|null
     */
    private function intersect(array $a, array $b): ?array
    {
        $low = new Point2D(max($a[0]->x, $b[0]->x), max($a[0]->y, $b[0]->y));
        $high = new Point2D(min($a[1]->x, $b[1]->x), min($a[1]->y, $b[1]->y));

        return $low->x > $high->x + self::EPSILON || $low->y > $high->y + self::EPSILON ? null : [$low, $high];
    }

    /**
     * Общая часть — одна точка, и это одна из данных.
     *
     * @param array{Point2D, Point2D} $common
     * @param array{Point2D, Point2D} $points
     */
    private function isOnePointOf(array $common, array $points): bool
    {
        [$low, $high] = $common;

        if (abs($low->x - $high->x) > self::EPSILON || abs($low->y - $high->y) > self::EPSILON) {
            return false;
        }

        foreach ($points as $point) {
            if (abs($point->x - $low->x) <= self::EPSILON && abs($point->y - $low->y) <= self::EPSILON) {
                return true;
            }
        }

        return false;
    }

    /**
     * Убрать повторы точек и точки посреди прямого отрезка.
     *
     * @param list<Point2D> $points
     *
     * @return list<Point2D>
     */
    private function simplify(array $points): array
    {
        $result = [];

        foreach ($points as $point) {
            $last = $result[count($result) - 1] ?? null;

            if ($last !== null && $this->length($last, $point) <= self::EPSILON) {
                continue;
            }

            $before = $result[count($result) - 2] ?? null;

            if ($before !== null && $last !== null && $this->same($this->direction($before, $last), $this->direction($last, $point))) {
                array_pop($result);
            }

            $result[] = $point;
        }

        return $result;
    }

    /**
     * @return array{int, int}
     */
    private function direction(Point2D $from, Point2D $to): array
    {
        $dx = $to->x - $from->x;
        $dy = $to->y - $from->y;

        return [abs($dx) <= self::EPSILON ? 0 : ($dx <=> 0), abs($dy) <= self::EPSILON ? 0 : ($dy <=> 0)];
    }

    /**
     * @param array{int, int} $a
     * @param array{int, int} $b
     */
    private function same(array $a, array $b): bool
    {
        return $a === $b;
    }

    private function length(Point2D $a, Point2D $b): float
    {
        return abs($a->x - $b->x) + abs($a->y - $b->y);
    }
}
