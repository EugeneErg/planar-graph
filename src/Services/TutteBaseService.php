<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\ValueObjects\Edge;
use EugeneErg\Graphs\ValueObjects\Point2D;

/**
 * С каких весов начинать Татта.
 *
 * С равными весами Татт сжимает вложенное в несколько раз на каждом уровне:
 * двадцать вложенных треугольников — и вершины ближе точности чисел, рисунок
 * плоский по теореме выходит с пересечениями. Поэтому веса берутся
 * из рисунка, где ничего не слиплось (`ShiftService`): вес соседа — его
 * «среднее значение» по Флотеру. С такими весами Татт повторил бы этот
 * рисунок точно, а на окружности — почти, и так же ничего не сжимает.
 */
final readonly class TutteBaseService
{
    public function __construct(private ShiftService $shift)
    {
    }

    /**
     * Вес у каждого конца ребра свой, сумма весов у вершины — единица.
     *
     * В каждой внутренней грани стоит звезда — невидимая вершина, связанная
     * со всеми её вершинами. С ней граф трёхсвязен, и Татт не сплющивает
     * кусок, держащийся за остальное двумя точками.
     *
     * @param Edge[] $edges внутренние грани
     *
     * @return array<int, non-empty-array<int, float>> свободная вершина или звезда => сосед => вес; пусто, если свободных вершин нет
     */
    public function getWeights(Edge $outer, array $edges): array
    {
        $fixed = array_flip($outer->vertexes);
        $stars = [];
        $hasFree = false;

        $star = 0;

        foreach ($edges as $face) {
            $walk = array_values($face->vertexes);

            if ($walk !== [] && $face->vertexes !== $outer->vertexes) {
                $stars[--$star] = $walk;
                $hasFree = $hasFree || array_diff_key(array_flip($walk), $fixed) !== [];
            }
        }

        if (! $hasFree || count($fixed) < 3) {
            return [];
        }

        $places = $this->shift->draw($outer, $stars);
        $result = [];

        foreach ($stars as $star => $walk) {
            foreach ($walk as $index => $vertex) {
                $next = $walk[($index + 1) % count($walk)];

                foreach ([[$star, $vertex, $next], [$vertex, $next, $star], [$next, $star, $vertex]] as [$a, $b, $c]) {
                    if (isset($fixed[$a])) {
                        continue;
                    }

                    [$toB, $toC] = $this->getShares($places[$a], $places[$b], $places[$c]);
                    $result[$a][$b] = ($result[$a][$b] ?? 0.0) + $toB;
                    $result[$a][$c] = ($result[$a][$c] ?? 0.0) + $toC;
                }
            }
        }

        foreach ($result as $vertex => $weights) {
            $total = array_sum($weights);
            $result[$vertex] = array_map(static fn (float $weight): float => $weight / $total, $weights);
        }

        return $result;
    }

    /**
     * Сколько треугольник добавляет весам двух соседей вершины `$at`:
     * тангенс половины угла на расстояние.
     *
     * @return array{float, float}
     */
    private function getShares(Point2D $at, Point2D $b, Point2D $c): array
    {
        [$bx, $by] = [$b->x - $at->x, $b->y - $at->y];
        [$cx, $cy] = [$c->x - $at->x, $c->y - $at->y];
        [$toB, $toC] = [hypot($bx, $by), hypot($cx, $cy)];
        $tangent = abs($bx * $cy - $by * $cx) / ($toB * $toC + $bx * $cx + $by * $cy);

        return [$tangent / $toB, $tangent / $toC];
    }
}
