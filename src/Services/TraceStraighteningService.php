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
 *
 * Ступенька у площадки спрямляется иначе: конец дорожки по краю площадки
 * не закреплён, и выход переезжает туда, откуда ступенька не нужна
 * (`improveEnds`). Переехавший выход не подходит к чужим дорожкам ближе
 * шага сетки и не ложится вдоль дорожек других слоёв.
 */
final readonly class TraceStraighteningService
{
    private const float EPSILON = 1e-9;

    private const int ROUNDS = 4;

    /** Наименьший просвет между выходами: шаг сетки, по которой разложен рисунок. */
    private const float GAP = 1.0;

    /**
     * @param int $from с какого слоя спрямлять: первый обычно не трогают,
     *     изломов в нём и так наименьшее число
     */
    public function straighten(LayeredDrawing $drawing, int $from = 1): LayeredDrawing
    {
        $layers = $drawing->layers;
        $upper = array_keys(array_slice($layers, $from, null, true));

        foreach ($upper as $index) {
            $layers[$index] = array_map($this->simplify(...), $layers[$index]);
        }

        // Слои мешают друг другу только тем, что выход не ложится вдоль
        // чужой дорожки, поэтому спрямлённый слой может освободить место
        // соседнему: круги идут, пока что-то меняется.
        for ($round = 0; $round < self::ROUNDS; $round++) {
            $changed = false;

            foreach ($upper as $index) {
                $straight = $this->straightenLayer($layers[$index], $drawing->pads, $this->others($layers, $index));
                $changed = $changed || $straight !== $layers[$index];
                $layers[$index] = $straight;
            }

            if (! $changed) {
                break;
            }
        }

        return new LayeredDrawing($drawing->vertexes, $drawing->pads, $layers);
    }

    /**
     * @param array<string, list<Point2D>> $layer
     * @param array<int, array{Point2D, Point2D}> $pads
     * @param list<list<Point2D>> $others дорожки других слоёв
     *
     * @return array<string, list<Point2D>>
     */
    private function straightenLayer(array $layer, array $pads, array $others): array
    {
        do {
            $changed = false;

            foreach (array_keys($layer) as $key) {
                while (($better = $this->improve($key, $layer, $pads) ?? $this->improveEnds($key, $layer, $pads, $others)) !== null) {
                    $layer[$key] = $better;
                    $changed = true;
                }
            }
        } while ($changed);

        return $layer;
    }

    /**
     * Дорожки всех слоёв, кроме данного.
     *
     * @param array<int, array<string, list<Point2D>>> $layers
     *
     * @return list<list<Point2D>>
     */
    private function others(array $layers, int $index): array
    {
        unset($layers[$index]);

        return array_merge([], ...array_map(array_values(...), array_values($layers)));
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
     * Ступенька у площадки: дорожка выходит из стороны, сразу сворачивает
     * и уходит вбок. Конец дорожки по краю своей площадки не закреплён,
     * поэтому выход переезжает туда, откуда ступенька не нужна: на ту же
     * сторону напротив дальнего отрезка — тогда дорожка выходит прямо,
     * или на соседнюю сторону, в которую ступенька и сворачивала, — тогда
     * от двух изломов остаётся один. Это и есть лесенки пучков: дорожки
     * выходят из площадки рядом, и ни одна не может спрямиться, пока
     * держится за прежнее место на краю.
     *
     * Новый выход не ложится вдоль дорожки другого слоя: слои на рисунке
     * один над другим, и такая дорожка выглядела бы как одна линия.
     *
     * @param array<string, list<Point2D>> $layer
     * @param array<int, array{Point2D, Point2D}> $pads
     * @param list<list<Point2D>> $others дорожки других слоёв
     *
     * @return list<Point2D>|null
     */
    private function improveEnds(string $key, array $layer, array $pads, array $others): ?array
    {
        [$from, $to] = array_map(intval(...), explode('-', $key));
        $points = $layer[$key];

        $better = $this->improveStart($points, $pads[$from], $key, $layer, $pads, $others);

        if ($better !== null) {
            return $better;
        }

        $better = $this->improveStart(array_reverse($points), $pads[$to], $key, $layer, $pads, $others);

        return $better === null ? null : array_reverse($better);
    }

    /**
     * @param list<Point2D> $points дорожка от площадки `$pad`
     * @param array{Point2D, Point2D} $pad
     * @param array<string, list<Point2D>> $layer
     * @param array<int, array{Point2D, Point2D}> $pads
     * @param list<list<Point2D>> $others
     *
     * @return list<Point2D>|null
     */
    private function improveStart(array $points, array $pad, string $key, array $layer, array $pads, array $others): ?array
    {
        if (count($points) < 4) {
            return null;
        }

        [$a, $b, $c, $d] = [$points[0], $points[1], $points[2], $points[3]];
        $out = $this->direction($a, $b);
        $side = $this->direction($b, $c);
        $next = $this->direction($c, $d);
        $rest = array_slice($points, 3);
        // Ось, вдоль которой дорожка выходит, и поперечная ей.
        $along = $out[0] !== 0 ? 'x' : 'y';
        $across = $along === 'x' ? 'y' : 'x';
        [$low, $high] = $pad;

        // Та же сторона напротив дальнего отрезка: дорожка выходит прямо.
        if ($this->same($out, $next) && $c->{$across} >= $low->{$across} - self::EPSILON && $c->{$across} <= $high->{$across} + self::EPSILON) {
            $start = $along === 'x' ? new Point2D($a->x, $c->y) : new Point2D($c->x, $a->y);
            $sweep = $this->box([$a, $b, $c, $start]);

            if ($this->isFreeAtEnd($sweep, $key, $layer, $pads, $pad, $points, [$c], true) && $this->isClear([$start, $c], $key, $layer) && ! $this->overlaps([$start, $c], $others)) {
                return $this->simplify([$start, $c, ...$rest]);
            }
        }

        if (! $this->same($next, $out) && ! $this->same($next, [-$out[0], -$out[1]])) {
            return null;
        }

        // Соседняя сторона, в которую ступенька сворачивает: дальний отрезок
        // начинается уже за ней.
        $edge = $side[0] + $side[1] > 0 ? $high->{$across} : $low->{$across};

        if (($c->{$across} - $edge) * ($side[0] + $side[1]) <= self::EPSILON) {
            return null;
        }

        // Где на соседней стороне выйти: посередине просвета между тем, что
        // на этой стороне уже есть, — начиная от угла: чем ближе к углу,
        // тем меньше заметать. Дорожки других слоёв проходить можно, своего
        // слоя — нет, это проверит заметание. Просвет уже двух шагов сетки
        // не годится: пучок слился бы в линию.
        $corner = $out[0] + $out[1] > 0 ? $high->{$along} : $low->{$along};
        $sign = -($out[0] + $out[1]);
        $line = $along === 'x'
            ? $this->box([new Point2D($low->x, $edge), new Point2D($high->x, $edge)])
            : $this->box([new Point2D($edge, $low->y), new Point2D($edge, $high->y)]);
        $stops = [$high->{$along} - $low->{$along}];

        foreach ([...array_values(array_diff_key($layer, [$key => true])), ...$others] as $trace) {
            for ($i = 0; $i + 1 < count($trace); $i++) {
                $common = $this->intersect($line, $this->box([$trace[$i], $trace[$i + 1]]));

                if ($common !== null) {
                    $stops[] = abs($common[0]->{$along} - $corner);
                    $stops[] = abs($common[1]->{$along} - $corner);
                }
            }
        }

        sort($stops);
        $previous = 0.0;

        foreach ($stops as $stop) {
            $gap = $stop - $previous;
            $level = $corner + $sign * ($previous + $stop) / 2;
            $previous = $stop;

            // Дальний отрезок должен уйти от нового уровня, а не вернуться.
            if ($gap < 2 * self::GAP || ($this->same($next, [-$out[0], -$out[1]]) && ($d->{$along} - $level) * $sign <= self::EPSILON)) {
                continue;
            }

            $start = $along === 'x' ? new Point2D($level, $edge) : new Point2D($edge, $level);
            $turn = $along === 'x' ? new Point2D($level, $c->y) : new Point2D($c->x, $level);
            $sweep = $this->box([$a, $b, $c, $turn, $start]);
            // Новое в дорожке — выход до поворота, а у лесенки ещё и
            // продолжение дальнего отрезка до него; у петли дальний отрезок
            // просто укорачивается.
            $extension = $this->same($next, $out) && ! $this->overlaps([$c, $d], $others) ? [[$turn, $c]] : [];

            if (
                $this->isFreeAtEnd($sweep, $key, $layer, $pads, $pad, $points, [$c, $d], false)
                && $this->isClear($this->same($next, $out) ? [$start, $turn, $c] : [$start, $turn], $key, $layer)
                && ! $this->overlaps([$start, $turn], $others)
                && ! ($extension !== [] && $this->overlaps($extension[0], $others))
            ) {
                return $this->simplify([$start, $turn, ...$rest]);
            }
        }

        return null;
    }

    /**
     * Пуст ли прямоугольник, который заметает конец дорожки, переезжая
     * по краю своей площадки. Свои первые отрезки он заметает по
     * определению — их и заменяют; дальше дорожка может его только
     * касаться в точках `$anchors`. Своей площадки при выходе прямо
     * прямоугольник касается только по стороне (`$flat`), при выходе
     * на соседнюю — накрывает угол.
     *
     * @param array{Point2D, Point2D} $sweep
     * @param array<string, list<Point2D>> $layer
     * @param array<int, array{Point2D, Point2D}> $pads
     * @param array{Point2D, Point2D} $own
     * @param list<Point2D> $points дорожка от этой площадки
     * @param list<Point2D> $anchors
     */
    private function isFreeAtEnd(array $sweep, string $key, array $layer, array $pads, array $own, array $points, array $anchors, bool $flat): bool
    {
        foreach ($pads as $pad) {
            $common = $this->intersect($sweep, $pad);

            if ($common === null) {
                continue;
            }

            if ($pad !== $own) {
                return false;
            }

            if ($flat && abs($common[0]->x - $common[1]->x) > self::EPSILON && abs($common[0]->y - $common[1]->y) > self::EPSILON) {
                return false;
            }
        }

        foreach ($layer as $other => $trace) {
            if ($other === $key) {
                $trace = $points;
            }

            for ($i = 0; $i + 1 < count($trace); $i++) {
                if ($other === $key && $i <= 2) {
                    continue;
                }

                $common = $this->intersect($sweep, $this->box([$trace[$i], $trace[$i + 1]]));

                if ($common !== null && ! ($other === $key && $this->isOnePointOf($common, $anchors))) {
                    return false;
                }
            }
        }

        return true;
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
     * Не подходит ли новый кусок дорожки к чужим ближе шага сетки: в
     * разложенном рисунке дорожки одного слоя не ближе шага, и сдвиг
     * выхода не должен их сближать — пучок слился бы в одну линию.
     *
     * @param list<Point2D> $points
     * @param array<string, list<Point2D>> $layer
     */
    private function isClear(array $points, string $key, array $layer): bool
    {
        unset($layer[$key]);

        for ($i = 0; $i + 1 < count($points); $i++) {
            [$low, $high] = $this->box([$points[$i], $points[$i + 1]]);

            foreach ($layer as $trace) {
                for ($j = 0; $j + 1 < count($trace); $j++) {
                    [$otherLow, $otherHigh] = $this->box([$trace[$j], $trace[$j + 1]]);
                    $dx = max(0.0, $otherLow->x - $high->x, $low->x - $otherHigh->x);
                    $dy = max(0.0, $otherLow->y - $high->y, $low->y - $otherHigh->y);

                    if (hypot($dx, $dy) < self::GAP - self::EPSILON) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    /**
     * Лежит ли какой-нибудь отрезок ломаной вдоль отрезка другого слоя.
     * Продолжение отрезка, который уже лежал вдоль чужого, проверять
     * незачем: хуже от него не станет.
     *
     * @param list<Point2D> $points
     * @param list<list<Point2D>> $others
     */
    private function overlaps(array $points, array $others): bool
    {
        for ($i = 0; $i + 1 < count($points); $i++) {
            $segment = $this->box([$points[$i], $points[$i + 1]]);

            foreach ($others as $trace) {
                for ($j = 0; $j + 1 < count($trace); $j++) {
                    $common = $this->intersect($segment, $this->box([$trace[$j], $trace[$j + 1]]));

                    if ($common !== null && $this->length($common[0], $common[1]) > self::EPSILON) {
                        return true;
                    }
                }
            }
        }

        return false;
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
     * @param list<Point2D> $points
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
