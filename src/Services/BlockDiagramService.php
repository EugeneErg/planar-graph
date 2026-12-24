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
 * Если мест не задали, их выбирает ортогональный рисунок: рёбра, которым
 * плоского места нет, вставляются через как можно меньше чужих
 * (`CrossingService`), а готовое сжимается до самых коротких линий
 * (`TightenService`).
 *
 * Правка — тот же путь: перекладываются только линии, которых она коснулась.
 *
 * @phpstan-import-type Box from LayeredSheet
 */
final readonly class BlockDiagramService
{
    /** Сколько шагов в клетке ортогонального рисунка: веерам хватает места, а лишнее потом уберёт сжатие. */
    private const float CELL = 8.0;

    /** Во сколько шагов обходится пересечь чужую линию. */
    private const float CROSSING = 30.0;

    /** Просветы по очереди: следующий — только если в прежний не пройти. */
    private const array CLEARANCES = [1.0, 0.5, 0.25];

    /** Ближе к углу блока линия с него не сходит. */
    private const float CORNER = 0.5;

    /** Сколько места снаружи блока есть у веера: столько же нужно вееру блока напротив. */
    private const float FAN = (self::CELL - 2 * self::CORNER) / 2;

    /** Просвет, когда линии приходится лечь на чужую. */
    private const float SQUEEZE = 0.05;

    /** Первые линии ложились, не зная об остальных: столько раз они пробуют ещё. Второй раз не даёт уже почти ничего. */
    private const int ROUNDS = 1;

    public function __construct(
        private CrossingService $crossing,
        private OrthogonalLayoutService $orthogonal,
        private PadSizeService $padSize,
        private SheetPathService $paths,
        private TightenService $tighten,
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

        $drawing = $this->orthogonal->crossedToDrawing($connections, $this->crossing->cross($connections, $slice));
        $sizes = $this->getSizes($connections, $sizes);
        $sheet = new LayeredSheet($this->padSize->fit($this->toSheet($drawing), $sizes));
        $edges = $this->getEdges($connections);

        // У блока, от которого идёт много линий, сторона вышла длиннее, чем
        // просили. Он сжимается, а линии сходятся к нему.
        foreach ($sizes as $vertex => $size) {
            $this->shrink($sheet, $vertex, $size, $edges);
        }

        return $this->tighten->tighten($this->toDrawing($sheet), [], $sizes);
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
     * Сжать блок до заданного размера. Линии дотягиваются до нового края по
     * бывшему блоку, где чужого нет, а кому напротив края больше нет, сходятся
     * к нему веером: крайние ближе к блоку, поэтому друг друга не пересекают.
     *
     * @param array<string, array{int, int}> $edges
     */
    private function shrink(LayeredSheet $sheet, int $vertex, PadSize $size, array $edges): void
    {
        $old = $sheet->pads()[$vertex];

        if ($old[2] - $old[0] < $size->width + 1e-6 && $old[3] - $old[1] < $size->height + 1e-6) {
            return;
        }

        // Сторона => линия => где сходит; сторона: 0 и 1 — слева и справа, 2 и 3 — снизу и сверху.
        $sides = $this->getExits($sheet, $vertex, $edges);
        [$left, $right] = $this->narrow($old[0], $old[2], $size->width, array_values($sides[2] + $sides[3]));
        [$bottom, $top] = $this->narrow($old[1], $old[3], $size->height, array_values($sides[0] + $sides[1]));
        $new = [$left, $bottom, $right, $top];
        $sheet->putPad($vertex, $new);

        foreach ($sides as $side => $exits) {
            $axis = intdiv($side, 2);
            $isFar = $side % 2 === 1;
            $places = $this->squeeze($exits, $new[1 - $axis], $new[3 - $axis]);
            $levels = $this->getLevels($exits, $places);
            $step = min(1.0, self::FAN / (1 + max([0, ...$levels])));

            foreach ($exits as $edge => $exit) {
                $points = $sheet->traces(0)[$edge];
                $isBack = $edges[$edge][0] !== $vertex;
                $points = $isBack ? array_reverse($points) : $points;
                $rim = $new[$isFar ? $axis + 2 : $axis];
                $point = static fn (float $along, float $across): array => $axis === 0 ? [$along, $across] : [$across, $along];
                $start = [$point($rim, $places[$edge])];

                if (isset($levels[$edge])) {
                    $knee = $old[$isFar ? $axis + 2 : $axis] + ($isFar ? $step : -$step) * $levels[$edge];
                    array_push($start, $point($knee, $places[$edge]), $point($knee, $exit));
                }

                $points = [...$start, ...array_slice($points, 1)];
                $sheet->putTrace(0, $edge, $isBack ? array_reverse($points) : $points);
            }
        }
    }

    /**
     * Где линии сходят с блока: по сторонам.
     *
     * @param array<string, array{int, int}> $edges
     *
     * @return array{array<string, float>, array<string, float>, array<string, float>, array<string, float>}
     */
    private function getExits(LayeredSheet $sheet, int $vertex, array $edges): array
    {
        $exits = [[], [], [], []];

        foreach ($sheet->traces(0) as $edge => $points) {
            if (! in_array($vertex, $edges[$edge], true)) {
                continue;
            }

            [$point, $next] = $edges[$edge][0] === $vertex ? $points : array_reverse($points);
            $axis = $point[1] === $next[1] ? 0 : 1;
            $exits[2 * $axis + ($next[$axis] > $point[$axis] ? 1 : 0)][$edge] = $point[1 - $axis];
        }

        return $exits;
    }

    /**
     * Уместить выходы на стороне, не меняя порядка: каждый как можно ближе
     * к прежнему месту, а где шага просвета нет — теснее.
     *
     * @param array<string, float> $exits
     *
     * @return array<string, float>
     */
    private function squeeze(array $exits, float $low, float $high): array
    {
        asort($exits);
        $corner = min(self::CORNER, ($high - $low) / 4);
        [$low, $high] = [$low + $corner, $high - $corner];
        $count = count($exits);
        $gap = min(1.0, ($high - $low) / max(1, $count - 1));
        $places = [];
        $index = 0;

        foreach ($exits as $edge => $exit) {
            // Слева и справа остаётся место остальным.
            $least = $index === 0 ? $low : max($low, end($places) + $gap);
            $place = max($least, min($high - $gap * ($count - 1 - $index), $exit));
            // Сдвиг на ошибку округления — не сдвиг: прямая перестала бы быть прямой.
            $places[$edge] = abs($place - $exit) < 1e-6 ? $exit : $place;
            $index++;
        }

        return $places;
    }

    /**
     * На каком уровне от блока линия сворачивает к своему выходу; кому
     * сворачивать не надо, того здесь нет.
     *
     * @param array<string, float> $exits
     * @param array<string, float> $places
     *
     * @return array<string, int>
     */
    private function getLevels(array $exits, array $places): array
    {
        $levels = [];
        $count = 0;

        foreach ($places as $edge => $place) {
            if ($exits[$edge] < $place) {
                $levels[$edge] = ++$count;
            }
        }

        $count = 0;

        foreach (array_reverse($places, true) as $edge => $place) {
            if ($exits[$edge] > $place) {
                $levels[$edge] = ++$count;
            }
        }

        return $levels;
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
            $pads[$vertex] = [$scale($low, -self::CORNER), $scale($high, self::CORNER)];
        }

        foreach ($drawing->edges as $edge => $points) {
            $points = array_map(static fn (Point2D $point): Point2D => $scale($point), $points);
            $last = count($points) - 1;
            $traces[$edge] = [$this->step($points[0], $points[1]), ...array_slice($points, 1, -1), $this->step($points[$last], $points[$last - 1])];
        }

        return new LayeredDrawing(array_map(static fn (Point2D $point): Point2D => $scale($point), $drawing->vertexes), $pads, [$traces]);
    }

    /**
     * К следующей точке до края площадки.
     */
    private function step(Point2D $from, Point2D $to): Point2D
    {
        return new Point2D($from->x + self::CORNER * ($to->x <=> $from->x), $from->y + self::CORNER * ($to->y <=> $from->y));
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
