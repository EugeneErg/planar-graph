<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\Aggregates\TutteSystem;
use EugeneErg\Graphs\ValueObjects\Edge;
use EugeneErg\Graphs\ValueObjects\Point2D;

/**
 * Начальная расстановка вершин плоской укладки.
 *
 * Внешняя грань ложится на окружность, а места внутренних вершин даёт
 * барицентрическая укладка Татта.
 * Такая раскладка планарна, но неровна; разводит её расслабление
 * (`RelaxationInterface`), которое здесь не живёт.
 */
final readonly class CoordinateService
{
    public function __construct(private TutteBaseService $base)
    {
    }

    /**
     * Внешняя грань на окружности: с неё начинается укладка.
     *
     * @return array<int, Point2D>
     */
    public function getOuterCoordinates(Edge $outerEdge, float $radius, ?Point2D $center = null): array
    {
        return $this->getCircle($outerEdge->vertexes, $radius, $center);
    }

    /**
     * Все вершины на одной окружности в порядке номеров: то самое спутанное
     * начальное состояние, из которого укладка потом распутывается.
     *
     * @param int[] $vertexes
     *
     * @return array<int, Point2D>
     */
    public function getTangledCoordinates(array $vertexes, float $radius, ?Point2D $center = null): array
    {
        sort($vertexes);

        return $this->getCircle($vertexes, $radius, $center);
    }

    /**
     * Барицентрическая укладка Татта: внешняя грань остаётся на месте,
     * каждая внутренняя вершина садится в среднее своих соседей — по весам
     * из `TutteBaseService`, с которыми ничего не сжимается.
     *
     * Система решается точно, сразу для всех вершин.
     *
     * @param Edge[] $edges внутренние грани
     * @param array<int, Point2D> $coordinates места вершин внешней грани
     *
     * @return array<int, Point2D>
     */
    public function getBarycentricCoordinates(Edge $outerEdge, array $edges, array $coordinates): array
    {
        $weights = $this->base->getWeights($outerEdge, $edges);
        $free = array_keys($weights);
        $index = array_flip($free);
        $inner = [];
        $rightX = array_fill(0, count($free), 0.0);
        $rightY = $rightX;

        foreach ($free as $place => $vertex) {
            $inner[$place] = [];

            foreach ($weights[$vertex] as $other => $weight) {
                if (isset($index[$other])) {
                    $inner[$place][$index[$other]] = $weight;
                } else {
                    $rightX[$place] += $weight * $coordinates[$other]->x;
                    $rightY[$place] += $weight * $coordinates[$other]->y;
                }
            }
        }

        $system = new TutteSystem(array_values(array_map(array_keys(...), $inner)));
        $system->factor(array_fill(0, count($free), 1.0), $inner);
        [$x, $y] = [$system->solve($rightX), $system->solve($rightY)];

        foreach ($free as $place => $vertex) {
            if ($vertex >= 0) {
                $coordinates[$vertex] = new Point2D($x[$place], $y[$place]);
            }
        }

        return $coordinates;
    }

    /**
     * @param int[] $vertexes
     *
     * @return array<int, Point2D>
     */
    private function getCircle(array $vertexes, float $radius, ?Point2D $center = null): array
    {
        $vertexes = array_values(array_unique($vertexes));
        $vertexCount = count($vertexes);

        if ($vertexCount === 0) {
            return [];
        }

        $center ??= new Point2D();

        if ($vertexCount === 1) {
            return array_fill_keys($vertexes, $center);
        }

        // Первая вершина — сверху, дальше по часовой стрелке.
        $step = M_PI * 2 / $vertexCount;
        $result = [];

        foreach ($vertexes as $position => $vertex) {
            $angle = $step * $position;
            $result[$vertex] = new Point2D($center->x + $radius * sin($angle), $center->y + $radius * -cos($angle));
        }

        return $result;
    }
}
