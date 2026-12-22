<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\ValueObjects\Orthogonal\LayeredDrawing;
use EugeneErg\Graphs\ValueObjects\Orthogonal\PadSize;
use EugeneErg\Graphs\ValueObjects\Point2D;

/**
 * Площадки готового рисунка — под заданные размеры.
 *
 * Рисунок растягивается по полосам между краями площадок: каждая полоса —
 * целиком и только вширь, поэтому порядок, прямые углы и промежутки не
 * портятся, и прокладывать заново нечего. Потом площадка, которой досталось
 * больше, чем просили, сжимается, а её дорожки дотягиваются до нового края
 * по бывшей площадке, где чужого нет.
 */
final readonly class PadSizeService
{
    /** Ближе к углу дорожка с площадки не сходит, если раньше не сходила. */
    private const float CORNER = 0.5;

    /**
     * @param array<int, PadSize> $sizes кого нет в списке, остаётся как есть
     */
    public function fit(LayeredDrawing $drawing, array $sizes): LayeredDrawing
    {
        $x = $this->stretch(
            array_map(static fn (array $pad): array => [$pad[0]->x, $pad[1]->x], $drawing->pads),
            array_map(static fn (PadSize $size): float => $size->width, $sizes),
        );
        $y = $this->stretch(
            array_map(static fn (array $pad): array => [$pad[0]->y, $pad[1]->y], $drawing->pads),
            array_map(static fn (PadSize $size): float => $size->height, $sizes),
        );
        $map = fn (Point2D $point): Point2D => new Point2D($this->map($point->x, $x), $this->map($point->y, $y));
        $pads = array_map(static fn (array $pad): array => [$map($pad[0]), $map($pad[1])], $drawing->pads);
        $layers = array_map(static fn (array $layer): array => array_map(
            static fn (array $trace): array => array_map($map, $trace),
            $layer,
        ), $drawing->layers);

        return $this->shrink($pads, $layers, array_map($map, $drawing->vertexes), $sizes);
    }

    /**
     * Куда встают края площадок по одной оси, чтобы каждой хватило размера.
     *
     * @param array<int, array{float, float}> $spans
     * @param array<int, float> $sizes
     *
     * @return list<array{float, float}> [было, стало] по возрастанию
     */
    private function stretch(array $spans, array $sizes): array
    {
        $lines = array_values(array_unique(array_merge(...array_values($spans)), SORT_REGULAR));
        sort($lines);
        $result = [];

        foreach ($lines as $index => $line) {
            $place = $index === 0 ? $line : $result[$index - 1][1] + $line - $lines[$index - 1];

            foreach ($spans as $vertex => [$low, $high]) {
                if ($high === $line && isset($sizes[$vertex])) {
                    $place = max($place, $result[(int) array_search($low, $lines, true)][1] + $sizes[$vertex]);
                }
            }

            $result[] = [$line, $place];
        }

        return $result;
    }

    /**
     * @param list<array{float, float}> $lines
     */
    private function map(float $value, array $lines): float
    {
        if ($value <= $lines[0][0]) {
            return $value + $lines[0][1] - $lines[0][0];
        }

        for ($index = 1; $index < count($lines); $index++) {
            [[$from, $start], [$to, $end]] = [$lines[$index - 1], $lines[$index]];

            if ($value <= $to) {
                return $start + ($value - $from) * ($end - $start) / ($to - $from);
            }
        }

        [$from, $start] = $lines[count($lines) - 1];

        return $value + $start - $from;
    }

    /**
     * @param array<int, array{Point2D, Point2D}> $pads
     * @param list<array<string, list<Point2D>>> $layers
     * @param array<int, Point2D> $vertexes
     * @param array<int, PadSize> $sizes
     */
    private function shrink(array $pads, array $layers, array $vertexes, array $sizes): LayeredDrawing
    {
        $exitsX = [];
        $exitsY = [];

        // Дорожка с верхней и нижней стороны держит ширину, с боковых — высоту.
        foreach ($layers as $layer) {
            foreach ($layer as $key => $trace) {
                foreach ($this->getEnds($key, $trace) as [$vertex, $end]) {
                    if ($this->isAside($trace, $end)) {
                        $exitsY[$vertex][] = $trace[$end]->y;
                    } else {
                        $exitsX[$vertex][] = $trace[$end]->x;
                    }
                }
            }
        }

        foreach ($sizes as $vertex => $size) {
            [$low, $high] = $pads[$vertex];
            [$left, $right] = $this->narrow($low->x, $high->x, $size->width, $exitsX[$vertex] ?? []);
            [$bottom, $top] = $this->narrow($low->y, $high->y, $size->height, $exitsY[$vertex] ?? []);
            $pads[$vertex] = [new Point2D($left, $bottom), new Point2D($right, $top)];
            $vertexes[$vertex] = new Point2D(($left + $right) / 2, ($bottom + $top) / 2);
        }

        foreach ($layers as $number => $layer) {
            foreach ($layer as $key => $trace) {
                $moved = $trace;

                foreach ($this->getEnds($key, $trace) as [$vertex, $end]) {
                    [$low, $high] = $pads[$vertex];
                    $point = $trace[$end];
                    $moved[$end] = $this->isAside($trace, $end)
                        ? new Point2D(max($low->x, min($high->x, $point->x)), $point->y)
                        : new Point2D($point->x, max($low->y, min($high->y, $point->y)));
                }

                $layers[$number][$key] = array_values($moved);
            }
        }

        return new LayeredDrawing($vertexes, $pads, $layers);
    }

    /**
     * Отрезок нужной длины внутри прежнего, вместе с выходами дорожек.
     *
     * @param list<float> $exits
     *
     * @return array{float, float}
     */
    private function narrow(float $low, float $high, float $size, array $exits): array
    {
        $first = $exits === [] ? $high : min($exits) - min(self::CORNER, min($exits) - $low);
        $last = $exits === [] ? $low : max($exits) + min(self::CORNER, $high - max($exits));
        $size = min($high - $low, max($size, $last - $first));
        // Середина — как можно ближе к прежней, но выходы остаются на краю.
        $start = max($low, $last - $size, min(($low + $high - $size) / 2, $first, $high - $size));

        return [$start, $start + $size];
    }

    /**
     * @param list<Point2D> $trace
     *
     * @return array{array{int, int<0, max>}, array{int, int<0, max>}} площадка и номер крайней точки
     */
    private function getEnds(string $key, array $trace): array
    {
        [$a, $b] = array_map(intval(...), explode('-', $key));

        return [[$a, 0], [$b, max(0, count($trace) - 1)]];
    }

    /**
     * Сходит ли дорожка с площадки вбок.
     *
     * @param list<Point2D> $trace
     * @param int<0, max> $end
     */
    private function isAside(array $trace, int $end): bool
    {
        $next = $trace[$end === 0 ? 1 : $end - 1];

        return abs($trace[$end]->x - $next->x) > abs($trace[$end]->y - $next->y);
    }
}
