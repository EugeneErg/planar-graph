<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\ValueObjects\Orthogonal\OrthogonalDrawing;
use EugeneErg\Graphs\ValueObjects\Orthogonal\PadSize;
use EugeneErg\Graphs\ValueObjects\Point2D;

/**
 * Готовый рисунок под прямыми углами — с самыми короткими линиями при том же
 * порядке: кто был левее, левее и останется, пересечений не прибавляется.
 *
 * Оси считаются по очереди. По одной оси блоки и поперечные ей отрезки —
 * неизвестные, а условия — только разности: «правее хотя бы на просвет».
 * Сумма длин остальных отрезков — тоже разности, поэтому наименьшая находится
 * точно: двойственная задача — поток наименьшей стоимости, а места — его
 * потенциалы. Прежний рисунок условиям удовлетворяет, от него и считается.
 *
 * Излом, у которого колено сошлось в ноль, исчезает сам.
 */
final readonly class TightenService
{
    /** Просветы в шагах линий: от блока до блока, от блока до линии, между линиями. */
    private const float BLOCKS = 3.0;

    private const float BLOCK_LINE = 1.5;

    private const float LINES = 1.0;

    /** Ближе к углу блока линия с него не сходит. */
    private const float CORNER = 0.5;

    /** Ближе этого угол блока может быть скруглён, и линия до него не достанет. */
    private const float ROUND = 0.9;

    /** Сколько длины стоит отойти от угла на шаг. */
    private const int AWAY = 64;

    /** Целых делений в шаге: поток считается в целых числах. */
    private const int UNITS = 100;

    /** Во сколько раз длина линий важнее общего размера рисунка. */
    private const int LENGTH = 8;

    /** То же для ступеньки: без неё у линии на два излома меньше. */
    private const int KNEE = 32;

    /** Насколько линию тянет к середине стороны блока. */
    private const int MIDDLE = 4;

    private const int ROUNDS = 6;

    /** Меньшее улучшение нового круга не стоит. */
    private const float ENOUGH = 0.005;

    public function __construct(private MinCostFlowService $flow)
    {
    }

    /**
     * @param list<list<int>> $rows блоки, чьи середины по высоте не расходятся
     * @param array<int, PadSize> $sizes у кого срезаны углы, оттуда линии тянет к середине стороны
     */
    public function tighten(OrthogonalDrawing $drawing, array $rows = [], array $sizes = []): OrthogonalDrawing
    {
        [$boxes, $edges] = $this->fromDrawing($drawing);
        $length = $this->measure($edges);
        $tapers = array_map(static fn (PadSize $size): float => $size->taper, $sizes);

        for ($round = 0; $round < self::ROUNDS; $round++) {
            foreach ([0, 1] as $axis) {
                [$boxes, $edges] = $this->tightenAxis($boxes, $edges, $axis, $axis === 1 ? $rows : [], $tapers);
            }

            $before = $length;
            $length = $this->measure($edges);

            if ($length > $before * (1 - self::ENOUGH)) {
                break;
            }
        }

        return $this->toDrawing($boxes, $edges);
    }

    /**
     * Координаты здесь — целые деления: [ось x, ось y].
     *
     * @return array{array<int, array{array{int, int}, array{int, int}}>, array<string, non-empty-list<array{int, int}>>}
     */
    private function fromDrawing(OrthogonalDrawing $drawing): array
    {
        $point = static fn (Point2D $point): array => [(int) round($point->x * self::UNITS), (int) round($point->y * self::UNITS)];
        $edges = [];

        foreach ($drawing->edges as $key => $points) {
            $line = array_map($point, $points);

            // Прямое остаётся прямым: половинки деления округлились бы врозь.
            for ($index = 1; $index < count($line); $index++) {
                $isUpright = abs($points[$index]->x - $points[$index - 1]->x) < abs($points[$index]->y - $points[$index - 1]->y);
                $line[$index] = $isUpright ? [$line[$index - 1][0], $line[$index][1]] : [$line[$index][0], $line[$index - 1][1]];
            }

            $edges[$key] = $this->clean($line);
        }

        $boxes = [];

        foreach ($drawing->boxes as $vertex => [$low, $high]) {
            // Округляется размер, а не дальний край: иначе он зависел бы от места.
            $corner = $point($low);
            $size = $point(new Point2D(round($high->x - $low->x, 6), round($high->y - $low->y, 6)));
            $boxes[$vertex] = [$corner, [$corner[0] + $size[0], $corner[1] + $size[1]]];
        }

        foreach ($edges as $key => $points) {
            [$from, $to] = array_map(intval(...), explode('-', $key));
            $points = $this->attach($points, $boxes[$from]);
            $edges[$key] = array_reverse($this->attach(array_reverse($points), $boxes[$to]));
        }

        return [$boxes, $edges];
    }

    /**
     * Первая точка линии — ровно на краю своего блока.
     *
     * @param non-empty-list<array{int, int}> $points
     * @param array{array{int, int}, array{int, int}} $box
     *
     * @return non-empty-list<array{int, int}>
     */
    private function attach(array $points, array $box): array
    {
        if (count($points) < 2) {
            return $points;
        }

        [$x, $y] = $points[0];
        [$nextX, $nextY] = $points[1];
        $points[0] = $y === $nextY
            ? [$box[$nextX > $x ? 1 : 0][0], $y]
            : [$x, $box[$nextY > $y ? 1 : 0][1]];

        return $points;
    }

    /**
     * @param array<int, array{array{int, int}, array{int, int}}> $boxes
     * @param array<string, non-empty-list<array{int, int}>> $edges
     */
    private function toDrawing(array $boxes, array $edges): OrthogonalDrawing
    {
        $point = static fn (int $x, int $y): Point2D => new Point2D($x / self::UNITS, $y / self::UNITS);

        return new OrthogonalDrawing(
            array_map(static fn (array $box): Point2D => new Point2D(
                ($box[0][0] + $box[1][0]) / 2 / self::UNITS,
                ($box[0][1] + $box[1][1]) / 2 / self::UNITS,
            ), $boxes),
            array_map(static fn (array $points): array => array_map(static fn (array $place): Point2D => $point(...$place), $points), $edges),
            array_sum(array_map(static fn (array $points): int => max(0, count($points) - 2), $edges)),
            array_map(static fn (array $box): array => [$point(...$box[0]), $point(...$box[1])], $boxes),
        );
    }

    /**
     * @param array<int, array{array{int, int}, array{int, int}}> $boxes
     * @param array<string, non-empty-list<array{int, int}>> $edges
     * @param list<list<int>> $tied блоки, которые по этой оси едут только вместе
     * @param array<int, float> $tapers
     *
     * @return array{array<int, array{array{int, int}, array{int, int}}>, array<string, non-empty-list<array{int, int}>>}
     */
    private function tightenAxis(array $boxes, array $edges, int $axis, array $tied, array $tapers): array
    {
        // Предмет: [начало и конец по этой оси, начало и конец поперёк, блоки, с которых сходит].
        $items = $nodes = $holders = $arcs = $supply = $rounds = [];

        foreach ($boxes as $vertex => [$low, $high]) {
            $rounds[count($items)] = max((int) (self::ROUND * self::UNITS), (int) round(($tapers[$vertex] ?? 0) * ($high[$axis] - $low[$axis])));
            $nodes[$vertex] = count($items);
            $items[] = [$low[$axis], $high[$axis], $low[1 - $axis], $high[1 - $axis]];
        }

        foreach ($tied as $row) {
            for ($index = 1; $index < count($row); $index++) {
                [$a, $b] = [$nodes[$row[$index - 1]], $nodes[$row[$index]]];
                array_push($arcs, [$a, $b, 0], [$b, $a, 0]);
            }
        }

        $blocks = count($items);
        /** @var array<string, array<int, int>> $of какой неизвестной держится точка ломаной */
        $of = [];

        foreach ($edges as $key => $points) {
            $ends = array_map(static fn (string $vertex): int => $nodes[(int) $vertex], explode('-', $key));
            $last = count($points) - 1;

            for ($index = 1; $index <= $last; $index++) {
                [$from, $to] = [$points[$index - 1], $points[$index]];

                if ($from[$axis] !== $to[$axis]) {
                    continue;
                }

                $item = count($items);
                $items[] = [$from[$axis], $from[$axis], min($from[1 - $axis], $to[1 - $axis]), max($from[1 - $axis], $to[1 - $axis])];
                $of[$key][$index - 1] = $of[$key][$index] = $item;

                // Отрезок сходит прямо с блока: ездить может только вдоль его стороны.
                foreach ([[$index === 1, $ends[0]], [$index === $last, $ends[1]]] as [$isEnd, $block]) {
                    if ($isEnd) {
                        $holders[$item][$block] = true;
                        $low = $from[$axis] - $items[$block][0];
                        $high = $items[$block][1] - $from[$axis];
                        $arcs[] = [$block, $item, max(0, $low - min($low, (int) (self::CORNER * self::UNITS)))];
                        $arcs[] = [$item, $block, max(0, $high - min($high, (int) (self::CORNER * self::UNITS)))];

                        // И тянет её подальше от угла, если это ничего не ломает.
                        foreach ([[$block, $item, $low], [$item, $block, $high]] as [$a, $b, $distance]) {
                            $spare = $distance - $rounds[$block];

                            if ($spare < 0) {
                                // Уже ближе: штраф — уклон, который кончается у запаса.
                                [$a, $b, $spare] = [$b, $a, -$spare];
                                $supply[$a] = ($supply[$a] ?? 0) - self::AWAY;
                                $supply[$b] = ($supply[$b] ?? 0) + self::AWAY;
                            }

                            $arcs[] = [$a, $b, $spare, self::AWAY];
                        }

                        // Середина стороны лучше угла: |отклонение| — это уклон и перегиб в нуле.
                        $offset = $from[$axis] - intdiv($items[$block][0] + $items[$block][1], 2);
                        [$a, $b] = $offset < 0 ? [$item, $block] : [$block, $item];
                        $arcs[] = [$a, $b, abs($offset), 2 * self::MIDDLE];
                        $supply[$a] = ($supply[$a] ?? 0) - self::MIDDLE;
                        $supply[$b] = ($supply[$b] ?? 0) + self::MIDDLE;
                    }
                }
            }

            $of[$key][0] ??= $ends[0];
            $of[$key][$last] ??= $ends[1];

            for ($index = 1; $index <= $last; $index++) {
                [$a, $b] = [$of[$key][$index - 1], $of[$key][$index]];

                if ($a === $b) {
                    continue;
                }

                if ($points[$index - 1][$axis] > $points[$index][$axis]) {
                    [$a, $b] = [$b, $a];
                }

                $length = abs($points[$index][$axis] - $points[$index - 1][$axis]);
                // Колено на полпути может сойтись в ноль, а выход с блока — нет: линия легла бы на его край.
                $stub = $a < $blocks || $b < $blocks ? (int) (self::BLOCK_LINE * self::UNITS) : 0;
                $arcs[] = [$a, $b, max(0, $length - $stub)];
                $isKnee = $this->isKnee($points, $index, $axis);
                $weight = $isKnee ? self::KNEE : self::LENGTH;

                if ($isKnee) {
                    // Половинам одной ступеньки просвет не нужен: им и надо сойтись.
                    $holders[$a][$b] = true;
                }

                $supply[$a] = ($supply[$a] ?? 0) - $weight;
                $supply[$b] = ($supply[$b] ?? 0) + $weight;
            }
        }

        array_push($arcs, ...$this->getOrder($items, $holders, $blocks));

        // Края рисунка: без них несвязанное ничто не притягивало бы.
        $left = min([PHP_INT_MAX, ...array_column($items, 0)]);
        $right = max([PHP_INT_MIN, ...array_column($items, 1)]);
        [$start, $end] = [count($items), count($items) + 1];

        foreach ($items as $item => [$low, $high]) {
            $arcs[] = [$start, $item, $low - $left];
            $arcs[] = [$item, $end, $right - $high];
        }

        $supply[$start] = -1;
        $supply[$end] = 1;
        $shifts = $this->flow->getPotentials(count($items) + 2, $supply, $arcs);
        $base = $shifts[$start];

        foreach ($boxes as $vertex => $box) {
            $by = $shifts[$nodes[$vertex]] - $base;
            $boxes[$vertex] = [$this->shift($box[0], $axis, $by), $this->shift($box[1], $axis, $by)];
        }

        foreach ($edges as $key => $points) {
            foreach ($points as $index => $point) {
                $points[$index] = $this->shift($point, $axis, $shifts[$of[$key][$index]] - $base);
            }

            $edges[$key] = $this->clean($points);
        }

        return [$boxes, $edges];
    }

    /**
     * @param array{int, int} $point
     *
     * @return array{int, int}
     */
    private function shift(array $point, int $axis, int $by): array
    {
        return $axis === 0 ? [$point[0] + $by, $point[1]] : [$point[0], $point[1] + $by];
    }

    /**
     * Ступенька: по обе стороны от отрезка линия идёт в одну сторону. Сойдись
     * он в ноль — и двух изломов нет.
     *
     * @param non-empty-list<array{int, int}> $points
     */
    private function isKnee(array $points, int $index, int $axis): bool
    {
        [$before, $after] = [$points[$index - 2][1 - $axis] ?? null, $points[$index + 1][1 - $axis] ?? null];

        return $before !== null && $after !== null
            && ($points[$index - 1][1 - $axis] <=> $before) === ($after <=> $points[$index][1 - $axis]);
    }

    /**
     * Кто правее кого: каждому хватает тех, кого он видит справа.
     *
     * @param list<array{int, int, int, int}> $items
     * @param array<int, array<int, true>> $holders
     *
     * @return list<array{int, int, int}> [левый, правый, сколько между ними лишнего]
     */
    private function getOrder(array $items, array $holders, int $blocks): array
    {
        $order = array_keys($items);
        usort($order, static fn (int $a, int $b): int => [$items[$a][0] + $items[$a][1], $a] <=> [$items[$b][0] + $items[$b][1], $b]);
        $result = [];

        foreach ($order as $place => $a) {
            $open = [[$items[$a][2] - (int) (self::BLOCKS * self::UNITS), $items[$a][3] + (int) (self::BLOCKS * self::UNITS)]];

            for ($next = $place + 1; $next < count($order) && $open !== []; $next++) {
                $b = $order[$next];

                if (isset($holders[$a][$b]) || isset($holders[$b][$a])) {
                    continue;
                }

                $gap = $this->getGap($a < $blocks, $b < $blocks);

                // Ближе просвета поперёк — разъехаться мимо друг друга уже нельзя.
                if ($items[$b][2] - $gap >= $items[$a][3] || $items[$a][2] - $gap >= $items[$b][3]) {
                    continue;
                }

                [$low, $high] = [$items[$b][2], $items[$b][3]];
                $left = [];
                $isSeen = false;

                foreach ($open as [$from, $to]) {
                    if ($high + $gap <= $from || $low - $gap >= $to) {
                        $left[] = [$from, $to];

                        continue;
                    }

                    $isSeen = true;

                    if ($from < $low) {
                        $left[] = [$from, min($to, $low)];
                    }

                    if ($to > $high) {
                        $left[] = [max($from, $high), $to];
                    }
                }

                if ($isSeen) {
                    $open = $left;
                    $result[] = [$a, $b, max(0, $items[$b][0] - $items[$a][1] - $gap)];
                }
            }
        }

        return $result;
    }

    private function getGap(bool $isBlock, bool $isOtherBlock): int
    {
        return (int) (self::UNITS * match (true) {
            $isBlock && $isOtherBlock => self::BLOCKS,
            $isBlock || $isOtherBlock => self::BLOCK_LINE,
            default => self::LINES,
        });
    }

    /**
     * Без повторов и точек посреди прямой.
     *
     * @param array<array{int, int}> $points
     *
     * @return non-empty-list<array{int, int}>
     */
    private function clean(array $points): array
    {
        $result = [];

        foreach ($points as $point) {
            $last = count($result) - 1;

            if ($last >= 0 && $result[$last] === $point) {
                continue;
            }

            if ($last > 0 && (($result[$last - 1][0] === $result[$last][0] && $result[$last][0] === $point[0])
                || ($result[$last - 1][1] === $result[$last][1] && $result[$last][1] === $point[1]))) {
                array_pop($result);
            }

            $result[] = $point;
        }

        assert($result !== []);

        return $result;
    }

    /**
     * @param array<string, non-empty-list<array{int, int}>> $edges
     */
    private function measure(array $edges): int
    {
        $length = 0;

        foreach ($edges as $points) {
            for ($index = 1; $index < count($points); $index++) {
                $length += abs($points[$index][0] - $points[$index - 1][0]) + abs($points[$index][1] - $points[$index - 1][1]);
            }
        }

        return $length;
    }
}
