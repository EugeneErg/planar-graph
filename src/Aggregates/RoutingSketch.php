<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Aggregates;

use EugeneErg\Graphs\ValueObjects\Point2D;

/**
 * Топологический эскиз слоя: дорожки без координат.
 *
 * Плоскость режется прямыми через края всех площадок на прямоугольные
 * клетки; площадка — клетки внутри неё. Дорожка — это не точки, а
 * последовательность сторон клеток, которые она пересекает, и на каждой
 * стороне известен порядок пересечений. Внутри свободной клетки дорожка —
 * хорда между двумя точками её края; хорды одной клетки не пересекаются.
 * Места на стороне не кончается никогда: новое пересечение просто встаёт
 * между соседними, — поэтому на эскизе не бывает «проход перегорожен»,
 * а сколько места нужно на самом деле, считается потом, по готовому эскизу.
 *
 * Сторона — ключ «h:i:j» (горизонтальная, от узла (i, j) к (i+1, j)) или
 * «v:i:j» (вертикальная, от (i, j) к (i, j+1)). Пересечения на стороне
 * идут от младшего конца к старшему. Щель — место между пересечениями:
 * «сторона:номер», где номер — сколько пересечений до неё.
 */
final class RoutingSketch
{
    /** @var list<float> */
    public readonly array $xs;

    /** @var list<float> */
    public readonly array $ys;

    /** @var array<string, int> клетка «i:j» => чья площадка */
    private array $pad = [];

    /** @var array<int, array{int, int, int, int}> площадка => i0, j0, i1, j1 (клетки включительно) */
    private array $padCells = [];

    /** @var array<string, list<int>> сторона => пересечения по порядку */
    private array $crossings = [];

    /** @var array<int, array{string, string}> пересечение => [дорожка, сторона] */
    private array $crossing = [];

    /** @var array<string, list<array{int, int}>> клетка => хорды */
    private array $chords = [];

    /** @var array<string, array{int, int}> «p:q» соседних пересечений дорожки => клетка хорды */
    private array $chordCell = [];

    /** @var array<string, list<int>> дорожка => пересечения от начала к концу */
    private array $traces = [];

    private int $next = 0;

    /**
     * @param array<int, array{Point2D, Point2D}> $pads площадки: нижний левый и верхний правый углы
     * @param array{float, float, float, float} $frame рамка: minX, minY, maxX, maxY
     */
    public function __construct(array $pads, array $frame)
    {
        $xs = [$frame[0], $frame[2]];
        $ys = [$frame[1], $frame[3]];

        foreach ($pads as [$low, $high]) {
            array_push($xs, $low->x, $high->x);
            array_push($ys, $low->y, $high->y);
        }

        $xs = array_values(array_unique($xs, SORT_REGULAR));
        $ys = array_values(array_unique($ys, SORT_REGULAR));
        sort($xs);
        sort($ys);
        $this->xs = $xs;
        $this->ys = $ys;
        $column = array_flip(array_map('strval', $xs));
        $row = array_flip(array_map('strval', $ys));

        foreach ($pads as $vertex => [$low, $high]) {
            $cells = [
                $column[(string) $low->x],
                $row[(string) $low->y],
                $column[(string) $high->x] - 1,
                $row[(string) $high->y] - 1,
            ];
            $this->padCells[$vertex] = $cells;

            for ($i = $cells[0]; $i <= $cells[2]; $i++) {
                for ($j = $cells[1]; $j <= $cells[3]; $j++) {
                    $this->pad[$i.':'.$j] = $vertex;
                }
            }
        }
    }

    /**
     * Края площадки против часовой стрелки: стороны и в какую сторону по
     * ним идёт обход (true — от младшего конца к старшему).
     *
     * @return list<array{string, bool}>
     */
    public function padRim(int $vertex): array
    {
        [$i0, $j0, $i1, $j1] = $this->padCells[$vertex];
        $rim = [];

        for ($i = $i0; $i <= $i1; $i++) {
            $rim[] = ['h:'.$i.':'.$j0, true];
        }

        for ($j = $j0; $j <= $j1; $j++) {
            $rim[] = ['v:'.($i1 + 1).':'.$j, true];
        }

        for ($i = $i1; $i >= $i0; $i--) {
            $rim[] = ['h:'.$i.':'.($j1 + 1), false];
        }

        for ($j = $j1; $j >= $j0; $j--) {
            $rim[] = ['v:'.$i0.':'.$j, false];
        }

        return $rim;
    }

    /**
     * Края клетки против часовой стрелки — так же, как у площадки.
     *
     * @return list<array{string, bool}>
     */
    public function cellRim(int $i, int $j): array
    {
        return [['h:'.$i.':'.$j, true], ['v:'.($i + 1).':'.$j, true], ['h:'.$i.':'.($j + 1), false], ['v:'.$i.':'.$j, false]];
    }

