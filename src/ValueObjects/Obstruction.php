<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\ValueObjects;

/**
 * Почему граф не лежит на плоскости: спрятанный в нём K5 или K3,3.
 *
 * По теореме Куратовского в непланарном графе всегда есть одно из двух: пять
 * вершин, соединённых каждая с каждой, или три и три, соединённые накрест.
 * Соединены они не обязательно рёбрами — путями, которые больше нигде не встречаются.
 */
final readonly class Obstruction
{
    /**
     * @param list<int> $vertexes пять вершин K5 или шесть у K3,3: сначала одна тройка, потом другая
     * @param list<non-empty-list<int>> $paths пути между ними: десять у K5, девять у K3,3
     */
    public function __construct(
        public bool $isComplete,
        public array $vertexes,
        public array $paths,
    ) {
    }

    public function getName(): string
    {
        return $this->isComplete ? 'K5' : 'K3,3';
    }

    /**
     * @return list<array{int, int}>
     */
    public function getEdges(): array
    {
        $edges = [];

        foreach ($this->paths as $path) {
            for ($index = 1; $index < count($path); $index++) {
                $edges[] = [min($path[$index - 1], $path[$index]), max($path[$index - 1], $path[$index])];
            }
        }

        return $edges;
    }
}
