<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

/**
 * Порядок проводов в трассах, когда без пересечений не обойтись.
 *
 * Пересекаются провода только в развилках: в трассе они лежат рядом. Каждый
 * провод по очереди вынимается и кладётся заново туда, где он пересекает
 * меньше всего остальных, — места в трассах вдоль его дороги выбираются
 * сразу все. Так, пока хоть одному есть куда лечь лучше. Порядок
 * без пересечений улучшать некуда, он остаётся как есть.
 */
final readonly class WireOrderService
{
    /** Пересечение. */
    private const int CROSSING = 1000;

    /**
     * Добавка, если оба провода и пришли, и ушли вместе: такое пересечение
     * пологое, его лучше сдвинуть туда, где провода расходятся.
     */
    private const int FLAT = 1;

    /**
     * @param array<string, non-empty-list<int>> $routes
     * @param array<string, array{int, int, list<string>}> $bundles трасса «a-b» => концы и провода слева
     *     направо, если смотреть от a к b
     * @param array<int, list<int>> $around узел => соседи по часовой стрелке
     *
     * @return array<string, array{int, int, list<string>}>
     */
    public function order(array $routes, array $bundles, array $around): array
    {
        $through = [];

        foreach ($routes as $edge => $route) {
            for ($i = 1; $i < count($route) - 1; $i++) {
                $through[$route[$i]][$edge] = [$route[$i - 1], $route[$i + 1]];
            }
        }

        do {
            $better = false;

            foreach ($routes as $edge => $route) {
                $places = [];

                for ($i = 1; $i < count($route); $i++) {
                    $key = self::key($route[$i - 1], $route[$i]);
                    [$a, $b, $edges] = $bundles[$key];
                    $places[] = $place = (int) array_search($edge, $edges, true);
                    array_splice($edges, $place, 1);
                    $bundles[$key] = [$a, $b, $edges];
                }

                $costs = $this->getCosts($edge, $route, $bundles, $around, $through);
                $before = 0;

                foreach ($costs as $i => $table) {
                    $before += $table[$places[$i]][$places[$i + 1]];
                }

                if ($before > 0) {
                    [$cost, $best] = $this->getBest($costs);

                    if ($cost < $before) {
                        $places = $best;
                        $better = true;
                    }
                }

                foreach ($places as $i => $place) {
                    $key = self::key($route[$i], $route[$i + 1]);
                    [$a, $b, $edges] = $bundles[$key];
                    array_splice($edges, $place, 0, [$edge]);
                    $bundles[$key] = [$a, $b, $edges];
                }
            }
        } while ($better);

        return $bundles;
    }

    /**
     * Сколько стоит в каждой развилке перейти с места на место.
     *
     * @param non-empty-list<int> $route
     * @param array<string, array{int, int, list<string>}> $bundles
     * @param array<int, list<int>> $around
     * @param array<int, array<string, array{int, int}>> $through
     *
     * @return list<non-empty-list<non-empty-list<int>>>
     */
    private function getCosts(string $edge, array $route, array $bundles, array $around, array $through): array
    {
        $result = [];

        for ($i = 1; $i < count($route) - 1; $i++) {
            [$from, $node, $to] = [$route[$i - 1], $route[$i], $route[$i + 1]];
            $starts = [];
            $places = [];
            $total = 0;

            foreach ($around[$node] as $other) {
                $starts[$other] = $total;

                foreach (self::look($bundles, $node, $other) as $wire) {
                    $places[$other][$wire] = $total++;
                }
            }

            $others = [];

            foreach ($through[$node] as $wire => [$a, $b]) {
                if ($wire !== $edge) {
                    $others[] = [
                        $places[$a][$wire],
                        $places[$b][$wire],
                        self::CROSSING + (($a === $from && $b === $to) || ($a === $to && $b === $from) ? self::FLAT : 0),
                    ];
                }
            }

            $table = [];

            foreach (self::slots($bundles, $node, $from, $starts[$from]) as $slot) {
                $row = [];

                foreach (self::slots($bundles, $node, $to, $starts[$to]) as $next) {
                    [$low, $high] = [min($slot, $next), max($slot, $next)];
                    $cost = 0;

                    foreach ($others as [$a, $b, $price]) {
                        if (($a >= $low && $a < $high) !== ($b >= $low && $b < $high)) {
                            $cost += $price;
                        }
                    }

                    $row[] = $cost;
                }

                $table[] = $row;
            }

            $result[] = $table;
        }

        return $result;
    }

    /**
     * @param list<non-empty-list<non-empty-list<int>>> $costs
     *
     * @return array{int, list<int>}
     */
    private function getBest(array $costs): array
    {
        $cost = array_fill(0, count($costs[0] ?? [0]), 0);
        $previous = [];

        foreach ($costs as $table) {
            $next = [];
            $from = [];

            foreach ($table as $place => $row) {
                foreach ($row as $target => $price) {
                    if (! isset($next[$target]) || $cost[$place] + $price < $next[$target]) {
                        $next[$target] = $cost[$place] + $price;
                        $from[$target] = $place;
                    }
                }
            }

            $cost = $next;
            $previous[] = $from;
        }

        $best = min($cost);
        $place = (int) array_search($best, $cost, true);
        $places = [$place];

        foreach (array_reverse($previous) as $from) {
            $place = $from[$place];
            array_unshift($places, $place);
        }

        return [$best, $places];
    }

    /**
     * Просветы между проводами трассы по порядку от a к b: место в круге,
     * перед которым ляжет провод.
     *
     * @param array<string, array{int, int, list<string>}> $bundles
     *
     * @return non-empty-list<int>
     */
    private static function slots(array $bundles, int $node, int $other, int $start): array
    {
        $slots = range($start, $start + count($bundles[self::key($node, $other)][2]));

        return $node < $other ? $slots : array_reverse($slots);
    }

    /**
     * Провода трассы слева направо, если смотреть из узла: это же
     * и порядок по часовой стрелке вокруг него.
     *
     * @param array<string, array{int, int, list<string>}> $bundles
     *
     * @return list<string>
     */
    private static function look(array $bundles, int $node, int $other): array
    {
        $edges = $bundles[self::key($node, $other)][2];

        return $node < $other ? $edges : array_reverse($edges);
    }

    private static function key(int $a, int $b): string
    {
        return min($a, $b).'-'.max($a, $b);
    }
}
