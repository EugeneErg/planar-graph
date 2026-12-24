<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\Aggregates\CrossedDraft;
use EugeneErg\Graphs\Aggregates\SliceAggregate;
use EugeneErg\Graphs\ValueObjects\Embedding;
use EugeneErg\Graphs\ValueObjects\Harness\Crossed;
use Exception;
use LogicException;

/**
 * Непланарный граф на одной плоскости, с пересечениями.
 *
 * Плоская часть — первый слой (`LayerService`): к нему нельзя добавить ни
 * одного ребра. Остальные рёбра вставляются по одному, каждое — через как
 * можно меньше чужих. Потом рёбра с пересечениями по очереди снимаются и
 * вставляются заново, пока пересечений становится меньше: когда все
 * остальные на месте, путь бывает короче.
 *
 * Наименьшее число пересечений не гарантируется: эта задача NP-трудна.
 */
final readonly class CrossingService
{
    public function __construct(
        private LayerService $layers,
        private PlanarService $planar,
        private EmbeddingService $embedding,
    ) {
    }

    /**
     * @param array<int, array<int, true>> $connections
     *
     * @return list<Crossed> по одному на связный кусок; вершин без рёбер здесь нет
     *
     * @throws Exception
     */
    public function cross(array $connections, SliceAggregate $slice): array
    {
        $flat = $this->layers->split($connections)[0];
        $result = [];
        // Номера пересечений не повторяют ни вершин, ни пересечений в других кусках.
        $next = max([0, ...array_keys($connections)]) + 1;

        foreach ($this->planar->connectionsToEmbeddings($flat, $slice) as $embedding) {
            $missing = [];

            foreach (array_keys($embedding->rotation) as $a) {
                foreach (array_keys(array_diff_key($connections[$a], $flat[$a])) as $b) {
                    if ($a < $b) {
                        $missing[] = [$a, $b];
                    }
                }
            }

            $part = $missing === [] ? Crossed::planar($embedding) : $this->insert($embedding, $missing, $next);
            $next = max([$next, ...array_map(static fn (int $vertex): int => $vertex + 1, array_keys($part->embedding->rotation))]);
            $result[] = $part;
        }

        return $result;
    }

    /**
     * @param list<array{int, int}> $missing
     */
    private function insert(Embedding $embedding, array $missing, int $next): Crossed
    {
        $draft = new CrossedDraft($embedding->rotation, $next);

        foreach ($missing as [$a, $b]) {
            if (! $draft->insert($a, $b)) {
                throw new LogicException(sprintf('Ребру %d-%d не нашлось пути через чужие.', $a, $b));
            }
        }

        do {
            $better = false;

            foreach (array_keys($draft->chains()) as $edge) {
                $before = $draft->countCrossings($edge);

                if ($before === 0) {
                    continue;
                }

                [$a, $b] = array_map(intval(...), explode('-', $edge));
                $candidate = clone $draft;
                $candidate->remove($edge);

                // Мост снимать нельзя: без него граф распадается, и пути нет.
                if ($candidate->insert($a, $b) && $candidate->countCrossings($edge) < $before) {
                    $draft = $candidate;
                    $better = true;
                }
            }
        } while ($better);

        return new Crossed($this->getEmbedding($draft), $draft->chains());
    }

    /**
     * Внешним становится поле, у которого больше всего настоящих вершин:
     * им снаружи просторнее, чем пересечениям.
     */
    private function getEmbedding(CrossedDraft $draft): Embedding
    {
        $rotation = $draft->rotation();
        $first = (int) array_key_first($rotation);
        $embedding = $this->embedding->fromRotation($rotation, $first, $rotation[$first][0]);
        $vertexes = (new Crossed($embedding, $draft->chains()))->vertexes();
        $counts = array_map(
            static fn (array $walk): int => count(array_intersect_key(array_flip($walk), $vertexes)),
            $embedding->faces,
        );

        return new Embedding($rotation, $embedding->faces, (int) array_search(max([0, ...$counts]), $counts, true));
    }
}
