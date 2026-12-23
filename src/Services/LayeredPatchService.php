<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\Aggregates\LayeredSheet;
use EugeneErg\Graphs\ValueObjects\Orthogonal\LayeredDrawing;
use EugeneErg\Graphs\ValueObjects\Orthogonal\PadSize;
use EugeneErg\Graphs\ValueObjects\Point2D;
use InvalidArgumentException;

/**
 * Правка готовой платы: перекладывается только то, чего правка касается.
 *
 * Сдвинули площадку — заново ищутся её дорожки и те, на которые она встала.
 * Остальное не считается вовсе и поэтому не прыгает. Каждой дорожке по
 * очереди: свободный путь в любом из слоёв; нет — самый дешёвый путь
 * поперёк чужих, а перейдённые перекладываются следом; дорожке, которую
 * снимали уже не раз, пересечь остальных всё дороже, поэтому спор за место
 * кончается. Не договорились — рисунок раздвигается полосой, а если
 * и раздвигать негде, добавляется слой.
 *
 * Рисунок верен всегда, но не так хорош, как разложенный целиком: после
 * многих правок стоит разложить заново (`LayeredLayoutService`).
 *
 * @phpstan-import-type Box from LayeredSheet
 * @phpstan-import-type Route from SheetPathService
 */
final readonly class LayeredPatchService
{
    /** Во сколько шагов обходится пересечь дорожку, которую ещё не снимали. */
    private const float CROSSING = 30.0;

    /** Крюк больше этого стоит того, чтобы подвинуть других. */
    private const float DETOUR = 1.5;

    /** Щель, через которую дорожка ещё протискивается, если потом раздвинуть. */
    private const float SQUEEZE = 0.02;

    /** Столько раз на каждую задетую дорожку можно снять чужую. */
    private const int ROUNDS = 3;

    public function __construct(private SheetPathService $paths, private PadSizeService $padSize)
    {
    }

    /**
     * @param array<int, array<int, true>> $connections граф после правки
     * @param array<int, Point2D> $places середины площадок, которые сдвинули
     *     или добавили, в единицах рисунка
     * @param array<int, PadSize> $sizes размеры площадок; новой без размера
     *     достаётся два шага на два
     */
    public function patch(LayeredDrawing $drawing, array $connections, array $places = [], array $sizes = []): LayeredDrawing
    {
        if (array_diff_key($places, $connections) !== [] || array_diff_key($connections, $drawing->pads, $places) !== []) {
            throw new InvalidArgumentException('Места нужны каждой новой вершине, и только вершинам графа.');
        }

        $sheet = new LayeredSheet($drawing);
        $pads = $sheet->pads();

        foreach (array_diff_key($pads, $connections) + array_intersect_key($pads, $places) as $vertex => $_) {
            $sheet->removePad($vertex);
        }

        $edges = [];

        foreach ($connections as $a => $neighbours) {
            foreach (array_keys($neighbours) as $b) {
                if ($a < $b) {
                    $edges[$a.'-'.$b] = [$a, $b];
                }
            }
        }

        // Дорожки сдвинутых площадок и снятых рёбер уходят сразу: под ними
        // новой площадке искать место не нужно.
        for ($layer = 0; $layer < $sheet->countLayers(); $layer++) {
            foreach (array_keys($sheet->traces($layer)) as $edge) {
                if (! isset($edges[$edge]) || isset($places[$edges[$edge][0]]) || isset($places[$edges[$edge][1]])) {
                    $sheet->removeTrace($edge);
                }
            }
        }

        $spread = false;

        foreach ($places as $vertex => $place) {
            $size = $sizes[$vertex] ?? new PadSize(2, 2);
            $spread = $this->putPad($sheet, $vertex, [$place->x, $place->y], $size) || $spread;
        }

        $lost = $edges;

        for ($layer = 0; $layer < $sheet->countLayers(); $layer++) {
            $lost = array_diff_key($lost, $sheet->traces($layer));
        }

        $spread = $this->route($sheet, $edges, array_keys($lost)) || $spread;
        $sheet->dropEmptyLayers();
        $result = $sheet->toDrawing();

        // Полоса растягивает и площадки, через которые прошла.
        return $spread && $sizes !== [] ? $this->padSize->fit($result, $sizes) : $result;
    }

    /**
     * Поставить площадку; если места ей мало, раздвинуть соседей.
     *
     * @param array{float, float} $place
     *
     * @return bool пришлось ли раздвигать
     */
    private function putPad(LayeredSheet $sheet, int $vertex, array $place, PadSize $size): bool
    {
        $half = [$size->width / 2, $size->height / 2];
        $spread = false;

        while (true) {
            $box = [$place[0] - $half[0], $place[1] - $half[1], $place[0] + $half[0], $place[1] + $half[1]];
            $near = null;

            foreach ($sheet->pads() as $pad) {
                if (SheetPathService::isTouching(SheetPathService::grow($box, SheetPathService::CLEARANCE), $pad)) {
                    $near = $pad;

                    break;
                }
            }

            if ($near === null) {
                break;
            }

            // Раздвигается та ось, по которой до нужного просвета ближе.
            [$axis, $away, $gap] = $this->getWayOut($place, $half, $near);

            if ($away) {
                // Середина уже снаружи: полоса проходит между ней и соседом.
                $sheet->spread($axis, $place[$axis], 0, $gap);

                if ($near[$axis] < $place[$axis]) {
                    // Сосед остался, где был, — отъезжает сама площадка.
                    $place[$axis] += $gap;
                }
            } else {
                $place[$axis] += $gap;
            }

            $spread = true;
        }

        $sheet->putPad($vertex, $box);
        $this->clear($sheet, $box);

        return $spread;
    }

    /**
     * @param array{float, float} $place
     * @param array{float, float} $half
     * @param Box $near
     *
     * @return array{int<0, 1>, bool, float} ось; снаружи ли соседа середина; на сколько разойтись
     */
    private function getWayOut(array $place, array $half, array $near): array
    {
        $best = null;

        foreach ([0, 1] as $axis) {
            $need = $half[$axis] + SheetPathService::CLEARANCE;

            if ($place[$axis] <= $near[$axis]) {
                $way = [$axis, true, $need - ($near[$axis] - $place[$axis])];
            } elseif ($place[$axis] >= $near[$axis + 2]) {
                $way = [$axis, true, $need - ($place[$axis] - $near[$axis + 2])];
            } else {
                // Середина внутри соседа: выйти за ближний край, и только.
                // Прыжок сразу на весь просвет мог бы угодить в другого
                // соседа, а тот вернул бы назад.
                $low = $near[$axis] - self::SQUEEZE - $place[$axis];
                $high = $near[$axis + 2] + self::SQUEEZE - $place[$axis];
                $way = [$axis, false, abs($low) < $high ? $low : $high];
            }

            // Пока середина снаружи хоть по одной оси, внутрь лезть незачем.
            if ($best === null || [! $way[1], abs($way[2])] < [! $best[1], abs($best[2])]) {
                $best = $way;
            }
        }

        return $best;
    }

    /**
     * Снять дорожки, на которые встала площадка.
     *
     * @param Box $box
     */
    private function clear(LayeredSheet $sheet, array $box): void
    {
        for ($layer = 0; $layer < $sheet->countLayers(); $layer++) {
            foreach ($this->getTouched($sheet->traces($layer), [[$box[0], $box[1]], [$box[2], $box[3]]]) as $edge) {
                $sheet->removeTrace($edge);
            }
        }
    }

    /**
     * Проложить недостающие дорожки.
     *
     * @param array<string, array{int, int}> $edges
     * @param list<string> $lost
     *
     * @return bool пришлось ли раздвигать
     */
    private function route(LayeredSheet $sheet, array $edges, array $lost): bool
    {
        $pads = $sheet->pads();
        $distance = static fn (string $edge): float => SheetPathService::distance($pads[$edges[$edge][0]], $pads[$edges[$edge][1]]);
        usort($lost, static fn (string $x, string $y): int => [$distance($x), $x] <=> [$distance($y), $y]);
        $left = self::ROUNDS * count($lost);
        $ripped = [];
        $spread = false;

        while ($lost !== []) {
            $edge = array_shift($lost);
            [$a, $b] = $edges[$edge];
            $free = $this->getBest($sheet, $a, $b);
            $limit = self::DETOUR * $distance($edge) + self::CROSSING / 2;

            if ($free !== null && ($free['cost'] <= $limit || $left <= 0)) {
                $sheet->putTrace($free['layer'], $edge, $free['points']);

                continue;
            }

            if ($left > 0) {
                $crossing = self::CROSSING * (1 + ($ripped[$edge] ?? 0));
                $over = $this->getBest($sheet, $a, $b, crossing: $crossing, limit: $free['cost'] ?? INF);

                if ($over !== null) {
                    foreach ($this->getTouched($sheet->traces($over['layer']), $over['points']) as $other) {
                        $sheet->removeTrace($other);
                        $ripped[$other] = ($ripped[$other] ?? 0) + 1;
                        $lost[] = $other;
                        $left--;
                    }

                    $sheet->putTrace($over['layer'], $edge, $over['points']);

                    continue;
                }

                if ($free !== null) {
                    $sheet->putTrace($free['layer'], $edge, $free['points']);

                    continue;
                }
            }

            $tight = $this->getBest($sheet, $a, $b, self::SQUEEZE);

            if ($tight !== null) {
                $sheet->putTrace($tight['layer'], $edge, $tight['points']);
                $this->widen($sheet, $tight['layer'], $edge);
                $spread = true;

                continue;
            }

            $layer = $sheet->addLayer();
            $alone = $this->paths->find($sheet, $layer, $a, $b);

            if ($alone === null) {
                // Площадку заперли соседи вплотную: раздвинуть и повторить.
                $this->loosen($sheet, $a);
                $this->loosen($sheet, $b);
                $spread = true;
                $lost[] = $edge;
                $sheet->dropEmptyLayers();

                continue;
            }

            $sheet->putTrace($layer, $edge, $alone['points']);
        }

        return $spread;
    }

    /**
     * Лучший путь среди слоёв; при равной цене — слой пониже.
     *
     * @return array{cost: float, points: list<array{float, float}>, layer: int}|null
     */
    private function getBest(LayeredSheet $sheet, int $a, int $b, float $clearance = SheetPathService::CLEARANCE, float $crossing = INF, float $limit = INF): ?array
    {
        $best = null;

        for ($layer = 0; $layer < $sheet->countLayers(); $layer++) {
            $found = $this->paths->find($sheet, $layer, $a, $b, $clearance, $crossing, $best === null ? $limit : $best['cost'] - 1e-6);

            if ($found !== null) {
                $best = [...$found, 'layer' => $layer];
            }
        }

        return $best;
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
    private function getTouched(array $traces, array $points): array
    {
        $boxes = [];

        for ($index = 1; $index < count($points); $index++) {
            $boxes[] = SheetPathService::grow(self::getBox($points[$index - 1], $points[$index]), SheetPathService::CLEARANCE);
        }

        $result = [];

        foreach ($traces as $edge => $trace) {
            for ($index = 1; $index < count($trace); $index++) {
                $segment = self::getBox($trace[$index - 1], $trace[$index]);

                foreach ($boxes as $area) {
                    if (SheetPathService::isTouching($segment, $area)) {
                        $result[] = $edge;

                        continue 3;
                    }
                }
            }
        }

        return $result;
    }

    /**
     * Дорожка протиснулась в щель: раздвинуть всё, к чему она подошла ближе
     * шага.
     */
    private function widen(LayeredSheet $sheet, int $layer, string $edge): void
    {
        foreach (array_keys($sheet->traces($layer)[$edge]) as $index) {
            $points = $sheet->traces($layer)[$edge];

            if (! isset($points[$index + 1])) {
                break;
            }

            $segment = self::getBox($points[$index], $points[$index + 1]);
            $axis = $segment[0] === $segment[2] ? 0 : 1;
            $side = 1 - $axis;
            $gaps = [INF, INF];

            foreach ($sheet->traces($layer) as $other => $trace) {
                for ($k = 1; $other !== $edge && $k < count($trace); $k++) {
                    $box = self::getBox($trace[$k - 1], $trace[$k]);

                    // Рядом — значит и вдоль отрезка не дальше шага.
                    if ($box[$side] >= $segment[$side + 2] + SheetPathService::CLEARANCE || $box[$side + 2] <= $segment[$side] - SheetPathService::CLEARANCE) {
                        continue;
                    }

                    if ($box[$axis + 2] < $segment[$axis]) {
                        $gaps[0] = min($gaps[0], $segment[$axis] - $box[$axis + 2]);
                    } elseif ($box[$axis] > $segment[$axis]) {
                        $gaps[1] = min($gaps[1], $box[$axis] - $segment[$axis]);
                    }
                }
            }

            $before = max(0.0, SheetPathService::CLEARANCE - $gaps[0]);
            $after = max(0.0, SheetPathService::CLEARANCE - $gaps[1]);

            if ($before + $after > 0) {
                $sheet->spread($axis, $segment[$axis], $before, $after);
            }
        }
    }

    /**
     * Просвет вокруг площадки, чтобы с неё было куда сойти.
     */
    private function loosen(LayeredSheet $sheet, int $vertex): void
    {
        foreach ([0, 1] as $axis) {
            foreach ([$axis, $axis + 2] as $edge) {
                $line = $sheet->pads()[$vertex][$edge];
                $edge === $axis ? $sheet->spread($axis, $line, SheetPathService::CLEARANCE, 0) : $sheet->spread($axis, $line, 0, SheetPathService::CLEARANCE);
            }
        }
    }

    /**
     * @param array{float, float} $p
     * @param array{float, float} $q
     *
     * @return Box
     */
    private static function getBox(array $p, array $q): array
    {
        return [min($p[0], $q[0]), min($p[1], $q[1]), max($p[0], $q[0]), max($p[1], $q[1])];
    }
}
