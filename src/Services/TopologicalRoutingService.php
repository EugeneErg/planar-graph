<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\Aggregates\RoutingSketch;
use EugeneErg\Graphs\ValueObjects\Point2D;
use LogicException;
use SplPriorityQueue;

/**
 * Топологическая трассировка верхнего слоя: сначала эскиз — с какой
 * стороны каких площадок идёт каждая дорожка, — и только потом геометрия.
 *
 * Приём из проектирования плат и микросхем (гомотопическая трассировка,
 * Лейзерсон и Мейли; эскиз из резинок в SURF, Дай и соавторы). Пока
 * дорожки искались сразу клетками сетки, решения «с какой стороны» и
 * «в какой клетке» принимались вместе, и дорожка, легшая вплотную,
 * перегораживала проход, который в плоскости есть. На эскизе места
 * не кончается (`RoutingSketch`), поэтому путь находится всегда, если он
 * есть топологически, — а топологически он есть всегда:
 *
 * - дорожка сходит с площадки на том участке края, который ей отводит
 *   укладка слоя: между выходами соседей до и после неё по кругу;
 * - сначала прокладывается остов слоя — он областей не замыкает;
 * - потом остальные рёбра: каждое по укладке лежит в одной грани уже
 *   проложенного, оба его участка края выходят в эту грань, и путь ищется
 *   по областям клеток внутри неё.
 *
 * Любую укладку можно непрерывно перенести так, чтобы вершины встали в
 * заданные точки, поэтому нужный эскиз существует всегда. Найти его не
 * удалось — значит, ошибка в коде, а не нехватка места.
 */