    /**
     * Две клетки по обе стороны стороны: [младшая, старшая] — ниже и выше
     * для горизонтальной, левее и правее для вертикальной. Клетки вне
     * рамки — null.
     *
     * @return array{array{int, int}|null, array{int, int}|null}
     */
    public function sideCells(string $side): array
    {
        [$kind, $i, $j] = explode(':', $side);
        $i = (int) $i;
        $j = (int) $j;
        $low = $kind === 'h' ? [$i, $j - 1] : [$i - 1, $j];
        $high = [$i, $j];

        return [$this->isCell(...$low) ? $low : null, $this->isCell(...$high) ? $high : null];
    }

    public function isCell(int $i, int $j): bool
    {
        return $i >= 0 && $j >= 0 && $i < count($this->xs) - 1 && $j < count($this->ys) - 1;
    }

    public function padOf(int $i, int $j): ?int
    {
        return $this->pad[$i.':'.$j] ?? null;
    }

    /**
     * @return list<int>
     */
    public function crossingsOf(string $side): array
    {
        return $this->crossings[$side] ?? [];
    }

    public function traceOf(int $crossing): string
    {
        return $this->crossing[$crossing][0];
    }

    /**
     * Щели края по обходу (площадки или клетки): «сторона:номер» по порядку.
     *
     * @param list<array{string, bool}> $rim
     *
     * @return list<string>
     */
    public function gaps(array $rim): array
    {
        $gaps = [];

        foreach ($rim as [$side, $forward]) {
            $count = count($this->crossings[$side] ?? []);

            for ($step = 0; $step <= $count; $step++) {
                $gaps[] = $side.':'.($forward ? $step : $count - $step);
            }
        }

        return $gaps;
    }

    /**
     * Пересечения края по обходу: [пересечение, его место в списке щелей]
     * — пересечение стоит между щелью с этим номером и следующей.
     *
     * @param list<array{string, bool}> $rim
     *
     * @return list<int>
     */
    public function rimCrossings(array $rim): array
    {
        $result = [];

        foreach ($rim as [$side, $forward]) {
            $list = $this->crossings[$side] ?? [];
            array_push($result, ...($forward ? $list : array_reverse($list)));
        }

        return $result;
    }

