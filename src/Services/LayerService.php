<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\Aggregates\SliceAggregate;
use EugeneErg\Graphs\Exceptions\NotPlanarGraphException;
use EugeneErg\Graphs\ValueObjects\ZeroSlice;
use Exception;

/**
 * Разложить граф по плоским слоям: в каждом слое рёбра не пересекаются,
 * а вершины у всех слоёв общие — как переходные отверстия на плате.
 *
 * Слой собирается из всех оставшихся рёбер. Поиск граней (`EdgeService`)
 * на непланарном графе останавливается на конкретном ребре: с него
 * начиналась грань, которая не легла. Это ребро уходит на следующий слой,
 * и поиск начинается заново, пока слой не станет плоским. Потом отложенные
 * рёбра пробуют вернуть по одному: ребро могло помешать лишь потому, что
 * его взяли раньше тех, что ушли после него. Что так и не вернулось,
 * становится следующим слоем, и с ним всё повторяется.
 *
 * Слоёв выходит не обязательно наименьшее число: узнать его — задача
 * NP-трудная (толщина графа).
 */
readonly class LayerService
{
    public function __construct(private PlanarService $planarService)
    {
    }

    /**
     * @param array<int, array<int, true>> $connections
     *
     * @return list<array<int, array<int, true>>> слои; в каждом все вершины
     *     графа, в том числе без рёбер этого слоя
     *
     * @throws Exception
     */
    public function split(array $connections): array
    {
        $vertexes = array_keys($connections);
        $remaining = $this->toEdges($connections);
        $layers = [];

        while ($remaining !== []) {
            $layer = $remaining;
            $deferred = [];

            while (($cause = $this->findCause($vertexes, $layer)) !== null) {
                unset($layer[$cause]);
                $deferred[$cause] = $remaining[$cause];
            }

            foreach ($deferred as $key => $edge) {
                $layer[$key] = $edge;

                if ($this->findCause($vertexes, $layer) === null) {
                    unset($deferred[$key]);
                } else {
                    unset($layer[$key]);
                }
            }

            $layers[] = $this->toConnections($vertexes, $layer);
            $remaining = $deferred;
        }

        return $layers === [] ? [$this->toConnections($vertexes, [])] : $layers;
    }

    /**
     * Ребро, на котором поиск граней остановился; null — слой плоский.
     *
     * @param int[] $vertexes
     * @param array<string, array{int, int}> $edges
     *
     * @throws Exception
     */
    private function findCause(array $vertexes, array $edges): ?string
    {
        try {
            $this->planarService->assertPlanar(
                $this->toConnections($vertexes, $edges),
                new SliceAggregate(new ZeroSlice()),
            );
        } catch (NotPlanarGraphException $exception) {
            $key = $exception->edge === null ? null : self::key(...$exception->edge);

            if ($key === null || ! isset($edges[$key])) {
                // Причина не свелась к ребру: откладываем последнее, это
                // всегда продвигает разбор.
                $key = array_key_last($edges);
            }

            return (string) $key;
        }

        return null;
    }

    /**
     * @param array<int, array<int, true>> $connections
     *
     * @return array<string, array{int, int}>
     */
    private function toEdges(array $connections): array
    {
        $edges = [];

        foreach ($connections as $a => $neighbours) {
            foreach (array_keys($neighbours) as $b) {
                $edges[self::key($a, $b)] = [min($a, $b), max($a, $b)];
            }
        }

        return $edges;
    }

    /**
     * @param int[] $vertexes
     * @param array<string, array{int, int}> $edges
     *
     * @return array<int, array<int, true>>
     */
    private function toConnections(array $vertexes, array $edges): array
    {
        $connections = array_fill_keys($vertexes, []);

        foreach ($edges as [$a, $b]) {
            $connections[$a][$b] = true;
            $connections[$b][$a] = true;
        }

        return $connections;
    }

    private static function key(int $a, int $b): string
    {
        return min($a, $b).'-'.max($a, $b);
    }
}