final readonly class TopologicalRoutingService
{
    /**
     * Цена излома в длине: шаг сетки первого слоя, растянутой в
     * `LayeredLayoutService::SCALE` раз. Хорда из стороны клетки в
     * соседнюю — один излом, в ту же сторону — два, насквозь — ни одного.
     */
    private const float BEND = 4.0;

    /**
     * @param array<int, list<int>> $rotation укладка слоя: соседи против часовой стрелки
     * @param list<array{int, int}> $order порядок рёбер: сначала остов
     * @param int $passes сколько раз переразводить все дорожки; переразводка
     *     удваивает время и на K8–K12 сокращает дорожки лишь на несколько
     *     процентов, поэтому по умолчанию её нет
     */
    public function route(RoutingSketch $sketch, array $rotation, array $order, int $passes = 0): void
    {
        $exits = [];

        foreach ($order as [$a, $b]) {
            $trace = $a.':'.$b;
            $from = $this->getArc($sketch, $rotation, $exits, $a, $b);
            $to = $this->getArc($sketch, $rotation, $exits, $b, $a);
            $path = $this->findPath($sketch, $a, $b, $from, $to);

            if ($path === null) {
                throw new LogicException(sprintf('Эскиз: ребру %d-%d не нашлось пути внутри его грани.', $a, $b));
            }

            $this->place($sketch, $exits, $trace, $a, $b, $path);
        }

        // Переразводка: дорожка снимается и кладётся заново, когда все
        // остальные уже на месте. Снятая дорожка сливает две грани в одну;
        // новая, сходящая с тех же участков краёв, делит её на те же две —
        // укладка та же, а путь теперь выбран с оглядкой на всех, а не
        // только на тех, кто лёг раньше. Старый путь среди вариантов есть,
        // поэтому новый не длиннее.
        for ($pass = 0; $pass < $passes; $pass++) {
            foreach ($order as [$a, $b]) {
                $trace = $a.':'.$b;
                $ids = $sketch->traces()[$trace];
                unset($exits[$a][$ids[0]], $exits[$b][$ids[count($ids) - 1]]);
                $sketch->removeTrace($trace);
                $path = $this->findPath(
                    $sketch,
                    $a,
                    $b,
                    $this->getArc($sketch, $rotation, $exits, $a, $b),
                    $this->getArc($sketch, $rotation, $exits, $b, $a),
                ) ?? throw new LogicException(sprintf('Эскиз: ребро %d-%d не легло обратно в свою грань.', $a, $b));
                $this->place($sketch, $exits, $trace, $a, $b, $path);
            }
        }
    }

    /**
     * @param array<int, array<int, int>> $exits
     * @param list<array{string, array{int, int}|null}> $path
     */
    private function place(RoutingSketch $sketch, array &$exits, string $trace, int $a, int $b, array $path): void
    {
        $sketch->addTrace($trace, $path);
        $ids = $sketch->traces()[$trace];
        $exits[$a][$ids[0]] = $b;
        $exits[$b][$ids[count($ids) - 1]] = $a;
    }

    /**
     * Щели края площадки `$vertex`, через которые по укладке может выйти
     * дорожка к `$neighbour`: между выходами ближайших нарисованных соседей
     * до и после него против часовой стрелки.
     *
     * @param array<int, list<int>> $rotation
     * @param array<int, array<int, int>> $exits площадка => пересечение-выход => сосед
     *
     * @return array<string, true>
     */
    private function getArc(RoutingSketch $sketch, array $rotation, array $exits, int $vertex, int $neighbour): array
    {
        $rim = $sketch->padRim($vertex);
        $drawn = $exits[$vertex] ?? [];
        $sequence = [];

        foreach ($rim as [$side, $forward]) {
            $list = $sketch->crossingsOf($side);
            $count = count($list);
            $ordered = $forward ? $list : array_reverse($list);

            for ($step = 0; $step <= $count; $step++) {
                $sequence[] = ['g', $side.':'.($forward ? $step : $count - $step)];

                if ($step < $count) {
                    $sequence[] = ['c', $ordered[$step]];
                }
            }
        }

        if (count($drawn) < 2) {
            return self::onlyGaps($sequence);
        }

        $around = $rotation[$vertex];
        $count = count($around);
        $start = (int) array_search($neighbour, $around, true);
        $byNeighbour = array_flip($drawn);
        $before = null;
        $after = null;

        for ($step = 1; $step < $count && ($before === null || $after === null); $step++) {
            $before ??= isset($byNeighbour[$around[($start - $step + $count) % $count]])
                ? $byNeighbour[$around[($start - $step + $count) % $count]]
                : null;
            $after ??= isset($byNeighbour[$around[($start + $step) % $count]])
                ? $byNeighbour[$around[($start + $step) % $count]]
                : null;
        }

        $length = count($sequence);
        $from = (int) array_search(['c', $before], $sequence, true);
        $arc = [];

        for ($index = ($from + 1) % $length; $sequence[$index] !== ['c', $after]; $index = ($index + 1) % $length) {
            $arc[] = $sequence[$index];
        }

        return self::onlyGaps($arc);
    }

    /**
     * @param list<array{string, int|string}> $items щели («g») и пересечения («c») края по обходу
     *
     * @return array<string, true>
     */
    private static function onlyGaps(array $items): array
    {
        $result = [];

        foreach ($items as [$kind, $value]) {
            if ($kind === 'g') {
                $result[(string) $value] = true;
            }
        }

        return $result;
    }

    /**
     * Путь по областям клеток от щели края одной площадки до щели края
     * другой. Состояние — щель и клетка, в которую через неё вошли; из
     * клетки можно выйти через любую щель её края в той же области.
     *
     * Цена — длина плюс изломы. Пока считалась одна длина, путь «наискосок»
     * через клетки стоил столько же, сколько по прямой с одним поворотом,
     * и дорожка выбирала лесенку: на эскизе она не длиннее, а в рисунке
     * каждая ступенька — два излома и место, которое раздвигает сетку.
     * С ценой излома на K12 дорожки втрое короче, рисунок вдвое меньше,
     * изломов на треть меньше.
     *
     * @param array<string, true> $from
     * @param array<string, true> $to
     *
     * @return list<array{string, array{int, int}|null}>|null
     */
    private function findPath(RoutingSketch $sketch, int $source, int $target, array $from, array $to): ?array
    {
        $queue = new SplPriorityQueue();
        $queue->setExtractFlags(SplPriorityQueue::EXTR_DATA);
        $cost = [];
        $previous = [];
        $order = 0;

        foreach (array_keys($from) as $gap) {
            $cell = $this->across($sketch, $gap, $source);

            if ($cell === null) {
                continue;
            }

            $key = $gap.'>'.$cell[0].':'.$cell[1];
            $cost[$key] = 0.0;
            $queue->insert([$gap, $cell, 0.0], [0.0, $order--]);
        }

        while (! $queue->isEmpty()) {
            /** @var array{string, array{int, int}, float} $item */
            $item = $queue->extract();
            [$gap, $cell, $spent] = $item;
            $key = $gap.'>'.$cell[0].':'.$cell[1];

            if ($spent > ($cost[$key] ?? INF)) {
                continue;
            }

            $here = $sketch->gapPoint($gap);

            foreach ($sketch->gaps($sketch->cellRim(...$cell)) as $next) {
                if ($next === $gap || ! $sketch->sameRegion($cell[0], $cell[1], $gap, $next)) {
                    continue;
                }

                $beyond = $this->beyond($sketch, $next, $cell);

                if ($beyond === null) {
                    continue;
                }

                $pad = $sketch->padOf(...$beyond);
                $step = $spent + $this->distance($here, $sketch->gapPoint($next)) + self::BEND * $this->bends($gap, $next);

                if ($pad !== null) {
                    if ($pad === $target && isset($to[$next])) {
                        return [...$this->unwind($key, $previous), [$next, null]];
                    }

                    continue;
                }

                $nextKey = $next.'>'.$beyond[0].':'.$beyond[1];

                if ($step >= ($cost[$nextKey] ?? INF)) {
                    continue;
                }

                $cost[$nextKey] = $step;
                $previous[$nextKey] = $key;
                $queue->insert([$next, $beyond, $step], [-$step, $order--]);
            }
        }

        return null;
    }

    /**
     * Клетка за щелью края площадки — та, что не площадка.
     *
     * @return array{int, int}|null
     */
    private function across(RoutingSketch $sketch, string $gap, int $pad): ?array
    {
        foreach ($sketch->sideCells($this->sideOf($gap)) as $cell) {
            if ($cell !== null && $sketch->padOf(...$cell) !== $pad) {
                return $cell;
            }
        }

        return null;
    }

    /**
     * Клетка по ту сторону щели от `$cell`.
     *
     * @param array{int, int} $cell
     *
     * @return array{int, int}|null
     */
    private function beyond(RoutingSketch $sketch, string $gap, array $cell): ?array
    {
        [$low, $high] = $sketch->sideCells($this->sideOf($gap));

        return $low === $cell ? $high : $low;
    }

    /**
     * Сколько изломов у хорды клетки между двумя щелями её края.
     */
    private function bends(string $from, string $to): int
    {
        if ($from[0] !== $to[0]) {
            return 1;
        }

        return $this->sideOf($from) === $this->sideOf($to) ? 2 : 0;
    }

    private function sideOf(string $gap): string
    {
        return substr($gap, 0, (int) strrpos($gap, ':'));
    }

    /**
     * @param array<string, string> $previous
     *
     * @return list<array{string, array{int, int}}>
     */
    private function unwind(string $key, array $previous): array
    {
        $path = [];

        for ($current = $key; $current !== null; $current = $previous[$current] ?? null) {
            [$gap, $cell] = explode('>', $current);
            [$i, $j] = array_map(intval(...), explode(':', $cell));
            $path[] = [$gap, [$i, $j]];
        }

        return array_reverse($path);
    }

    private function distance(Point2D $a, Point2D $b): float
    {
        return hypot($a->x - $b->x, $a->y - $b->y);
    }
}
