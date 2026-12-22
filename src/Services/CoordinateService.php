<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\Aggregates\Trace;
use EugeneErg\Graphs\Aggregates\TutteSystem;
use EugeneErg\Graphs\ValueObjects\Edge;
use EugeneErg\Graphs\ValueObjects\Point2D;
use EugeneErg\Graphs\ValueObjects\StageKind;
use EugeneErg\Graphs\ValueObjects\Topology;

/**
 * Начальная расстановка вершин плоской укладки.
 *
 * Внешняя грань ложится на окружность, порядок дуг пишется в журнал (по
 * нему собирается рассказ), а места внутренних вершин даёт барицентрическая
 * укладка Татта.
 * Такая раскладка планарна, но неровна; разводит её расслабление
 * (`RelaxationInterface`), которое здесь не живёт.
 */
final readonly class CoordinateService
{
    public function __construct(private TutteBaseService $base)
    {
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

        // Внутренние вершины — пока в середине круга: где им стоять, решает
        // Татт, а ему начальное место не нужно. Раньше они вешались на
        // кривые Безье вдоль дуг, но вложенные дуги ложились всё более
        // узкими полосками, и в тесных местах полоска выходила за свою
        // область — с пересечениями, которые Татт уже не видел.
        $middle = $center ?? new Point2D();

        foreach ($topology->arcs as $number => $arc) {
            $added = [];

            foreach (array_merge(...$arc->vertexes) as $vertex) {
                if (! isset($result[$vertex])) {
                    $result[$vertex] = $middle;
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
     * каждая внутренняя вершина садится в среднее своих соседей — по весам
     * из `TutteBaseService`, с которыми ничего не сжимается.
     *
     * Место внутренних вершин во входных координатах неважно: система
     * решается точно, сразу для всех.
     *
     * @param Edge[] $edges внутренние грани
     * @param array<int, Point2D> $coordinates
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
