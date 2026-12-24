<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Порядок блоков внутри строк, при котором связи меньше пересекаются.
 *
 * Связь через несколько строк занимает место в каждой из них: на её пути
 * встают невидимые узлы. Дальше — проходы вниз и вверх: строка сортируется по
 * середине соседей из предыдущей, потом соседние узлы меняются местами, пока
 * это убирает пересечения. Берётся лучший из увиденных порядков: точный
 * минимум — NP-трудная задача даже для двух строк.
 */
final readonly class FlowRowService
{
    /** Столько проходов подряд без улучшения — и хватит. */
    private const int IDLE = 2;

    /** С одного начала проходы застревают: на 21 схеме 54 пересечения, с нескольких — 31. */
    private const int STARTS = 30;

    /** Столько начал подряд без улучшения — и хватит. */
    private const int PATIENCE = 8;

    /**
     * @param array<int, array<int, true>> $connections
     * @param array<int, int> $ranks
     *
     * @return array{array<int, list<int>>, array<string, non-empty-list<int>>} строки сверху вниз слева направо; связь «a-b» (a < b) => узлы по одному на строку, сверху вниз
     */
    public function arrange(array $connections, array $ranks): array
    {
        [$chains, $down, $up, $rankOf] = $this->split($connections, $ranks);
        $random = new Randomizer(new Mt19937(1));
        $best = [];
        $least = PHP_INT_MAX;

        for ($start = $idle = 0; $start < self::STARTS && $least > 0 && $idle < self::PATIENCE; $start++) {
            [$count, $rows] = $this->improve($this->getFirst($rankOf, $down, $up, $start === 0 ? null : $random), $down, $up);
            $idle++;

            if ($count < $least) {
                [$least, $best, $idle] = [$count, $rows, 0];
            }
        }

        return [$best, $chains];
    }

    /**
     * @param array<int, list<int>> $rows
     * @param array<int, list<int>> $down
     * @param array<int, list<int>> $up
     *
     * @return array{int, array<int, list<int>>} сколько пересечений осталось и при каком порядке
     */
    private function improve(array $rows, array $down, array $up): array
    {
        $best = $rows;
        $least = $this->countAll($rows, $down);

        for ($pass = $idle = 0; $least > 0 && $idle < self::IDLE; $pass++) {
            $isDown = $pass % 2 === 0;

            foreach ($isDown ? range(1, count($rows) - 1) : range(count($rows) - 2, 0) as $number) {
                $rows[$number] = $this->sort($rows[$number], array_flip($rows[$isDown ? $number - 1 : $number + 1]), $isDown ? $up : $down);
            }

            // Проходы идут дальше от своего порядка, а не от подправленного: иначе они ходят по кругу.
            $idle++;
            $polished = $rows;
            $before = PHP_INT_MAX;

            for ($count = $this->countAll($rows, $down); $count < $before; $count = $this->countAll($polished, $down)) {
                $before = $count;

                if ($count < $least) {
                    [$least, $best, $idle] = [$count, $polished, 0];
                }

                $polished = $this->sift($polished, $down, $up);
            }
        }

        return [$least, $best];
    }

    /**
     * @param array<int, array<int, true>> $connections
     * @param array<int, int> $ranks
     *
     * @return array{array<string, non-empty-list<int>>, array<int, list<int>>, array<int, list<int>>, array<int, int>}
     */
    private function split(array $connections, array $ranks): array
    {
        $chains = [];
        $down = $up = array_map(static fn (): array => [], $connections);
        $next = max([0, ...array_keys($connections)]) + 1;

        foreach ($connections as $a => $others) {
            foreach (array_keys($others) as $b) {
                if ($ranks[$a] > $ranks[$b]) {
                    continue;
                }

                $chain = [$a];

                for ($rank = $ranks[$a] + 1; $rank < $ranks[$b]; $rank++) {
                    $ranks[$next] = $rank;
                    $down[$next] = $up[$next] = [];
                    $chain[] = $next++;
                }

                $chain[] = $b;
                $chains[min($a, $b).'-'.max($a, $b)] = $chain;

                for ($index = 1; $index < count($chain); $index++) {
                    $down[$chain[$index - 1]][] = $chain[$index];
                    $up[$chain[$index]][] = $chain[$index - 1];
                }
            }
        }

        return [$chains, $down, $up, $ranks];
    }

    /**
     * Первый порядок — обход в ширину: связанные оказываются рядом.
     *
     * @param array<int, int> $rankOf
     * @param array<int, list<int>> $down
     * @param array<int, list<int>> $up
     *
     * @param Randomizer|null $random чем перемешать обход; null — как связи заданы
     *
     * @return array<int, list<int>>
     */
    private function getFirst(array $rankOf, array $down, array $up, ?Randomizer $random): array
    {
        if ($random !== null) {
            foreach ($rankOf as $node => $rank) {
                [$down[$node], $up[$node]] = [$this->shuffle($down[$node], $random), $this->shuffle($up[$node], $random)];
            }

            $rankOf = array_replace(array_flip($this->shuffle(array_keys($rankOf), $random)), $rankOf);
        }

        $rows = array_fill(0, max([0, ...$rankOf]) + 1, []);
        $seen = [];
        asort($rankOf);

        foreach (array_keys($rankOf) as $start) {
            for ([$queue, $turn] = [[$start], 0]; $turn < count($queue); $turn++) {
                $node = $queue[$turn];

                if (isset($seen[$node])) {
                    continue;
                }

                $seen[$node] = true;
                $rows[$rankOf[$node]][] = $node;
                array_push($queue, ...$up[$node], ...$down[$node]);
            }
        }

        return $rows;
    }

    /**
     * @param list<int> $list
     *
     * @return list<int>
     */
    private function shuffle(array $list, Randomizer $random): array
    {
        for ($last = count($list) - 1; $last > 0; $last--) {
            $other = $random->getInt(0, $last);
            [$list[$last], $list[$other]] = [$list[$other], $list[$last]];
        }

        return array_values($list);
    }

    /**
     * @param list<int> $row
     * @param array<int, int> $place места в соседней строке
     * @param array<int, list<int>> $links
     *
     * @return list<int>
     */
    private function sort(array $row, array $place, array $links): array
    {
        $middles = [];

        foreach ($row as $index => $node) {
            $sum = 0;

            foreach ($links[$node] as $other) {
                $sum += $place[$other];
            }

            // Кому равняться не на кого, стоит, где стоял.
            $middles[$node] = [$links[$node] === [] ? $index : $sum / count($links[$node]), $index];
        }

        usort($row, static fn (int $a, int $b): int => $middles[$a] <=> $middles[$b]);

        return $row;
    }

    /**
     * Каждый узел по очереди вынимается и встаёт в своей строке туда, где
     * пересечений меньше всего. Из равных мест — дальнее: иначе узлы, которым
     * мешает третий, так и стоят друг за другом.
     *
     * @param array<int, list<int>> $rows
     * @param array<int, list<int>> $down
     * @param array<int, list<int>> $up
     *
     * @return array<int, list<int>>
     */
    private function sift(array $rows, array $down, array $up): array
    {
        foreach ($rows as $number => $row) {
            $above = array_flip($rows[$number - 1] ?? []);
            $below = array_flip($rows[$number + 1] ?? []);

            foreach ($row as $node) {
                $others = array_values(array_filter($row, static fn (int $other): bool => $other !== $node));
                $from = (int) array_search($node, $row, true);
                $costs = [0];

                foreach ($others as $index => $other) {
                    $costs[] = $costs[$index]
                        + $this->countPair($up[$other], $up[$node], $above) + $this->countPair($down[$other], $down[$node], $below)
                        - $this->countPair($up[$node], $up[$other], $above) - $this->countPair($down[$node], $down[$other], $below);
                }

                $best = $from;

                foreach ($costs as $place => $cost) {
                    if ([$cost, -abs($place - $from)] < [$costs[$best], -abs($best - $from)]) {
                        $best = $place;
                    }
                }

                array_splice($others, $best, 0, [$node]);
                $row = $others;
            }

            $rows[$number] = $row;
        }

        return $rows;
    }

    /**
     * Сколько раз пересекутся связи двух соседей, если первый стоит левее.
     *
     * @param list<int> $left
     * @param list<int> $right
     * @param array<int, int> $place
     */
    private function countPair(array $left, array $right, array $place): int
    {
        $count = 0;

        foreach ($left as $one) {
            foreach ($right as $two) {
                $count += $place[$one] > $place[$two] ? 1 : 0;
            }
        }

        return $count;
    }

    /**
     * @param array<int, list<int>> $rows
     * @param array<int, list<int>> $down
     */
    private function countAll(array $rows, array $down): int
    {
        $count = 0;

        for ($number = 1; $number < count($rows); $number++) {
            $place = array_flip($rows[$number]);
            // Дерево сумм: сколько уже проведённых связей кончаются правее.
            $sums = array_fill(0, count($place) + 1, 0);
            $total = 0;

            foreach ($rows[$number - 1] as $node) {
                $ends = array_map(static fn (int $next): int => $place[$next], $down[$node]);

                foreach ($ends as $end) {
                    $count += $total;

                    for ($index = $end + 1; $index > 0; $index -= $index & -$index) {
                        $count -= $sums[$index];
                    }
                }

                foreach ($ends as $end) {
                    $total++;

                    for ($index = $end + 1; $index <= count($place); $index += $index & -$index) {
                        $sums[$index]++;
                    }
                }
            }
        }

        return $count;
    }
}
