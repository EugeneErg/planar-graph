<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Aggregates;

use EugeneErg\Graphs\ValueObjects\Graph;

class ArticulationVertexesAggregate
{
    private int $children;

    /**
     * Каждая точка — один раз, в порядке, в каком её нашёл обход.
     *
     * @var int[]
     */
    public array $articulationVertexes;

    /** @var array<int, true> уже записанные точки */
    private array $found = [];

    /** @var int[] */
    private array $number;

    /** @var int[] */
    private array $index;

    public function __construct(public readonly Graph $graph)
    {
        $this->children = 0;
        $this->articulationVertexes = [];
        $this->number = [];
        $this->index = [];
        $this->refresh();
    }

    private function refresh(): void
    {
        $this->dfs($this->graph->vertexes[0]);

        if ($this->children > 1) {
            $this->articulationVertexes[] = $this->graph->vertexes[0];
        }
    }

    private function dfs(int $vertexA, ?int $parentVertex = null): void
    {
        $this->number[$vertexA]
            = $this->index[$vertexA]
            = $parentVertex === null ? 0 : $this->number[$parentVertex] + 1;

        foreach ($this->graph->getConnection($vertexA) ?? [] as $vertexB => $value) {
            if ($vertexB === $parentVertex) {
                continue;
            }

            if (isset($this->number[$vertexB])) {
                $this->index[$vertexA] = min($this->index[$vertexA], $this->number[$vertexB]);
            } else {
                $this->dfs($vertexB, $vertexA);
                $this->index[$vertexA] = min($this->index[$vertexA], $this->index[$vertexB]);

                if ($parentVertex === null) {
                    $this->children++;
                } elseif ($this->number[$vertexA] <= $this->index[$vertexB] && ! isset($this->found[$vertexA])) {
                    // Условие срабатывает на каждом поддереве, которое держится
                    // только за эту вершину. Записать её надо один раз: повтор
                    // TreeService принимает за ещё одну точку и запирает её
                    // заново внутри уже отрезанной ветви — ветви выходят чужие.
                    $this->found[$vertexA] = true;
                    $this->articulationVertexes[] = $vertexA;
                }
            }
        }
    }
}
