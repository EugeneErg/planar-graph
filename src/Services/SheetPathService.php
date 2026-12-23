<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\Aggregates\LayeredSheet;
use SplPriorityQueue;

/**
 * Самый дешёвый путь дорожки по готовой плате, между тем, что на ней уже
 * лежит.
 *
 * Искать по всем точкам плоскости незачем: у кратчайшего пути под прямыми
 * углами отрезки можно сдвинуть вплотную к чему-нибудь, поэтому хватает
 * линий вдоль препятствий. И не нужна вся плата: берётся окно вокруг двух
 * площадок, и пока в нём находится недорогой путь, остальное даже не
 * читается. Поэтому время зависит от того, сколько всего вокруг, а не от
 * размера платы.
 *
 * Чужие дорожки бывают препятствием по-разному, смотря куда идти: поперёк
 * чужой линии на схеме пройти можно, а вдоль, вплотную к ней, — нет. Поэтому
 * препятствия хранятся отдельно для хода по каждой оси.
 *
 * @phpstan-import-type Box from LayeredSheet
 *
 * @phpstan-type Walls array{list<Box>, list<Box>}
 * @phpstan-type Route array{cost: float, points: list<array{float, float}>}
 */
final readonly class SheetPathService
{
    /** Дорожки одного слоя и чужие площадки — не ближе шага. */
    public const float CLEARANCE = 1.0;

    /** Ближе к углу площадки дорожка с неё не сходит. */
    private const float CORNER = 0.5;

    private const float BEND = 4.0;

    private const float EPSILON = 1e-6;

    /** При равной цене первым идёт тот, кто раньше встал в очередь; одно число вместо пары — вдвое быстрее. */
    private const float LATER = 1e-10;

    /** На сколько окно шире двух площадок; последнее — вся плата. */
    private const array WINDOWS = [8.0, 24.0, 72.0, INF];

    /**
     * @param float $clearance насколько близко можно к чужим дорожкам
     * @param float $crossing во что обходится пересечь чужую дорожку; INF — нельзя
     * @param float $limit искать только дешевле этого
     * @param float $space насколько близко можно к чужим площадкам
     * @param bool $isAcross пересекать чужие только поперёк, а вдоль держать просвет
     *
     * @return Route|null
     */
    public function find(LayeredSheet $sheet, int $layer, int $a, int $b, float $clearance = self::CLEARANCE, float $crossing = INF, float $limit = INF, float $space = self::CLEARANCE, bool $isAcross = false): ?array
    {
        $pads = $sheet->pads();
        $from = $pads[$a];
        $to = $pads[$b];
        $direct = self::distance($from, $to);
        $best = null;
        $reached = false;
        $margin = 0.0;

        if ($direct >= $limit) {
            return null;
        }

        foreach (self::WINDOWS as $margin) {
            $found = $this->look($sheet, $layer, $a, $b, $margin, $clearance, $crossing, $limit, $space, $isAcross, $reached);

            // Не дошёл поиск до края окна — снаружи искать нечего; и незачем,
            // если путь через край уже не уложится в предел.
            if ($found !== null || ! $reached || $limit <= $direct + 2 * $margin) {
                $best = $found;

                break;
            }
        }

        // Путь, который выходит за окно, длиннее прямого хотя бы на два поля.
        // Значит, дешевле найденного бывает только в окне вот такой ширины,
        // и второго поиска достаточно.
        $wide = $best === null || ! $reached ? 0.0 : min(self::WINDOWS[2], ($best['cost'] - $direct) / 2);

        if ($best !== null && $wide > $margin) {
            $best = $this->look($sheet, $layer, $a, $b, $wide, $clearance, $crossing, $best['cost'] - self::EPSILON, $space, $isAcross, $reached) ?? $best;
        }

        return $best;
    }

    /**
     * Поиск в окне вокруг двух площадок.
     *
     * @return Route|null
     */
    private function look(LayeredSheet $sheet, int $layer, int $a, int $b, float $margin, float $clearance, float $crossing, float $limit, float $space, bool $isAcross, bool &$reached): ?array
    {
        $reached = false;
        [$from, $to] = [$sheet->pads()[$a], $sheet->pads()[$b]];

        return $this->search($sheet, $layer, $a, $b, [
            min($from[0], $to[0]) - $margin,
            min($from[1], $to[1]) - $margin,
            max($from[2], $to[2]) + $margin,
            max($from[3], $to[3]) + $margin,
        ], $clearance, $crossing, $limit, $space, $isAcross, $reached);
    }

    /**
     * @param Box $window
     * @param bool $reached дошёл ли поиск до края окна
     *
     * @return Route|null
     */
    private function search(LayeredSheet $sheet, int $layer, int $a, int $b, array $window, float $clearance, float $crossing, float $limit, float $space, bool $isAcross, bool &$reached): ?array
    {
        $pads = $sheet->pads();
        $blocks = [];

        foreach ($pads as $vertex => $box) {
            if ($vertex !== $a && $vertex !== $b && self::isTouching($box, $window)) {
                $blocks[] = self::grow($box, $space);
            }
        }

        $walls = [$blocks, $blocks];
        $soft = [[], []];

        foreach ($sheet->traces($layer) as $points) {
            for ($index = 1; $index < count($points); $index++) {
                [[$x, $y], [$u, $v]] = [$points[$index - 1], $points[$index]];
                $box = [min($x, $u), min($y, $v), max($x, $u), max($y, $v)];

                // Отрезок без толщины: край окна ему помехой не считается.
                if (! self::isTouching(self::grow($box, $clearance), $window)) {
                    continue;
                }

                $box = self::grow($box, $clearance);

                foreach ([0, 1] as $axis) {
                    $isAlong = $axis === 0 ? $y === $v : $x === $u;

                    if ($crossing < INF && ! ($isAcross && $isAlong)) {
                        $soft[$axis][] = $box;
                    } else {
                        $walls[$axis][] = $box;
                    }
                }
            }
        }

        $own = [self::grow($pads[$a], $space), self::grow($pads[$b], $space)];
        $straight = $this->getStraight($pads[$a], $pads[$b], $walls, $soft, $crossing, $clearance);
        $boxes = [...$walls[0], ...$soft[0], ...$own];
        $xs = self::getLines($boxes, [$pads[$a], $pads[$b]], 0, $window);
        $ys = self::getLines($boxes, [$pads[$a], $pads[$b]], 1, $window);
        $starts = $this->getPorts($pads[$a], $xs, $ys, $walls, $soft, $crossing, $clearance, $space);
        $ends = $this->getPorts($pads[$b], $xs, $ys, $walls, $soft, $crossing, $clearance, $space);
        $found = $starts === [] || $ends === []
            ? null
            : $this->walk($xs, $ys, $starts, $ends, [[...$walls[0], ...$own], [...$walls[1], ...$own]], $soft, $own[1], $crossing, $clearance, min($limit, $straight['cost'] ?? INF), $reached);

        return $found ?? (($straight['cost'] ?? INF) < $limit ? $straight : null);
    }

    /**
     * Площадки стоят так близко, что между ними только прямой отрезок.
     *
     * @param Box $from
     * @param Box $to
     * @param Walls $walls
     * @param Walls $soft
     *
     * @return Route|null
     */
    private function getStraight(array $from, array $to, array $walls, array $soft, float $crossing, float $clearance): ?array
    {
        $best = null;

        foreach ([0, 1] as $axis) {
            $side = 1 - $axis;
            $low = max($from[$side] + self::getCorner($from, $side), $to[$side] + self::getCorner($to, $side));
            $high = min($from[$side + 2] - self::getCorner($from, $side), $to[$side + 2] - self::getCorner($to, $side));
            [$start, $end] = $from[$axis] < $to[$axis] ? [$from[$axis + 2], $to[$axis]] : [$from[$axis], $to[$axis + 2]];

            if ($low > $high || ($end - $start) * ($to[$axis] - $from[$axis]) <= 0) {
                continue;
            }

            $lines = [($low + $high) / 2, $low, $high];

            foreach ([...$walls[$axis], ...$soft[$axis]] as $box) {
                array_push($lines, $box[$side], $box[$side + 2]);
            }

            foreach ($lines as $line) {
                if ($line < $low || $line > $high) {
                    continue;
                }

                $p = $axis === 0 ? [$start, $line] : [$line, $start];
                $q = $axis === 0 ? [$end, $line] : [$line, $end];
                $cost = $this->getPrice($p, $q, $walls[$axis], $soft[$axis], $crossing, $clearance);

                if ($cost < ($best['cost'] ?? INF)) {
                    $best = ['cost' => $cost, 'points' => [$p, $q]];
                }
            }
        }

        return $best;
    }

    /**
     * Где дорожка может сойти с площадки: точка в шаге от края и точка на
     * самом краю.
     *
     * @param Box $pad
     * @param list<float> $xs
     * @param list<float> $ys
     * @param Walls $walls
     * @param Walls $soft
     *
     * @return array<int, array{int, int, int<0, 1>, array{float, float}, float}> столбец, строка, ось хода, край, цена
     */
    private function getPorts(array $pad, array $xs, array $ys, array $walls, array $soft, float $crossing, float $clearance, float $space): array
    {
        $ports = [];
        [$cornerX, $cornerY] = [self::getCorner($pad, 0), self::getCorner($pad, 1)];
        $height = count($ys);
        $columns = array_flip(array_map(strval(...), $xs));
        $rows = array_flip(array_map(strval(...), $ys));

        foreach ([[$pad[0], -1], [$pad[2], 1]] as [$edge, $sign]) {
            $column = $columns[(string) ($edge + $sign * $space)] ?? null;

            foreach ($ys as $row => $y) {
                if ($column !== null && $y >= $pad[1] + $cornerY && $y <= $pad[3] - $cornerY) {
                    $cost = $this->getPrice([$edge, $y], [$xs[$column], $y], $walls[0], $soft[0], $crossing, $clearance);

                    if ($cost < INF) {
                        $ports[2 * ($column * $height + $row)] = [$column, $row, 0, [$edge, $y], $cost];
                    }
                }
            }
        }

        foreach ([[$pad[1], -1], [$pad[3], 1]] as [$edge, $sign]) {
            $row = $rows[(string) ($edge + $sign * $space)] ?? null;

            foreach ($xs as $column => $x) {
                if ($row !== null && $x >= $pad[0] + $cornerX && $x <= $pad[2] - $cornerX) {
                    $cost = $this->getPrice([$x, $edge], [$x, $ys[$row]], $walls[1], $soft[1], $crossing, $clearance);

                    if ($cost < INF) {
                        $ports[2 * ($column * $height + $row) + 1] = [$column, $row, 1, [$x, $edge], $cost];
                    }
                }
            }
        }

        return $ports;
    }

    /**
     * @param list<float> $xs
     * @param list<float> $ys
     * @param array<int, array{int, int, int<0, 1>, array{float, float}, float}> $starts
     * @param array<int, array{int, int, int<0, 1>, array{float, float}, float}> $ends
     * @param Walls $walls
     * @param Walls $soft
     * @param Box $target
     *
     * @return Route|null
     */
    private function walk(array $xs, array $ys, array $starts, array $ends, array $walls, array $soft, array $target, float $crossing, float $clearance, float $limit, bool &$reached): ?array
    {
        $rest = static fn (float $x, float $y): float => max($target[0] - $x, 0.0, $x - $target[2]) + max($target[1] - $y, 0.0, $y - $target[3]);
        $queue = new SplPriorityQueue();
        $queue->setExtractFlags(SplPriorityQueue::EXTR_DATA);
        $cost = [];
        $previous = [];
        $done = [];
        $order = 0;
        $width = count($xs);
        $height = count($ys);
        // Цена каждого шага вдоль линии считается, когда линия понадобилась,
        // и только по тем препятствиям, через которые линия проходит.
        $steps = [[], []];
        $over = [[self::sortByLines($ys, 1, $walls[0]), self::sortByLines($ys, 1, $soft[0])], [self::sortByLines($xs, 0, $walls[1]), self::sortByLines($xs, 0, $soft[1])]];

        // Место — одним числом: столбец, строка и ось хода. Это самый частый
        // цикл поиска, и массив на каждое место стоил дороже самого места.
        foreach ($starts as $key => [$i, $j, , , $spent]) {
            $cost[$key] = $spent;
            $queue->insert($key, -$spent - $rest($xs[$i], $ys[$j]) - self::LATER * $order++);
        }

        $best = null;

        while (! $queue->isEmpty()) {
            /** @var int $key */
            $key = $queue->extract();

            if (isset($done[$key])) {
                continue;
            }

            $done[$key] = true;
            $spent = $cost[$key];
            $axis = $key & 1;
            $cell = $key >> 1;
            $j = $cell % $height;
            $i = intdiv($cell, $height);

            if ($spent + $rest($xs[$i], $ys[$j]) >= $limit) {
                break;
            }

            $reached = $reached || $i === 0 || $j === 0 || $i === $width - 1 || $j === $height - 1;

            foreach ([0, 1] as $side) {
                $end = $ends[2 * $cell + $side] ?? null;

                if ($end !== null && $spent + $end[4] + ($side === $axis ? 0 : self::BEND) < $limit) {
                    $limit = $spent + $end[4] + ($side === $axis ? 0 : self::BEND);
                    $best = [$key, $end[3]];
                }
            }

            $row = $steps[0][$j] ??= $this->getSteps($xs, 0, $over[0][0][$j] ?? [], $over[0][1][$j] ?? [], $crossing, $clearance);
            $column = $steps[1][$i] ??= $this->getSteps($ys, 1, $over[1][0][$i] ?? [], $over[1][1][$i] ?? [], $crossing, $clearance);
            $across = $spent + ($axis === 0 ? 0 : self::BEND);
            $along = $spent + ($axis === 1 ? 0 : self::BEND);

            foreach ([
                2 * ($cell + $height) => $across + $row[$i],
                2 * ($cell - $height) => $across + ($row[$i - 1] ?? INF),
                2 * ($cell + 1) + 1 => $along + $column[$j],
                2 * ($cell - 1) + 1 => $along + ($column[$j - 1] ?? INF),
            ] as $next => $step) {
                if ($step < $limit && $step < ($cost[$next] ?? INF)) {
                    $cost[$next] = $step;
                    $previous[$next] = $key;
                    $place = $next >> 1;
                    $queue->insert($next, -$step - $rest($xs[intdiv($place, $height)], $ys[$place % $height]) - self::LATER * $order++);
                }
            }
        }

        if ($best === null) {
            return null;
        }

        [$current, $rim] = $best;
        $points = [$rim];

        for ($state = $current; $state !== null; $state = $previous[$state] ?? null) {
            $cell = intdiv($state, 2);
            $points[] = [$xs[intdiv($cell, $height)], $ys[$cell % $height]];
            $current = $state;
        }

        $points[] = $starts[$current][3];

        return ['cost' => $limit, 'points' => self::straighten(array_reverse($points))];
    }

    /**
     * Цена хода от каждой точки линии до следующей; INF — нельзя.
     *
     * @param list<float> $values
     * @param int<0, 1> $axis вдоль какой оси идёт линия
     * @param list<Box> $walls препятствия, через которые линия проходит
     * @param list<Box> $soft
     *
     * @return array<int, float>
     */
    private function getSteps(array $values, int $axis, array $walls, array $soft, float $crossing, float $clearance): array
    {
        $result = [];

        for ($index = 0; $index + 1 < count($values); $index++) {
            $result[] = $values[$index + 1] - $values[$index];
        }

        $result[] = INF;

        foreach ([[$walls, INF], [$soft, $crossing / 2 / $clearance]] as [$boxes, $weight]) {
            foreach ($boxes as $box) {
                // Края препятствий — сами точки линии, поэтому шаг либо
                // весь внутри, либо весь снаружи.
                for ($index = self::indexOf($values, $box[$axis] - self::EPSILON); $index + 1 < count($values) && $values[$index] < $box[$axis + 2] - self::EPSILON; $index++) {
                    $result[$index] += $weight * ($values[$index + 1] - $values[$index]);
                }
            }
        }

        return $result;
    }

    /**
     * Какие препятствия пересекает каждая линия.
     *
     * @param list<float> $lines
     * @param int<0, 1> $side ось, по которой линии отложены
     * @param list<Box> $boxes
     *
     * @return array<int, list<Box>> номер линии => препятствия
     */
    private static function sortByLines(array $lines, int $side, array $boxes): array
    {
        $result = [];
        $count = count($lines);

        foreach ($boxes as $box) {
            $end = $box[$side + 2] - self::EPSILON;

            for ($index = self::indexOf($lines, $box[$side] + self::EPSILON); $index < $count && $lines[$index] < $end; $index++) {
                $result[$index][] = $box;
            }
        }

        return $result;
    }

    /**
     * Цена прямого отрезка; INF — нельзя.
     *
     * @param array{float, float} $p
     * @param array{float, float} $q
     * @param list<Box> $walls
     * @param list<Box> $soft
     */
    private function getPrice(array $p, array $q, array $walls, array $soft, float $crossing, float $clearance): float
    {
        $box = [min($p[0], $q[0]), min($p[1], $q[1]), max($p[0], $q[0]), max($p[1], $q[1])];

        foreach ($walls as $wall) {
            if (self::isTouching($box, $wall)) {
                return INF;
            }
        }

        $cost = $box[2] - $box[0] + $box[3] - $box[1];

        foreach ($soft as $other) {
            if (self::isTouching($box, $other)) {
                $cost += $crossing / 2 / $clearance * max(
                    self::EPSILON,
                    min($box[2], $other[2]) - max($box[0], $other[0]) + min($box[3], $other[3]) - max($box[1], $other[1]),
                );
            }
        }

        return $cost;
    }

    /**
     * Линии, по которым стоит идти: вдоль препятствий и от середин площадок.
     *
     * @param list<Box> $boxes
     * @param array{Box, Box} $pads
     * @param int<0, 1> $axis
     * @param Box $window
     *
     * @return list<float>
     */
    private static function getLines(array $boxes, array $pads, int $axis, array $window): array
    {
        $lines = [];

        foreach ($boxes as $box) {
            array_push($lines, $box[$axis], $box[$axis + 2]);
        }

        foreach ($pads as $pad) {
            $lines[] = ($pad[$axis] + $pad[$axis + 2]) / 2;
        }

        $lines = array_filter($lines, static fn (float $line): bool => $line >= $window[$axis] && $line <= $window[$axis + 2]);
        $lines = array_values(array_combine(array_map(strval(...), $lines), $lines));
        sort($lines);

        return $lines;
    }

    /**
     * Отступ от угла; у совсем узкой площадки сойти можно только с середины.
     *
     * @param Box $pad
     * @param int<0, 1> $axis
     */
    private static function getCorner(array $pad, int $axis): float
    {
        return min(self::CORNER, ($pad[$axis + 2] - $pad[$axis]) / 2 - self::EPSILON);
    }

    /**
     * Номер первого значения не меньше `$least`.
     *
     * @param list<float> $values
     */
    private static function indexOf(array $values, float $least): int
    {
        [$low, $high] = [0, count($values)];

        while ($low < $high) {
            $middle = intdiv($low + $high, 2);

            if ($values[$middle] < $least) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low;
    }

    /**
     * @param list<array{float, float}> $points
     *
     * @return list<array{float, float}>
     */
    private static function straighten(array $points): array
    {
        $result = [];

        foreach ($points as $point) {
            $count = count($result);

            if ($count > 0 && $result[$count - 1] === $point) {
                continue;
            }

            if ($count > 1) {
                [$p, $q] = [$result[$count - 2], $result[$count - 1]];

                if (($p[0] === $q[0] && $q[0] === $point[0]) || ($p[1] === $q[1] && $q[1] === $point[1])) {
                    array_pop($result);
                }
            }

            $result[] = $point;
        }

        return $result;
    }

    /**
     * @param Box $box
     *
     * @return Box
     */
    public static function grow(array $box, float $by): array
    {
        return [$box[0] - $by, $box[1] - $by, $box[2] + $by, $box[3] + $by];
    }

    /**
     * Есть ли у прямоугольников общее, кроме края.
     *
     * @param Box $a
     * @param Box $b
     */
    public static function isTouching(array $a, array $b): bool
    {
        return $a[0] < $b[2] - self::EPSILON && $b[0] < $a[2] - self::EPSILON
            && $a[1] < $b[3] - self::EPSILON && $b[1] < $a[3] - self::EPSILON;
    }

    /**
     * @param Box $a
     * @param Box $b
     */
    public static function distance(array $a, array $b): float
    {
        return max($b[0] - $a[2], 0.0, $a[0] - $b[2]) + max($b[1] - $a[3], 0.0, $a[1] - $b[3]);
    }

    /**
     * Дорожки, к которым ломаная подходит ближе шага. Две точки по диагонали
     * — прямоугольник.
     *
     * @param array<string, list<array{float, float}>> $traces
     * @param list<array{float, float}> $points
     *
     * @return list<string>
     */
    public static function getTouched(array $traces, array $points): array
    {
        $boxes = [];

        for ($index = 1; $index < count($points); $index++) {
            $boxes[] = self::grow(self::getBox($points[$index - 1], $points[$index]), self::CLEARANCE);
        }

        $result = [];

        foreach ($traces as $edge => $trace) {
            for ($index = 1; $index < count($trace); $index++) {
                $segment = self::getBox($trace[$index - 1], $trace[$index]);

                foreach ($boxes as $area) {
                    if (self::isTouching($segment, $area)) {
                        $result[] = $edge;

                        continue 3;
                    }
                }
            }
        }

        return $result;
    }

    /**
     * @param array{float, float} $p
     * @param array{float, float} $q
     *
     * @return Box
     */
    public static function getBox(array $p, array $q): array
    {
        return [min($p[0], $q[0]), min($p[1], $q[1]), max($p[0], $q[0]), max($p[1], $q[1])];
    }
}
