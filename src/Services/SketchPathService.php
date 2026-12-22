<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\Aggregates\RoutingSketch;
use EugeneErg\Graphs\ValueObjects\Point2D;
use SplPriorityQueue;

/**
 * Самый дешёвый путь одной дорожки по эскизу слоя, мимо чужих площадок
 * и уже лежащих дорожек.
 */
final readonly class SketchPathService
{
    /**
     * Цена излома в длине: шаг сетки первого слоя, растянутой в
     * `LayeredLayoutService::SCALE` раз. Хорда из стороны клетки в
     * соседнюю — один излом, в ту же сторону — два, насквозь — ни одного.
     */
    private const float BEND = 4.0;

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
     * @param float $limit искать только дешевле этого
     *
     * @return array{cost: float, path: list<array{string, array{int, int}|null}>}|null
     */
    public function find(RoutingSketch $sketch, int $source, int $target, array $from, array $to, float $limit): ?array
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
            $queue->insert([$gap, $cell, 0.0], [-$sketch->distanceToPad($sketch->gapPoint($gap), $target), $order--]);
        }

        $best = null;

        while (! $queue->isEmpty()) {
            /** @var array{string, array{int, int}, float} $item */
            $item = $queue->extract();
            [$gap, $cell, $spent] = $item;
            $key = $gap.'>'.$cell[0].':'.$cell[1];

            if ($spent > ($cost[$key] ?? INF)) {
                continue;
            }

            $regions = $sketch->getRegions(...$cell);
            [$region, $here] = $regions[$gap];

            // Очередь — по цене вместе с остатком пути до площадки напрямую:
            // дальше короче уже не будет.
            if ($spent + $sketch->distanceToPad($here, $target) >= $limit) {
                break;
            }

            foreach ($regions as $next => [$other, $there]) {
                if ($other !== $region || $next === $gap) {
                    continue;
                }

                $beyond = $this->beyond($sketch, $next, $cell);

                if ($beyond === null) {
                    continue;
                }

                $pad = $sketch->padOf(...$beyond);
                $step = $spent + $this->distance($here, $there) + self::BEND * $this->bends($gap, $next);

                if ($step >= $limit) {
                    continue;
                }

                if ($pad !== null) {
                    if ($pad === $target && isset($to[$next])) {
                        $limit = $step;
                        $best = [$key, $next];
                    }

                    continue;
                }

                $nextKey = $next.'>'.$beyond[0].':'.$beyond[1];

                if ($step >= ($cost[$nextKey] ?? INF)) {
                    continue;
                }

                $cost[$nextKey] = $step;
                $previous[$nextKey] = $key;
                $queue->insert([$next, $beyond, $step], [-$step - $sketch->distanceToPad($there, $target), $order--]);
            }
        }

        return $best === null
            ? null
            : ['cost' => $limit, 'path' => [...$this->unwind($best[0], $previous), [$best[1], null]]];
    }

    /**
     * Клетка за щелью края площадки — та, что не площадка.
     *
     * @return array{int, int}|null
     */
    private function across(RoutingSketch $sketch, string $gap, int $pad): ?array
    {
        foreach ($sketch->sideCells(self::sideOf($gap)) as $cell) {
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
        [$low, $high] = $sketch->sideCells(self::sideOf($gap));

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

        return self::sideOf($from) === self::sideOf($to) ? 2 : 0;
    }

    public static function sideOf(string $gap): string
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
