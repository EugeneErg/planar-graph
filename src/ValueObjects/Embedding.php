<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\ValueObjects;

/**
 * Плоская укладка без координат: в каком порядке рёбра выходят из каждой
 * вершины и какие получаются грани.
 *
 * Это и есть то, что дорого считать: координаты потом можно расставить
 * как угодно — прямыми рёбрами, по сетке под прямыми углами, дугами, — а
 * порядок вокруг вершин и грани у них общие.
 *
 * Грань — обход по полурёбрам так, что грань остаётся слева: внутренние
 * обходятся против часовой стрелки, внешняя — по. Вершина в обходе может
 * повторяться: так выглядит грань вокруг точки сочленения или висячей
 * ветви.
 */
final readonly class Embedding
{
    /**
     * @param array<int, list<int>> $rotation вершина => соседи против часовой стрелки
     * @param list<list<int>> $faces грани: вершины по обходу, грань слева
     * @param int $outer номер внешней грани
     */
    public function __construct(
        public array $rotation,
        public array $faces,
        public int $outer,
    ) {
    }

    /**
     * Полурёбра грани: пары (откуда, куда) по обходу.
     *
     * @return list<array{int, int}>
     */
    public function halfEdges(int $face): array
    {
        $walk = $this->faces[$face];
        $count = count($walk);
        $result = [];

        for ($i = 0; $i < $count; $i++) {
            $result[] = [$walk[$i], $walk[($i + 1) % $count]];
        }

        return $result;
    }
}
