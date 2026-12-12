<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\Aggregates\Trace;
use EugeneErg\Graphs\ValueObjects\Arc;
use EugeneErg\Graphs\ValueObjects\Edge;
use EugeneErg\Graphs\ValueObjects\GravityInterface;
use EugeneErg\Graphs\ValueObjects\Point2D;
use EugeneErg\Graphs\ValueObjects\StageKind;
use EugeneErg\Graphs\ValueObjects\Topology;

/**
 * Начальная расстановка вершин плоской укладки.
 *
 * Внешняя грань ложится на окружность, внутренние вершины подвешиваются
 * на дуги Безье, затем выпрямляются барицентрической укладкой Татта.
 * Такая раскладка планарна, но неровна; разводит её расслабление
 * (`RelaxationInterface`), которое здесь не живёт.
 */
final readonly class CoordinateService
{
    public function __construct(
        private GeometryService $geometry,
        private MotionService $motion,
        private ClearanceService $clearance,
        private int $maxIterations = 800,
        private float $accuracy = 0.01,
    ) {
    }

    /**
     * @return array<int, Point2D>
     */
    public function getCoordinates(
        Topology $topology,
        float $radius,
        ?Point2D $center = null,
        ?Trace $trace = null,
    ): array {
        $result = $this->getCircle($topology->outerEdge->vertexes, $radius, $center);
        // Вторая группа — обход, который прокладывает этот шаг: по нему
        // отрисовка узнаёт, какие рёбра уже легли, а значит и в каком порядке
        // поля укладывались на самом деле. Внешняя грань — замкнутый обход,
        // поэтому первая вершина повторяется в конце.
        $trace?->add(
            StageKind::Build,
            sprintf('Кладём внешнюю грань на окружность: %s', implode(' - ', $topology->outerEdge->vertexes)),
            [array_keys($result), [...$topology->outerEdge->vertexes, ...array_slice($topology->outerEdge->vertexes, 0, 1)]],
        );

        foreach ($topology->arcs as $number => $arc) {
            $indexes = $this->getIndexes($arc);
            $begin = $result[$arc->firstVertex()];
            $end = $result[$arc->lastVertex()];
            $gravityCenter = $this->getGravityCenter($arc->gravity, $result);
            $added = [];

            foreach ($indexes as $vertex => $index) {
                if (! isset($result[$vertex])) {
                    $result[$vertex] = $this->bezierPoint($begin, $gravityCenter, $end, $index);
                    $added[] = $vertex;
                }
            }

            // Поля ложатся по одному, и каждое видно отдельным шагом.
            $trace?->add(
                StageKind::Build,
                sprintf(
                    'Добавляем поле %d: %s',
                    $number + 1,
                    implode(' - ', array_merge(...$arc->vertexes)),
                ),
                [array_keys($result), array_merge(...$arc->vertexes)],
                $added,
            );
        }

        return $result;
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
     * каждая внутренняя вершина садится в среднее своих соседей.
     *
     * Это распрямляет начальную догадку в честную плоскую укладку с нужной
     * топологией. Вершины при этом сгущаются в плотных местах — расходятся
     * они уже на расслаблении.
     *
     * @param Edge[] $edges внутренние грани
     * @param array<int, Point2D> $coordinates
     *
     * @return array<int, Point2D>
     */
    public function getBarycentricCoordinates(Edge $outerEdge, array $edges, array $coordinates): array
    {
        $outerVertexes = array_flip($outerEdge->vertexes);
        $neighbours = array_diff_key($this->clearance->getNeighbours($edges), $outerVertexes);
        $guess = $coordinates;

        for ($iteration = 0; $iteration < $this->maxIterations; $iteration++) {
            $shift = .0;

            foreach ($neighbours as $vertex => $vertexNeighbours) {
                if ($vertexNeighbours === []) {
                    continue;
                }

                $moved = $this->geometry->averagePoint(
                    array_map(static fn (int $item): Point2D => $coordinates[$item], $vertexNeighbours),
                );
                $shift = max($shift, $this->geometry->distance($coordinates[$vertex], $moved));
                $coordinates[$vertex] = $moved;
            }

            if ($shift < $this->accuracy) {
                break;
            }
        }

        // Татт честен только для трёхсвязного графа. Кусок, который держится
        // за остальное двумя точками (цепочка, K4 на одной вершине вместе со
        // связками склейки), он сплющивает в отрезок или в точку, и
        // расслабление такое уже не разведёт. Тогда остаётся догадка: она
        // тоже плоская, только кривее.
        $all = $this->motion->getEdges($this->clearance->getNeighbours(array_merge([$outerEdge], $edges)));

        // Сравнивается самый узкий просвет: вопрос в том, не слиплось ли что-то.
        return ($this->clearance->getScore($coordinates, $all)[0] ?? .0) < ($this->clearance->getScore($guess, $all)[0] ?? .0)
            ? $guess
            : $coordinates;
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

    /** @return array<int, float> вершина => положение на дуге от 0 до 1 */
    public function getIndexes(Arc $arc): array
    {
        $result = [];
        $count = count($arc->vertexes);

        foreach ($arc->vertexes as $num1 => $vertexes) {
            $total = count($vertexes) * $count;
            $prevCount = $num1 * count($vertexes);
            $num2 = -1;

            foreach ($vertexes as $vertex) {
                $num2++;
                // Единственная точка дуги не с чем распределять — ставим её посередине.
                $result[$vertex] = $total > 1 ? (float) ($num2 + $prevCount) / ($total - 1) : 0.5;
            }
        }

        return $result;
    }

    /**
     * @param array<int, Point2D> $coordinates
     */
    private function getGravityCenter(GravityInterface $gravity, array $coordinates): Point2D
    {
        $points = $gravity->getItems();
        $x = 0;
        $y = 0;

        /** @var int|GravityInterface $point */
        foreach ($points as $point) {
            $coordinate = $point instanceof GravityInterface
                ? $this->getGravityCenter($point, $coordinates)
                : $coordinates[$point];
            $x += $coordinate->x;
            $y += $coordinate->y;
        }

        return new Point2D(
            $x / count($points),
            $y / count($points)
        );
    }

    private function bezierPoint(Point2D $begin, Point2D $center, Point2D $end, float $index): Point2D
    {
        $index1 = pow(1 - $index, 2);
        $index2 = 2 * $index * (1 - $index);
        $index3 = pow($index, 2);

        return new Point2D(
            $index1 * $begin->x + $index2 * $center->x + $index3 * $end->x,
            $index1 * $begin->y + $index2 * $center->y + $index3 * $end->y,
        );
    }
}
