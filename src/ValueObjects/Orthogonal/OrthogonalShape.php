<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\ValueObjects\Orthogonal;

/**
 * Форма ортогонального рисунка без размеров: какие углы в каждой грани
 * и как изламываются рёбра. Координат тут нет — только «налево, прямо,
 * направо»; длины расставит сжатие.
 */
final readonly class OrthogonalShape
{
    /**
     * @param array<int, list<int>> $angles грань => угол у каждой вершины обхода, в прямых углах (1…4);
     *                                      угол у i-й вершины — между ребром, которым пришли, и ребром, которым ушли
     * @param array<string, list<int>> $bends полуребро «u>v» => повороты изломов по ходу от u к v,
     *                                       +1 — налево (прямой угол в грани слева), −1 — направо
     */
    public function __construct(
        public array $angles,
        public array $bends,
    ) {
    }

    public static function halfEdge(int $from, int $to): string
    {
        return $from.'>'.$to;
    }

    public function bendCount(): int
    {
        // Каждый излом виден с обеих сторон ребра.
        return intdiv(array_sum(array_map(count(...), $this->bends)), 2);
    }
}
