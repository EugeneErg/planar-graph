<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\Aggregates\SliceAggregate;
use EugeneErg\Graphs\Exceptions\IncompatibleConstraintException;
use EugeneErg\Graphs\Exceptions\InvalidConnectionException;
use EugeneErg\Graphs\Exceptions\InvalidVertexValueException;
use EugeneErg\Graphs\Exceptions\NotPlanarGraphException;
use EugeneErg\Graphs\ValueObjects\Constraint\OuterFace;
use EugeneErg\Graphs\ValueObjects\Orthogonal\OrthogonalDrawing;
use EugeneErg\Graphs\ValueObjects\Point2D;
use Exception;

/**
 * Ортогональный рисунок графа: вершины в узлах целой сетки, рёбра идут
 * по линиям сетки под прямыми углами — как дорожки на плате.
 *
 * Укладку (порядок рёбер вокруг вершин и грани) даёт `PlanarService`,
 * углы и изломы с наименьшим их числом — `OrthogonalShapeService`,
 * длины — `OrthogonalCompactionService`. Несвязные куски рисуются
 * отдельно и ставятся в ряд.
 *
 * Ограничения, о которых говорит исключение: у вершины не больше
 * четырёх рёбер — у точки на сетке четыре стороны — и пока нет висячих
 * вершин.
 */
final readonly class OrthogonalLayoutService
{
    private const int GAP = 2;

    public function __construct(
        private PlanarService $planar,
        private EmbeddingService $embedding,
        private OrthogonalShapeService $shape,
        private OrthogonalCompactionService $compaction,
        private OrthogonalSvgService $svg,
    ) {
    }

    /**
     * @param array<int, array<int, true>> $connections
     *
     * @throws IncompatibleConstraintException
     * @throws NotPlanarGraphException
     * @throws InvalidConnectionException
     * @throws InvalidVertexValueException
     * @throws Exception
     */
    public function connectionsToDrawing(array $connections, SliceAggregate $slice, ?OuterFace $outerFace = null): OrthogonalDrawing
    {
        $layout = $this->planar->connectionsToCoordinates($connections, $slice, outerFace: $outerFace);
        $vertexes = [];
        $edges = [];
        $bends = 0;
        $left = 0.0;

        foreach ($this->getComponents($connections) as $component) {
            $part = array_intersect_key($connections, $component);

            if (count($part) === 1) {
                // Одинокая вершина: ей не нужны ни углы, ни сжатие.
                $vertexes[array_key_first($part)] = new Point2D($left, 0.0);
                $left += 1 + self::GAP;

                continue;
            }

            $embedding = $this->embedding->fromLayout(array_intersect_key($layout, $component), $part);
            $shape = $this->shape->shape($embedding);
            $drawing = $this->compaction->compact($embedding, $shape);
            $minX = min([INF, ...array_map(static fn (Point2D $point): float => $point->x, array_values($drawing->vertexes))]);
            $shift = static fn (Point2D $point): Point2D => new Point2D($point->x - $minX + $left, $point->y);
            $vertexes += array_map($shift, $drawing->vertexes);
            $edges += array_map(static fn (array $polyline): array => array_map($shift, $polyline), $drawing->edges);
            $bends += $drawing->bends;
            $left += $drawing->width() + self::GAP + 1;
        }

        ksort($vertexes);
        ksort($edges);

        return new OrthogonalDrawing($vertexes, $edges, $bends);
    }

    /**
     * @param array<int, array<int, true>> $connections
     *
     * @throws IncompatibleConstraintException
     * @throws NotPlanarGraphException
     * @throws InvalidConnectionException
     * @throws InvalidVertexValueException
     * @throws Exception
     */
    public function connectionsToSvg(array $connections, SliceAggregate $slice, ?OuterFace $outerFace = null): string
    {
        return $this->svg->render($this->connectionsToDrawing($connections, $slice, $outerFace));
    }

    /**
     * @param array<int, array<int, true>> $connections
     *
     * @return list<array<int, true>>
     */
    private function getComponents(array $connections): array
    {
        $seen = [];
        $result = [];

        foreach (array_keys($connections) as $start) {
            if (isset($seen[$start])) {
                continue;
            }

            $component = [$start => true];
            $stack = [$start];
            $seen[$start] = true;

            while ($stack !== []) {
                $vertex = array_pop($stack);

                foreach (array_keys($connections[$vertex]) as $neighbour) {
                    if (! isset($seen[$neighbour])) {
                        $seen[$neighbour] = $component[$neighbour] = true;
                        $stack[] = $neighbour;
                    }
                }
            }

            $result[] = $component;
        }

        return $result;
    }
}
