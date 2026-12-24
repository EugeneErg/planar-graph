<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\Aggregates\SliceAggregate;
use EugeneErg\Graphs\Exceptions\NotPlanarGraphException;
use EugeneErg\Graphs\ValueObjects\Obstruction;
use EugeneErg\Graphs\ValueObjects\ZeroSlice;
use Exception;

/**
 * Что в графе мешает ему лечь на плоскость.
 *
 * Из рёбер остаётся набор, который без любого из них уже плоский, а это и есть
 * подразбиение K5 или K3,3. Ищется он с конца: наименьшее начало списка рёбер,
 * которое не плоское, кончается ребром, без которого не обойтись. Оно уходит
 * в начало списка, всё после него выбрасывается, и поиск повторяется.
 * Начало находится делением пополам, поэтому проверок не по числу рёбер графа,
 * а по числу рёбер ответа.
 */
readonly class ObstructionService
{
    public function __construct(private PlanarService $planarService)
    {
    }

    /**
     * @param array<int, array<int, true>> $connections
     *
     * @return Obstruction|null null — граф плоский
     *
     * @throws Exception
     */
    public function find(array $connections): ?Obstruction
    {
        $edges = [];

        foreach ($connections as $a => $neighbours) {
            foreach (array_keys($neighbours) as $b) {
                if ($a < $b) {
                    $edges[] = [$a, $b];
                }
            }
        }

        if ($this->isPlanar($edges)) {
            return null;
        }

        $needed = 0;

        // Нужные стоят первыми. Одних их хватило — других и не нужно.
        while (true) {
            [$low, $high] = [$needed, count($edges)];

            while ($low < $high) {
                $middle = intdiv($low + $high, 2);

                if ($this->isPlanar(array_slice($edges, 0, $middle))) {
                    $low = $middle + 1;
                } else {
                    $high = $middle;
                }
            }

            if ($low === $needed) {
                break;
            }

            $edges = [$edges[$low - 1], ...array_slice($edges, 0, $low - 1)];
            $needed++;
        }

        return $this->describe(array_slice($edges, 0, $needed));
    }

    /**
     * @param list<array{int, int}> $edges
     *
     * @throws Exception
     */
    private function isPlanar(array $edges): bool
    {
        // Меньше девяти рёбер не хватит ни на K5, ни на K3,3.
        if (count($edges) < 9) {
            return true;
        }

        try {
            $this->planarService->assertPlanar($this->toConnections($edges), new SliceAggregate(new ZeroSlice()));

            return true;
        } catch (NotPlanarGraphException) {
            return false;
        }
    }

    /**
     * @param list<array{int, int}> $edges
     */
    private function describe(array $edges): Obstruction
    {
        $connections = $this->toConnections($edges);
        // Вершины посреди путей — с двумя рёбрами.
        $main = array_keys(array_filter($connections, static fn (array $neighbours): bool => count($neighbours) > 2));
        sort($main);
        $paths = $near = [];

        foreach ($main as $start) {
            foreach (array_keys($connections[$start]) as $next) {
                $path = [$start, $next];

                while (! in_array($next, $main, true)) {
                    [$before, $next] = [$path[count($path) - 2], $next];
                    $next = array_key_first(array_diff_key($connections[$next], [$before => true])) ?? $start;
                    $path[] = $next;
                }

                $near[$start][$next] = true;

                if ($start < $next) {
                    $paths[] = $path;
                }
            }
        }

        if (count($main) === 5) {
            return new Obstruction(true, $main, $paths);
        }

        $across = array_keys($near[$main[0]] ?? []);
        sort($across);

        return new Obstruction(false, [...array_values(array_diff($main, $across)), ...$across], $paths);
    }

    /**
     * @param list<array{int, int}> $edges
     *
     * @return array<int, array<int, true>>
     */
    private function toConnections(array $edges): array
    {
        $connections = [];

        foreach ($edges as [$a, $b]) {
            $connections[$a][$b] = true;
            $connections[$b][$a] = true;
        }

        return $connections;
    }
}
