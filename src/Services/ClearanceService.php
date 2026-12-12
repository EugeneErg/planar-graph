<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\ValueObjects\Edge;
use EugeneErg\Graphs\ValueObjects\Point2D;

/**
 * Мерки укладки, общие для начальной раскладки и расслабления: просветы
 * вершин и соседство по граням.
 */
final readonly class ClearanceService
{
    public function __construct(private GeometryService $geometry)
    {
    }

    /**
     * Насколько укладка читаема: у каждой вершины — просвет, расстояние до
     * ближайшей другой вершины и до ближайшего чужого ребра; просветы по
     * возрастанию. Чем они больше, тем меньше нужно приближать картинку.
     *
     * Одного расстояния между вершинами мало: вершина может стоять далеко
     * от всех вершин и при этом лежать на чужом ребре — и выглядит это как
     * пересечение, которого нет.
     *
     * И одного самого узкого просвета мало: если в укладке слиплись две пары,
     * то, разведя одну, узкий просвет остаётся тем же — и шаг, который
     * улучшил картинку, выбрасывается как ничего не давший. Поэтому
     * укладки сравниваются по всем просветам сразу (`compareScores`).
     *
     * @param array<int, Point2D> $coordinates
     * @param array<int, array{int, int}> $edges
     *
     * @return float[]
     */
    public function getScore(array $coordinates, array $edges): array
    {
        $clearances = array_fill_keys(array_keys($coordinates), INF);
        $vertexes = array_keys($coordinates);
        $count = count($vertexes);

        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                $distance = $this->geometry->distance($coordinates[$vertexes[$i]], $coordinates[$vertexes[$j]]);
                $clearances[$vertexes[$i]] = min($clearances[$vertexes[$i]], $distance);
                $clearances[$vertexes[$j]] = min($clearances[$vertexes[$j]], $distance);
            }
        }

        foreach ($coordinates as $vertex => $point) {
            foreach ($edges as [$vertexA, $vertexB]) {
                if ($vertex !== $vertexA && $vertex !== $vertexB) {
                    $clearances[$vertex] = min($clearances[$vertex], $this->geometry->distanceToSegment($point, $coordinates[$vertexA], $coordinates[$vertexB]));
                }
            }
        }

        $result = array_values(array_map(static fn (float $clearance): float => $clearance === INF ? .0 : $clearance, $clearances));
        sort($result);

        return $result;
    }

    /**
     * Соседи каждой вершины по граням.
     *
     * Сосед стоит и ключом, и значением: значения нужны обходу соседей,
     * а ключи — построению списка рёбер (`MotionService::getEdges`).
     *
     * @param Edge[] $faces
     *
     * @return array<int, array<int, int>>
     */
    public function getNeighbours(array $faces): array
    {
        $result = [];

        foreach ($faces as $face) {
            $vertexes = $face->vertexes;
            $count = count($vertexes);

            for ($i = 0; $i < $count; $i++) {
                $current = $vertexes[$i];
                $next = $vertexes[($i + 1) % $count];
                $result[$current][$next] = $next;
                $result[$next][$current] = $current;
            }
        }

        return $result;
    }
}
