<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\Aggregates\LayeredSheet;
use EugeneErg\Graphs\Aggregates\SliceAggregate;
use EugeneErg\Graphs\ValueObjects\Orthogonal\LayeredDrawing;
use EugeneErg\Graphs\ValueObjects\Orthogonal\OrthogonalDrawing;
use EugeneErg\Graphs\ValueObjects\Orthogonal\PadSize;
use EugeneErg\Graphs\ValueObjects\Point2D;
use Exception;
use InvalidArgumentException;

/**
 * Схема из блоков с размерами: линии под прямыми углами, блоки стоят, где
 * их поставили.
 *
 * Линии одна вдоль другой держат просвет в шаг, а поперёк пересечься могут —
 * на заданных местах иначе не всегда выходит. Каждая ищет самый дешёвый путь
 * среди уже лежащих (`SheetPathService`): длина, повороты и пересечения.
 * Где шага просвета нет, линии жмутся друг к другу.
 *
 * Если мест не задали, их выбирает ортогональный рисунок: наибольшая часть
 * графа, которая ложится без пересечений, рисуется им, остальные рёбра
 * прокладываются поверх.
 *
 * Правка — тот же путь: перекладываются только линии, которых она коснулась.
 *
 * @phpstan-import-type Box from LayeredSheet
 */