    /**
     * Лежат ли две щели края клетки в одной её области: ни одна хорда
     * клетки их не разделяет.
     */
    public function sameRegion(int $i, int $j, string $a, string $b): bool
    {
        $chords = $this->chords[$i.':'.$j] ?? [];

        if ($chords === []) {
            return true;
        }

        $position = $this->getPositions($i, $j);
        $gapA = $position['g'][$a];
        $gapB = $position['g'][$b];

        foreach ($chords as [$p, $q]) {
            $from = min($position['c'][$p], $position['c'][$q]);
            $to = max($position['c'][$p], $position['c'][$q]);

            // Хорда между пересечениями «from» и «to»: щель внутри дуги,
            // если она после «from» и не после «to».
            if (($gapA > $from && $gapA <= $to) !== ($gapB > $from && $gapB <= $to)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Проложить дорожку через щели: на каждой щели встаёт новое
     * пересечение, в каждой пройденной клетке — хорда.
     *
     * @param list<array{string, array{int, int}|null}> $path щели и клетка за ними (null — за последней)
     */
    public function addTrace(string $trace, array $path): void
    {
        // Сначала щели в устойчивые ссылки «после пересечения», чтобы
        // вставки на одной стороне не сдвигали друг друга.
        $anchors = [];

        foreach ($path as [$gap]) {
            [$kind, $i, $j, $index] = explode(':', $gap);
            $side = $kind.':'.$i.':'.$j;
            $list = $this->crossings[$side] ?? [];
            $anchors[] = [$side, (int) $index === 0 ? null : ($list[(int) $index - 1] ?? null)];
        }

        $ids = [];

        foreach ($anchors as [$side, $after]) {
            $list = $this->crossings[$side] ?? [];
            $at = $after === null ? 0 : array_search($after, $list, true) + 1;
            $id = $this->next++;
            array_splice($list, (int) $at, 0, [$id]);
            $this->crossings[$side] = $list;
            $this->crossing[$id] = [$trace, $side];
            $ids[] = $id;
        }

        foreach ($path as $index => [, $cell]) {
            if ($cell !== null && isset($ids[$index + 1])) {
                $this->chords[$cell[0].':'.$cell[1]][] = [$ids[$index], $ids[$index + 1]];
                $this->chordCell[$ids[$index].':'.$ids[$index + 1]] = $cell;
            }
        }

        $this->traces[$trace] = $ids;
    }

    /**
     * Длина всех дорожек на эскизе по точкам пересечений — чтобы сравнивать
     * эскизы одного слоя между собой.
     */
    public function length(): float
    {
        $length = 0.0;

        foreach ($this->traces as $ids) {
            for ($k = 0; $k + 1 < count($ids); $k++) {
                $a = $this->crossingPoint($ids[$k]);
                $b = $this->crossingPoint($ids[$k + 1]);
                $length += abs($a->x - $b->x) + abs($a->y - $b->y);
            }
        }

        return $length;
    }

    /**
     * Снять дорожку с эскиза: её пересечения и хорды исчезают, две грани,
     * которые она разделяла, сливаются в одну.
     */
    public function removeTrace(string $trace): void
    {
        $ids = $this->traces[$trace] ?? [];

        for ($k = 0; $k + 1 < count($ids); $k++) {
            $pair = $ids[$k].':'.$ids[$k + 1];
            $cell = $this->chordCell[$pair];
            $key = $cell[0].':'.$cell[1];
            $this->chords[$key] = array_values(array_filter(
                $this->chords[$key],
                static fn (array $chord): bool => $chord !== [$ids[$k], $ids[$k + 1]],
            ));
            unset($this->chordCell[$pair]);
        }

        foreach ($ids as $id) {
            $side = $this->crossing[$id][1];
            $this->crossings[$side] = array_values(array_filter(
                $this->crossings[$side],
                static fn (int $crossing): bool => $crossing !== $id,
            ));
            unset($this->crossing[$id]);
        }

        unset($this->traces[$trace]);
    }

    /**
     * @return array<string, list<int>>
     */
    public function traces(): array
    {
        return $this->traces;
    }

    /**
     * @return array<string, list<array{int, int}>>
     */
    public function chords(): array
    {
        return $this->chords;
    }

    /**
     * Клетка, в которой идёт хорда между соседними пересечениями дорожки.
     *
     * @return array{int, int}
     */
    public function chordCell(int $from, int $to): array
    {
        return $this->chordCell[$from.':'.$to];
    }

    public function sideOfCrossing(int $crossing): string
    {
        return $this->crossing[$crossing][1];
    }

    /**
     * Середина клетки.
     */
    public function cellCenter(int $i, int $j): Point2D
    {
        return new Point2D(($this->xs[$i] + $this->xs[$i + 1]) / 2, ($this->ys[$j] + $this->ys[$j + 1]) / 2);
    }

    /**
     * Середина щели — грубо, для оценки длины пути.
     */
    public function gapPoint(string $gap): Point2D
    {
        [$kind, $i, $j, $index] = explode(':', $gap);
        $count = count($this->crossings[$kind.':'.$i.':'.$j] ?? []);
        $t = ((int) $index + 0.5) / ($count + 1);
        [$i, $j] = [(int) $i, (int) $j];

        return $kind === 'h'
            ? new Point2D($this->xs[$i] + $t * ($this->xs[$i + 1] - $this->xs[$i]), $this->ys[$j])
            : new Point2D($this->xs[$i], $this->ys[$j] + $t * ($this->ys[$j + 1] - $this->ys[$j]));
    }

    /**
     * Точка пересечения на стороне: пересечения стоят на стороне поровну.
     */
    public function crossingPoint(int $crossing): Point2D
    {
        $side = $this->crossing[$crossing][1];
        $list = $this->crossings[$side];
        $t = ((int) array_search($crossing, $list, true) + 1) / (count($list) + 1);
        [$kind, $i, $j] = explode(':', $side);
        [$i, $j] = [(int) $i, (int) $j];

        return $kind === 'h'
            ? new Point2D($this->xs[$i] + $t * ($this->xs[$i + 1] - $this->xs[$i]), $this->ys[$j])
            : new Point2D($this->xs[$i], $this->ys[$j] + $t * ($this->ys[$j + 1] - $this->ys[$j]));
    }

    /**
     * Места пересечений и щелей края клетки по обходу: пересечение с
     * номером k стоит между щелями k и k + 1.
     *
     * @return array{c: array<int, int>, g: array<string, int>}
     */
    private function getPositions(int $i, int $j): array
    {
        $crossings = [];
        $gaps = [];
        $position = 0;

        foreach ($this->cellRim($i, $j) as [$side, $forward]) {
            $list = $this->crossings[$side] ?? [];
            $count = count($list);
            $ordered = $forward ? $list : array_reverse($list);

            for ($step = 0; $step <= $count; $step++) {
                $gaps[$side.':'.($forward ? $step : $count - $step)] = $position;

                if ($step < $count) {
                    $crossings[$ordered[$step]] = $position;
                    $position++;
                }
            }

            // Угол клетки: щель стороны кончается, следующая начинается —
            // это одно и то же место края, между ними пересечений нет.
        }

        return ['c' => $crossings, 'g' => $gaps];
    }
}
