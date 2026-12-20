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
        private ClearanceService $clearance,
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
     * Честна она только для трёхсвязного графа: кусок, который держится за
     * остальное двумя точками (K4 на одной вершине вместе со связками
     * склейки, хвост), Татт сплющивает в отрезок или в точку. Раньше тогда
     * бралась начальная догадка, но и она бывала с пересечениями — на Nested
     * с внешним полем 1-2-6-5 итоговая укладка выходила с четырьмя. Теперь
     * в каждую грань ставится невидимая звезда, и граф становится
     * трёхсвязным.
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

        // Звезда в каждой внутренней грани: невидимая вершина, связанная со
        // всеми вершинами грани. С ней граф трёхсвязен, и Татт не сплющивает
        // кусок, держащийся за остальное двумя точками: две грани, общие
        // для обеих сторон разреза, держат его своими звёздами.
        foreach (array_values($edges) as $index => $face) {
            $star = -1 - $index;
            $around = array_values(array_unique($face->vertexes));
            $neighbours[$star] = array_combine($around, $around);
            $coordinates[$star] = $this->geometry->averagePoint(array_map(static fn (int $item): Point2D => $coordinates[$item], $around));

            foreach ($around as $vertex) {
                if (! isset($outerVertexes[$vertex])) {
                    $neighbours[$vertex][$star] = $star;
                }
            }
        }

        $coordinates = $this->solveTutte($neighbours, $coordinates);

        return array_filter($coordinates, static fn (int $vertex): bool => $vertex >= 0, ARRAY_FILTER_USE_KEY);
    }

    /**
     * Татт точно: каждая внутренняя вершина — среднее своих соседей.
     * Это линейная система с симметричной положительно определённой
     * матрицей (лапласиан без закреплённых вершин), и сопряжённые
     * градиенты решают её за число шагов порядка числа вершин. Простые
     * итерации («сесть в среднее соседей, повторить») останавливались по
     * сдвигу в сотую долю, а в укладке с маленькой внешней гранью вершины
     * в глубине стоят друг от друга ближе сотой: недосчитанная укладка
     * выходила с пересечениями.
     *
     * @param array<int, array<int, int>> $neighbours внутренние вершины => соседи
     * @param array<int, Point2D> $coordinates закреплённые вершины — на своих местах
     *
     * @return array<int, Point2D>
     */
    private function solveTutte(array $neighbours, array $coordinates): array
    {
        $free = array_keys(array_filter($neighbours, static fn (array $around): bool => $around !== []));
        $index = array_flip($free);
        $size = count($free);

        if ($size === 0) {
            return $coordinates;
        }

        foreach (['x', 'y'] as $axis) {
            $rhs = array_fill(0, $size, 0.0);
            $value = array_fill(0, $size, 0.0);

            foreach ($free as $i => $vertex) {
                $value[$i] = $coordinates[$vertex]->{$axis};

                foreach ($neighbours[$vertex] as $other) {
                    if (! isset($index[$other])) {
                        $rhs[$i] += $coordinates[$other]->{$axis};
                    }
                }
            }

            $product = self::multiply($value, $free, $neighbours, $index);
            $residual = array_map(static fn (float $b, float $ax): float => $b - $ax, $rhs, $product);
            $direction = $residual;
            $norm = array_sum(array_map(static fn (float $r): float => $r * $r, $residual));
            $limit = 1e-24 * max(1.0, array_sum(array_map(static fn (float $b): float => $b * $b, $rhs)));

            for ($step = 0; $step < 4 * $size + 10 && $norm > $limit; $step++) {
                $applied = self::multiply($direction, $free, $neighbours, $index);
                $curvature = array_sum(array_map(static fn (float $p, float $ap): float => $p * $ap, $direction, $applied));

                if ($curvature <= 0.0) {
                    break;
                }

                $alpha = $norm / $curvature;

                foreach ($value as $i => $current) {
                    $value[$i] = $current + $alpha * $direction[$i];
                    $residual[$i] -= $alpha * $applied[$i];
                }

                $next = array_sum(array_map(static fn (float $r): float => $r * $r, $residual));
                $beta = $next / $norm;
                $norm = $next;

                foreach ($direction as $i => $current) {
                    $direction[$i] = $residual[$i] + $beta * $current;
                }
            }

            foreach ($free as $i => $vertex) {
                $coordinates[$vertex] = $axis === 'x'
                    ? new Point2D($value[$i], $coordinates[$vertex]->y)
                    : new Point2D($coordinates[$vertex]->x, $value[$i]);
            }
        }

        return $coordinates;
    }

    /**
     * Лапласиан без закреплённых вершин, умноженный на вектор.
     *
     * @param array<int, float> $vector
     * @param list<int> $free
     * @param array<int, array<int, int>> $neighbours
     * @param array<int, int> $index
     *
     * @return array<int, float>
     */
    private static function multiply(array $vector, array $free, array $neighbours, array $index): array
    {
        $result = [];

        foreach ($free as $i => $vertex) {
            $sum = count($neighbours[$vertex]) * $vector[$i];

            foreach ($neighbours[$vertex] as $other) {
                if (isset($index[$other])) {
                    $sum -= $vector[$index[$other]];
                }
            }

            $result[$i] = $sum;
        }

        return $result;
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
