<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\ValueObjects\Edge;
use EugeneErg\Graphs\ValueObjects\Embedding;
use LogicException;

/**
 * Укладка из набора граней: порядок рёбер вокруг вершин и обходы граней.
 *
 * Координат тут нет, и они не нужны: порядок вокруг вершины записан
 * в самих гранях. Раньше он читался по углам из готового рисунка, и ради
 * него считалась вся укладка вместе с расслаблением, чтобы тут же её
 * выбросить.
 */
final readonly class EmbeddingService
{
    /**
     * Грани приходят из `PlanarService`: у склеенного графа, со связками,
     * и без общего направления — обход каждой мог пойти в любую сторону.
     * Сначала все обходы поворачиваются согласованно: ребро лежит в двух
     * гранях, и если в обеих грань слева, проходят его навстречу друг
     * другу. Тогда угол грани «пришли из `a`, ушли в `b`» говорит, что
     * против часовой стрелки сразу за `b` стоит `a`, и такие пары
     * складываются в порядок вокруг вершины. Связки из него
     * вычёркиваются: порядок остальных от этого не меняется.
     *
     * Внешняя грань обходится навстречу своей записи: в рисунке
     * `PlanarService` кладёт её на окружность по порядку, и так укладка
     * выходит той же, а не зеркальной.
     *
     * @param Edge[] $faces внутренние грани
     * @param array<int, array<int, mixed>> $connections рёбра одного связного куска, без связок
     */
    public function fromFaces(Edge $outer, array $faces, array $connections): Embedding
    {
        $walks = $this->orient([
            array_reverse(array_values($outer->vertexes)),
            ...array_map(static fn (Edge $face): array => array_values($face->vertexes), array_values($faces)),
        ]);
        $following = [];

        foreach ($walks as $walk) {
            foreach ($walk as $index => $vertex) {
                $following[$vertex][$walk[($index + 1) % count($walk)]] = $walk[($index ?: count($walk)) - 1];
            }
        }

        $rotation = [];

        foreach ($connections as $vertex => $neighbours) {
            $rotation[$vertex] = array_values(array_filter(
                $this->getRound($following[$vertex] ?? [], (int) array_key_first($neighbours)),
                static fn (int $neighbour): bool => isset($neighbours[$neighbour]),
            ));

            if (count($rotation[$vertex]) !== count($neighbours)) {
                throw new LogicException(sprintf('Грани вокруг вершины %d не складываются в круг.', $vertex));
            }
        }

        // Внешняя грань без связок — та, в которую попал любой её угол.
        // Угол лежит против часовой стрелки от своего уходящего ребра; если
        // это связка, он сливается с соседним — по часовой стрелке.
        $corner = $walks[0][0];
        $next = $walks[0][1 % count($walks[0])];
        $round = $this->getRound($following[$corner], $next);

        while (! isset($connections[$corner][$next])) {
            $next = array_pop($round) ?? throw new LogicException(sprintf('У вершины %d нет рёбер.', $corner));
        }

        return $this->fromRotation($rotation, $corner, $next);
    }

    /**
     * Грани по порядку рёбер вокруг вершин: пришли в вершину по ребру,
     * уходим по следующему по часовой стрелке от него — тогда грань всё
     * время слева.
     *
     * @param array<int, list<int>> $rotation вершина => соседи против часовой стрелки
     * @param int $from полуребро, слева от которого внешняя грань
     * @param int $to
     */
    public function fromRotation(array $rotation, int $from, int $to): Embedding
    {
        $position = array_map(array_flip(...), $rotation);
        $used = [];
        $faces = [];

        foreach ($rotation as $start => $order) {
            foreach ($order as $neighbour) {
                if (isset($used[$start][$neighbour])) {
                    continue;
                }

                $walk = [];
                [$a, $b] = [$start, $neighbour];

                while (! isset($used[$a][$b])) {
                    $used[$a][$b] = count($faces);
                    $walk[] = $a;
                    // У вершины b следующее после a по часовой стрелке —
                    // предыдущее против: грань остаётся слева.
                    $around = $rotation[$b];
                    [$a, $b] = [$b, $around[($position[$b][$a] - 1 + count($around)) % count($around)]];
                }

                $faces[] = $walk;
            }
        }

        return new Embedding($rotation, $faces, $used[$from][$to]);
    }

    /**
     * Повернуть обходы согласованно с первым.
     *
     * @param non-empty-list<list<int>> $walks
     *
     * @return non-empty-list<list<int>>
     */
    private function orient(array $walks): array
    {
        $owners = [];

        foreach ($walks as $face => $walk) {
            foreach ($walk as $index => $vertex) {
                $next = $walk[($index + 1) % count($walk)];
                $owners[min($vertex, $next)][max($vertex, $next)][] = [$face, $vertex < $next];
            }
        }

        $flipped = [0 => false];
        $queue = [0];

        while (null !== $face = array_shift($queue)) {
            $walk = $walks[$face];

            foreach ($walk as $index => $vertex) {
                $next = $walk[($index + 1) % count($walk)];
                $forward = ($vertex < $next) !== $flipped[$face];

                foreach ($owners[min($vertex, $next)][max($vertex, $next)] as [$other, $direction]) {
                    if (! isset($flipped[$other])) {
                        $flipped[$other] = $direction === $forward;
                        $queue[] = $other;
                    }
                }
            }
        }

        foreach ($walks as $face => $walk) {
            if ($flipped[$face] ?? false) {
                $walks[$face] = array_reverse($walk);
            }
        }

        return $walks;
    }

    /**
     * Соседи вершины против часовой стрелки, начиная с данного.
     *
     * @param array<int, int> $following сосед => следующий за ним
     *
     * @return list<int>
     */
    private function getRound(array $following, int $start): array
    {
        $result = [];
        $neighbour = $start;

        do {
            $result[] = $neighbour;
            $neighbour = $following[$neighbour] ?? $start;
        } while ($neighbour !== $start && count($result) <= count($following));

        return $result;
    }
}
