<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\ValueObjects\Harness;

/**
 * Каркас жгута без координат: вершины графа, развилки и трассы между ними.
 * Он сам — плоский граф, поэтому задан так же, порядком соседей вокруг
 * каждого узла, а каждое ребро исходного графа — провод, дорога по каркасу.
 */
final readonly class Harness
{
    /**
     * @param array<int, list<int>> $rotation узел => соседи против часовой стрелки; развилки — номера, которых нет у вершин
     * @param array<string, non-empty-list<int>> $routes ребро «a-b» (a < b) => узлы от a к b
     * @param list<int> $hubs развилки и изгибы
     * @param array{int, int} $outer пара соседних узлов, слева от которой внешнее поле
     */
    public function __construct(
        public array $rotation,
        public array $routes,
        public array $hubs,
        public array $outer,
    ) {
    }

    /**
     * Сколько проводов в каждой трассе: «a-b» (a < b) => число.
     *
     * @return array<string, int>
     */
    public function widths(): array
    {
        $result = [];

        foreach ($this->routes as $route) {
            for ($i = 1; $i < count($route); $i++) {
                $key = min($route[$i - 1], $route[$i]).'-'.max($route[$i - 1], $route[$i]);
                $result[$key] = ($result[$key] ?? 0) + 1;
            }
        }

        return $result;
    }
}
