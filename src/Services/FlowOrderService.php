<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

/**
 * На какой строке стоит каждый блок схемы, которую читают по стрелкам.
 *
 * Сначала — очередь: блок встаёт в неё, когда перед ним встали все, от кого к
 * нему идут стрелки. Если таких нет, стрелки идут по кругу, и вперёд берётся
 * тот, от кого идёт больше, чем к нему: стрелок наверх так остаётся меньше.
 * Связь без стрелки направлена по очереди. Поэтому круга уже нет, и строки
 * считаются точно: общая длина связей в строках наименьшая.
 */
final readonly class FlowOrderService
{
    public function __construct(private MinCostFlowService $flow)
    {
    }

    /**
     * @param array<int, array<int, true>> $connections связный граф
     * @param array<int, array<int, true>> $directed стрелки: откуда => куда
     *
     * @return array<int, int> строки с нуля; у связанных блоков они всегда разные
     */
    public function getRanks(array $connections, array $directed): array
    {
        $queue = $this->getQueue($connections, $directed);
        $turn = array_flip($queue);
        $ranks = $weights = $lines = [];

        foreach ($queue as $index => $vertex) {
            $ranks[$vertex] = 0;

            foreach (array_keys($connections[$vertex]) as $other) {
                if ($turn[$other] < $index) {
                    $ranks[$vertex] = max($ranks[$vertex], $ranks[$other] + 1);
                    $lines[] = [$other, $vertex];
                }
            }
        }

        $arcs = [];

        foreach ($lines as [$from, $to]) {
            $arcs[] = [$turn[$from], $turn[$to], $ranks[$to] - $ranks[$from] - 1];
            $weights[$turn[$from]] = ($weights[$turn[$from]] ?? 0) - 1;
            $weights[$turn[$to]] = ($weights[$turn[$to]] ?? 0) + 1;
        }

        $shifts = $this->flow->getPotentials(count($queue), $weights, $arcs);

        foreach ($ranks as $vertex => $rank) {
            $ranks[$vertex] = $rank + $shifts[$turn[$vertex]];
        }

        $first = min([PHP_INT_MAX, ...$ranks]);

        return array_map(static fn (int $rank): int => $rank - $first, $ranks);
    }

    /**
     * @param array<int, array<int, true>> $connections
     * @param array<int, array<int, true>> $directed
     *
     * @return list<int>
     */
    private function getQueue(array $connections, array $directed): array
    {
        $directed = array_map(
            // Стрелка в обе стороны порядка не задаёт.
            static fn (int $from): array => array_filter($directed[$from] ?? [], static fn (int $to): bool => ! isset($directed[$to][$from]), ARRAY_FILTER_USE_KEY),
            array_combine(array_keys($connections), array_keys($connections)),
        );
        $waiting = array_fill_keys(array_keys($connections), 0);

        foreach ($directed as $targets) {
            foreach (array_keys($targets) as $to) {
                $waiting[$to]++;
            }
        }

        $queue = $met = [];

        while ($waiting !== []) {
            $best = null;
            $next = array_key_first($waiting);

            foreach ($waiting as $vertex => $count) {
                // Готовые, из них — раньше встреченные; без готовых — у кого стрелок наружу больше.
                $left = count(array_intersect_key($directed[$vertex], $waiting));
                $rate = $count === 0 ? [0, $met[$vertex] ?? PHP_INT_MAX, $vertex] : [1, $count - $left, $met[$vertex] ?? PHP_INT_MAX, $vertex];

                if ($best === null || $rate < $best) {
                    [$best, $next] = [$rate, $vertex];
                }
            }

            unset($waiting[$next]);
            $queue[] = $next;

            foreach (array_keys(array_intersect_key($directed[$next], $waiting)) as $to) {
                $waiting[$to]--;
            }

            foreach (array_keys($connections[$next]) as $other) {
                $met[$other] ??= count($queue);
            }
        }

        return $queue;
    }
}
