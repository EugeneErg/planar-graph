<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\ValueObjects\Orthogonal\OrthogonalDrawing;
use EugeneErg\Graphs\ValueObjects\Orthogonal\PadSize;
use EugeneErg\Graphs\ValueObjects\Point2D;
use InvalidArgumentException;

/**
 * Схема из блоков, которая читается по стрелкам: откуда идёт стрелка, тот
 * блок строкой выше. Линии под прямыми углами; ось y — вниз.
 *
 * Стрелки по кругу все вниз смотреть не могут: наверх остаётся по возможности
 * меньше их. Связь без стрелки ложится туда, куда удобнее.
 *
 * 1. `FlowOrderService` — кто раньше кого и на какой строке.
 * 2. `FlowRowService` — порядок внутри строк, при котором меньше пересечений;
 *    длинная связь занимает место в каждой строке, через которую идёт.
 * 3. Здесь — просторный рисунок по этому порядку: выходы у блоков, между
 *    строками каждой линии своя дорожка.
 * 4. `TightenService` — самые короткие и прямые линии; строки остаются строками.
 */
final readonly class FlowDiagramService
{
    /** Просветы просторного рисунка в шагах: сжатие уберёт лишнее. */
    private const int SPACE = 4;

    /** Во сколько раз ряд несвязных кусков шире своей высоты. */
    private const float RATIO = 1.6;

    /** Просвет между несвязными кусками. */
    private const float APART = 4.0;

    public function __construct(
        private FlowOrderService $order,
        private FlowRowService $rows,
        private TightenService $tighten,
    ) {
    }

    /**
     * @param array<int, array<int, true>> $connections
     * @param list<array{int, int}> $arrows стрелки: откуда, куда; каждая — по связи графа
     * @param array<int, PadSize> $sizes размеры блоков в шагах линий; без размера — шаг на шаг
     */
    public function connectionsToDrawing(array $connections, array $arrows, array $sizes = []): OrthogonalDrawing
    {
        $directed = [];

        foreach ($arrows as [$from, $to]) {
            if (! isset($connections[$from][$to])) {
                throw new InvalidArgumentException(sprintf('Стрелка %d-%d не по связи графа.', $from, $to));
            }

            $directed[$from][$to] = true;
        }

        $parts = [];

        foreach ($this->getParts($connections) as $part) {
            $own = array_intersect_key($connections, array_flip($part));
            $sizesOf = array_map(static fn (int $vertex): PadSize => $sizes[$vertex] ?? new PadSize(1, 1), array_combine(array_keys($own), array_keys($own)));
            $parts[] = $this->drawPart($own, $directed, $sizesOf);
        }

        return $this->pack($parts);
    }

    /**
     * @param array<int, array<int, true>> $connections связный кусок
     * @param array<int, array<int, true>> $directed
     * @param array<int, PadSize> $sizes
     */
    private function drawPart(array $connections, array $directed, array $sizes): OrthogonalDrawing
    {
        $ranks = $this->order->getRanks($connections, $directed);
        [$rows, $chains] = $this->rows->arrange($connections, $ranks);
        $place = [];

        foreach ($rows as $row) {
            $place += array_flip($row);
        }

        // Сверху вниз: сосед => узел следующей строки, через который к нему идёт линия.
        $down = $up = [];

        foreach ($chains as $chain) {
            for ($index = 1; $index < count($chain); $index++) {
                $down[$chain[$index - 1]][] = $chain[$index];
                $up[$chain[$index]][] = $chain[$index - 1];
            }
        }

        $grid = $this->getGrid($sizes, $down, $up);
        $boxes = $xs = $exits = $entries = $gaps = $tracks = [];
        $top = 0.0;

        foreach ($rows as $number => $row) {
            // Соседние строки сдвинуты на полклетки: линии сверху и снизу не лягут одна на другую.
            $left = $number % 2 * $grid / 2;
            $height = max([0.0, ...array_map(static fn (int $node): float => $sizes[$node]->height ?? 0.0, $row)]);

            foreach ($row as $node) {
                if (! isset($sizes[$node])) {
                    $xs[$node] = $left;
                    $left += ceil(self::SPACE / $grid) * $grid;

                    continue;
                }

                $size = $sizes[$node];
                $low = $top + ($height - $size->height) / 2;
                $boxes[$node] = [new Point2D($left, $low), new Point2D($left + $size->width, $low + $size->height)];
                $exits += $this->getPorts($node, $down[$node] ?? [], $place, $left, $size->width, $grid);
                $entries += $this->getPorts($node, $up[$node] ?? [], $place, $left, $size->width, $grid);
                $left += (ceil($size->width / $grid) + ceil(self::SPACE / $grid)) * $grid;
            }

            $lines = [];

            foreach ($row as $node) {
                foreach ($down[$node] ?? [] as $next) {
                    $lines[] = [$node, $next];
                }
            }

            $top += $height;
            $gaps[] = [$top + self::SPACE / 2, $lines];
            $top += self::SPACE + count($lines);
        }

        foreach ($gaps as [$first, $lines]) {
            $ends = [];

            foreach ($lines as [$node, $next]) {
                $ends[$node.'>'.$next] = [$exits[$node.'>'.$next] ?? $xs[$node], $entries[$next.'>'.$node] ?? $xs[$next]];
            }

            // Кто идёт вправо, тому дорожка тем выше, чем правее он начал; влево — наоборот.
            // Тогда пересекаются только те, кому порядок в строках велит пересечься.
            uasort($ends, static fn (array $one, array $two): int => [$one[1] < $one[0], $one[1] < $one[0] ? $one[0] : -$one[0]] <=> [$two[1] < $two[0], $two[1] < $two[0] ? $two[0] : -$two[0]]);

            foreach (array_keys($ends) as $index => $key) {
                $tracks[$key] = [...$ends[$key], $first + $index];
            }
        }

        $edges = [];

        foreach ($chains as $edge => $chain) {
            $last = count($chain) - 1;
            $points = [];

            for ($index = 1; $index <= $last; $index++) {
                [$from, $to, $y] = $tracks[$chain[$index - 1].'>'.$chain[$index]];

                if ($index === 1) {
                    $points[] = new Point2D($from, $boxes[$chain[0]][1]->y);
                }

                array_push($points, new Point2D($from, $y), new Point2D($to, $y));

                if ($index === $last) {
                    $points[] = new Point2D($to, $boxes[$chain[$last]][0]->y);
                }
            }

            $edges[$edge] = $chain[0] < $chain[$last] ? $points : array_reverse($points);
        }

        return $this->tighten->tighten(
            new OrthogonalDrawing([], $edges, 0, $boxes),
            array_values(array_map(static fn (array $row): array => array_values(array_filter($row, static fn (int $node): bool => isset($sizes[$node]))), $rows)),
            $sizes,
        );
    }

    /**
     * Клетка, на которой уместятся выходы самого занятого блока.
     *
     * @param array<int, PadSize> $sizes
     * @param array<int, list<int>> $down
     * @param array<int, list<int>> $up
     */
    private function getGrid(array $sizes, array $down, array $up): float
    {
        $grid = 1.0;

        foreach ($sizes as $node => $size) {
            $grid = min($grid, $size->width / (1 + max(1, count($down[$node] ?? []), count($up[$node] ?? []))));
        }

        return $grid;
    }

    /**
     * Где на стороне блока сходят линии: в том же порядке, в каком стоят те,
     * к кому они идут.
     *
     * @param list<int> $others
     * @param array<int, int> $place
     *
     * @return array<string, float>
     */
    private function getPorts(int $node, array $others, array $place, float $left, float $width, float $grid): array
    {
        usort($others, static fn (int $a, int $b): int => $place[$a] <=> $place[$b]);
        $first = floor(($width / $grid - count($others) + 1) / 2 + 1e-9);
        $ports = [];

        foreach ($others as $index => $other) {
            $ports[$node.'>'.$other] = $left + ($first + $index) * $grid;
        }

        return $ports;
    }

    /**
     * Несвязные куски — рядами, большие первыми.
     *
     * @param list<OrthogonalDrawing> $parts
     */
    private function pack(array $parts): OrthogonalDrawing
    {
        $frames = [];

        foreach ($parts as $index => $part) {
            $points = array_merge(...array_values($part->boxes), ...array_values($part->edges));
            $xs = array_map(static fn (Point2D $point): float => $point->x, $points);
            $ys = array_map(static fn (Point2D $point): float => $point->y, $points);
            [$left, $low] = [min([INF, ...$xs]), min([INF, ...$ys])];
            $frames[$index] = [$left, $low, max([-INF, ...$xs]) - $left, max([-INF, ...$ys]) - $low];
        }

        uasort($frames, static fn (array $one, array $two): int => $two[3] <=> $one[3]);
        $area = array_sum(array_map(static fn (array $frame): float => ($frame[2] + self::APART) * ($frame[3] + self::APART), $frames));
        $limit = max([sqrt($area * self::RATIO), ...array_column($frames, 2)]);
        $vertexes = $edges = $boxes = [];
        [$x, $y, $height, $bends] = [0.0, 0.0, 0.0, 0];

        foreach ($frames as $index => [$left, $low, $wide, $high]) {
            if ($x > 0 && $x + $wide > $limit + 1e-6) {
                [$x, $y, $height] = [0.0, $y + $height + self::APART, 0.0];
            }

            $move = static fn (Point2D $point): Point2D => new Point2D($point->x - $left + $x, $point->y - $low + $y);
            $vertexes += array_map($move, $parts[$index]->vertexes);
            $edges += array_map(static fn (array $points): array => array_map($move, $points), $parts[$index]->edges);
            $boxes += array_map(static fn (array $box): array => [$move($box[0]), $move($box[1])], $parts[$index]->boxes);
            $bends += $parts[$index]->bends;
            $x += $wide + self::APART;
            $height = max($height, $high);
        }

        ksort($vertexes);
        ksort($edges);
        ksort($boxes);

        return new OrthogonalDrawing($vertexes, $edges, $bends, $boxes);
    }

    /**
     * @param array<int, array<int, true>> $connections
     *
     * @return list<list<int>>
     */
    private function getParts(array $connections): array
    {
        $seen = $parts = [];

        foreach (array_keys($connections) as $start) {
            if (isset($seen[$start])) {
                continue;
            }

            $part = [$start];
            $seen[$start] = true;

            for ($index = 0; $index < count($part); $index++) {
                foreach (array_keys(array_diff_key($connections[$part[$index]], $seen)) as $next) {
                    $seen[$next] = true;
                    $part[] = $next;
                }
            }

            $parts[] = $part;
        }

        return $parts;
    }
}