final readonly class BlockDiagramService
{
    /** Сколько шагов в клетке ортогонального рисунка: между блоками пройдёт линия, и не вплотную. */
    private const float CELL = 4.0;

    /** Во сколько шагов обходится пересечь чужую линию. */
    private const float CROSSING = 30.0;

    /** Просветы по очереди: следующий — только если в прежний не пройти. */
    private const array CLEARANCES = [1.0, 0.5, 0.25];

    /** Ближе к углу блока линия с него не сходит. */
    private const float CORNER = 0.5;

    /** Просвет, когда линии приходится лечь на чужую. */
    private const float SQUEEZE = 0.05;

    /** Первые линии ложились, не зная об остальных: столько раз они пробуют ещё. Второй раз не даёт уже почти ничего. */
    private const int ROUNDS = 1;

    public function __construct(
        private LayerService $layers,
        private OrthogonalLayoutService $orthogonal,
        private PadSizeService $padSize,
        private SheetPathService $paths,
    ) {
    }

    /**
     * @param array<int, array<int, true>> $connections
     * @param array<int, PadSize> $sizes размеры блоков в шагах линий; без размера — шаг на шаг
     * @param array<int, Point2D>|null $places середины блоков в шагах линий; null — места выберет раскладка
     *
     * @throws Exception
     */
    public function connectionsToDrawing(array $connections, SliceAggregate $slice, array $sizes = [], ?array $places = null): OrthogonalDrawing
    {
        if ($places !== null) {
            return $this->patch(new OrthogonalDrawing([], [], 0), $connections, $places, $sizes);
        }

        $drawing = $this->orthogonal->connectionsToDrawing($this->layers->split($connections)[0] ?? $connections, $slice);
        $sizes = $this->getSizes($connections, $sizes);
        $sheet = new LayeredSheet($this->padSize->fit($this->toSheet($drawing), $sizes));
        $edges = $this->getEdges($connections);

        // У блока, от которого идёт много линий, сторона вышла длиннее, чем
        // просили. Он сжимается, а линии, оставшиеся без края, ищут новый.
        foreach ($sizes as $vertex => $size) {
            $this->shrink($sheet, $vertex, $size, $edges);
        }

        $this->route($sheet, array_diff_key($edges, $sheet->traces(0)));

        return $this->toDrawing($sheet);
    }

    /**
     * Поправить готовый рисунок: чего правка не коснулась, стоит на месте.
     *
     * @param array<int, array<int, true>> $connections граф после правки
     * @param array<int, Point2D> $places середины блоков, которые сдвинули, добавили или изменили в размере
     * @param array<int, PadSize> $sizes
     */
    public function patch(OrthogonalDrawing $drawing, array $connections, array $places = [], array $sizes = []): OrthogonalDrawing
    {
        if (array_diff_key($places, $connections) !== [] || array_diff_key($connections, $drawing->boxes, $places) !== []) {
            throw new InvalidArgumentException('Места нужны каждой новой вершине, и только вершинам графа.');
        }

        $edges = $this->getEdges($connections);
        $sheet = new LayeredSheet(new LayeredDrawing($drawing->vertexes, $drawing->boxes, [$drawing->edges]));
        $sizes = $this->getSizes($connections, $sizes);

        foreach (array_keys(array_diff_key($drawing->edges, $edges)) as $edge) {
            $sheet->removeTrace($edge);
        }

        foreach ($sheet->pads() as $vertex => $box) {
            if (! isset($connections[$vertex]) || isset($places[$vertex])) {
                // Обходившим этот блок крюк больше не нужен.
                $this->release($sheet, SheetPathService::grow($box, 0.1));
                $sheet->removePad($vertex);
            }
        }

        foreach ($places as $vertex => $place) {
            [$width, $height] = [$sizes[$vertex]->width / 2, $sizes[$vertex]->height / 2];
            $box = [$place->x - $width, $place->y - $height, $place->x + $width, $place->y + $height];
            $sheet->putPad($vertex, $box);
            $this->release($sheet, $box);
        }

        foreach ($edges as $edge => [$a, $b]) {
            if (isset($places[$a]) || isset($places[$b])) {
                $sheet->removeTrace($edge);
            }
        }

        $this->route($sheet, array_diff_key($edges, $sheet->traces(0)));

        return $this->toDrawing($sheet);
    }

    /**
     * Проложить недостающие линии, короткие первыми: им обойти труднее.
     *
     * @param array<string, array{int, int}> $lost
     */
    private function route(LayeredSheet $sheet, array $lost): void
    {
        $pads = $sheet->pads();
        $distances = array_map(static fn (array $ends): float => SheetPathService::distance($pads[$ends[0]], $pads[$ends[1]]), $lost);
        uksort($lost, static fn (string $x, string $y): int => [$distances[$x], $x] <=> [$distances[$y], $y]);

        for ($round = 0; $round <= self::ROUNDS; $round++) {
            $isSame = true;

            foreach ($lost as $edge => [$a, $b]) {
                $before = $sheet->traces(0)[$edge] ?? null;
                $sheet->removeTrace($edge);
                $points = $this->find($sheet, $a, $b);
                $sheet->putTrace(0, $edge, $points);
                $isSame = $isSame && $points === $before;
            }

            if ($isSame) {
                break;
            }
        }
    }

    /**
     * @return list<array{float, float}>
     */
    private function find(LayeredSheet $sheet, int $a, int $b): array
    {
        foreach (self::CLEARANCES as $clearance) {
            $found = $this->paths->find($sheet, 0, $a, $b, $clearance, self::CROSSING, space: $clearance, isAcross: true);

            if ($found !== null) {
                return $found['points'];
            }
        }

        $found = $this->paths->find($sheet, 0, $a, $b, self::SQUEEZE, self::CROSSING, space: self::SQUEEZE);

        if ($found !== null) {
            return $found['points'];
        }

        // Блоки стоят друг на друге, и обойти их нельзя.
        [$from, $to] = [$sheet->pads()[$a], $sheet->pads()[$b]];
        [$x, $y] = [($to[0] + $to[2]) / 2, ($from[1] + $from[3]) / 2];

        return [[($from[0] + $from[2]) / 2, $y], [$x, $y], [$x, ($to[1] + $to[3]) / 2]];
    }

    /**
     * Снять линии, которым этот прямоугольник мешает или мешал.
     *
     * @param Box $box
     */
    private function release(LayeredSheet $sheet, array $box): void
    {
        foreach (SheetPathService::getTouched($sheet->traces(0), [[$box[0], $box[1]], [$box[2], $box[3]]]) as $edge) {
            $sheet->removeTrace($edge);
        }
    }

    /**
     * Сжать блок до заданного размера; линии дотягиваются до нового края по
     * бывшему блоку, где чужого нет.
     *
     * @param array<string, array{int, int}> $edges
     */
    private function shrink(LayeredSheet $sheet, int $vertex, PadSize $size, array $edges): void
    {
        $old = $sheet->pads()[$vertex];

        if ($old[2] - $old[0] < $size->width + 1e-6 && $old[3] - $old[1] < $size->height + 1e-6) {
            return;
        }

        $exits = $this->getExits($sheet, $vertex, $edges);
        [$left, $right] = $this->narrow($old[0], $old[2], $size->width, $exits[1]);
        [$top, $bottom] = $this->narrow($old[1], $old[3], $size->height, $exits[0]);
        $new = [$left, $top, $right, $bottom];
        $sheet->putPad($vertex, $new);

        foreach ($sheet->traces(0) as $edge => $points) {
            foreach ([0, 1] as $end) {
                if ($edges[$edge][$end] !== $vertex) {
                    continue;
                }

                $index = $end === 0 ? 0 : count($points) - 1;
                $next = $points[$end === 0 ? 1 : $index - 1];
                $axis = $points[$index][1] === $next[1] ? 0 : 1;
                $side = 1 - $axis;

                if ($points[$index][$side] < $new[$side] || $points[$index][$side] > $new[$side + 2]) {
                    $sheet->removeTrace($edge);

                    continue 2;
                }

                $rim = $next[$axis] < $points[$index][$axis] ? $new[$axis] : $new[$axis + 2];
                $points[$index] = $axis === 0 ? [$rim, $next[1]] : [$next[0], $rim];
                $sheet->putTrace(0, $edge, $points);
            }
        }
    }

    /**
     * Где линии сходят с блока: с боковых сторон — высоты, с остальных —
     * места по ширине.
     *
     * @param array<string, array{int, int}> $edges
     *
     * @return array{list<float>, list<float>}
     */
    private function getExits(LayeredSheet $sheet, int $vertex, array $edges): array
    {
        $exits = [[], []];

        foreach ($sheet->traces(0) as $edge => $points) {
            foreach ([0, 1] as $end) {
                if ($edges[$edge][$end] === $vertex) {
                    $index = $end === 0 ? 0 : count($points) - 1;
                    $axis = $points[$index][1] === $points[$end === 0 ? 1 : $index - 1][1] ? 0 : 1;
                    $exits[$axis][] = $points[$index][1 - $axis];
                }
            }
        }

        return $exits;
    }

    /**
     * Отрезок нужной длины внутри прежнего, в который попадает больше всего
     * выходов; из равных — ближе к середине.
     *
     * @param list<float> $exits
     *
     * @return array{float, float}
     */
    private function narrow(float $low, float $high, float $size, array $exits): array
    {
        $middle = ($low + $high - $size) / 2;
        $best = [$middle, $middle + $size];

        if ($size >= $high - $low) {
            return $best;
        }

        $most = -1;
        $starts = [$middle];

        // Край стоит чуть дальше крайнего выхода: с угла линии не сходят.
        foreach ($exits as $exit) {
            array_push($starts, $exit - self::CORNER, $exit + self::CORNER - $size);
        }

        foreach ($starts as $start) {
            $start = max($low, min($high - $size, $start));
            $count = count(array_filter($exits, static fn (float $exit): bool => $exit >= $start && $exit <= $start + $size));

            if ($count > $most || ($count === $most && abs($start - $middle) < abs($best[0] - $middle))) {
                [$most, $best] = [$count, [$start, $start + $size]];
            }
        }

        return $best;
    }

    /**
     * Точки сетки становятся маленькими площадками, а линии отступают до их
     * края.
     */
    private function toSheet(OrthogonalDrawing $drawing): LayeredDrawing
    {
        $scale = static fn (Point2D $point, float $shift = 0.0): Point2D => new Point2D($point->x * self::CELL + $shift, $point->y * self::CELL + $shift);
        $pads = $traces = [];

        foreach ($drawing->vertexes as $vertex => $point) {
            [$low, $high] = $drawing->boxes[$vertex] ?? [$point, $point];
            $pads[$vertex] = [$scale($low, -0.5), $scale($high, 0.5)];
        }

        foreach ($drawing->edges as $edge => $points) {
            $points = array_map(static fn (Point2D $point): Point2D => $scale($point), $points);
            $last = count($points) - 1;
            $traces[$edge] = [$this->step($points[0], $points[1]), ...array_slice($points, 1, -1), $this->step($points[$last], $points[$last - 1])];
        }

        return new LayeredDrawing(array_map(static fn (Point2D $point): Point2D => $scale($point), $drawing->vertexes), $pads, [$traces]);
    }

    /**
     * На полшага к следующей точке: там край площадки.
     */
    private function step(Point2D $from, Point2D $to): Point2D
    {
        return new Point2D($from->x + 0.5 * ($to->x <=> $from->x), $from->y + 0.5 * ($to->y <=> $from->y));
    }

    private function toDrawing(LayeredSheet $sheet): OrthogonalDrawing
    {
        $drawing = $sheet->toDrawing();
        $edges = $drawing->layers[0] ?? [];

        return new OrthogonalDrawing(
            $drawing->vertexes,
            $edges,
            array_sum(array_map(static fn (array $points): int => max(0, count($points) - 2), $edges)),
            $drawing->pads,
        );
    }

    /**
     * @param array<int, array<int, true>> $connections
     * @param array<int, PadSize> $sizes
     *
     * @return array<int, PadSize>
     */
    private function getSizes(array $connections, array $sizes): array
    {
        $result = [];

        foreach (array_keys($connections) as $vertex) {
            $result[$vertex] = $sizes[$vertex] ?? new PadSize(1, 1);
        }

        return $result;
    }

    /**
     * @param array<int, array<int, true>> $connections
     *
     * @return array<string, array{int, int}>
     */
    private function getEdges(array $connections): array
    {
        $edges = [];

        foreach ($connections as $a => $neighbours) {
            foreach (array_keys($neighbours) as $b) {
                if ($a < $b) {
                    $edges[$a.'-'.$b] = [$a, $b];
                }
            }
        }

        return $edges;
    }
}
