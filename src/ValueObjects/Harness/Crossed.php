<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\ValueObjects\Harness;

use EugeneErg\Graphs\ValueObjects\Embedding;

/**
 * Связный граф на плоскости вместе с пересечениями: каждое пересечение —
 * невидимая вершина, поэтому укладка снова плоская.
 */
final readonly class Crossed
{
    /**
     * @param Embedding $embedding вершины графа и пересечения
     * @param array<string, non-empty-list<int>> $chains ребро «a-b» (a < b) => вершины от a к b через пересечения
     */
    public function __construct(
        public Embedding $embedding,
        public array $chains,
    ) {
    }

    /**
     * Плоский граф: пересечений нет.
     */
    public static function planar(Embedding $embedding): self
    {
        $chains = [];

        foreach ($embedding->rotation as $vertex => $around) {
            foreach ($around as $neighbour) {
                if ($vertex < $neighbour) {
                    $chains[$vertex.'-'.$neighbour] = [$vertex, $neighbour];
                }
            }
        }

        return new self($embedding, $chains);
    }

    /**
     * @return array<int, true> настоящие вершины
     */
    public function vertexes(): array
    {
        $result = [];

        foreach ($this->chains as $chain) {
            $result[$chain[0]] = true;
            $result[$chain[count($chain) - 1]] = true;
        }

        return $result;
    }

    public function crossings(): int
    {
        return count($this->embedding->rotation) - count($this->vertexes());
    }
}
