<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\Aggregates\SliceAggregate;
use EugeneErg\Graphs\Exceptions\IncompatibleConstraintException;
use EugeneErg\Graphs\Exceptions\InvalidConnectionException;
use EugeneErg\Graphs\Exceptions\InvalidVertexValueException;
use EugeneErg\Graphs\Exceptions\NotPlanarGraphException;
use EugeneErg\Graphs\ValueObjects\Constraint\OuterFace;
use EugeneErg\Graphs\ValueObjects\Embedding;
use EugeneErg\Graphs\ValueObjects\Harness\Crossed;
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
        return $this->draw($connections, $this->planar->connectionsToEmbeddings($connections, $slice, $outerFace));
    }

    /**
     * Граф, который без пересечений не ложится: на месте пересечения —
     * невидимая вершина с четырьмя рёбрами, и линии проходят её прямо.
     *
     * @param array<int, array<int, true>> $connections
     * @param list<Crossed> $crossed по одному на связный кусок
     *
     * @throws IncompatibleConstraintException
     */
    public function crossedToDrawing(array $connections, array $crossed): OrthogonalDrawing
    {
        $flat = [];

        foreach ($crossed as $part) {
            $flat += array_map(static fn (array $around): array => array_fill_keys($around, true), $part->embedding->rotation);
        }

        $drawing = $this->draw($flat + $connections, array_map(static fn (Crossed $part): Embedding => $part->embedding, $crossed));
        $edges = [];

        foreach ($crossed as $part) {
            foreach ($part->chains as $edge => $chain) {
                $points = [];

                for ($index = 1; $index < count($chain); $index++) {
                    [$a, $b] = [$chain[$index - 1], $chain[$index]];
                    $piece = $drawing->edges[min($a, $b).'-'.max($a, $b)];
                    // Пересечение — не точка линии: линия идёт сквозь него прямо.
                    $points = [...array_slice($points, 0, $index === 1 ? 0 : -1), ...array_slice($a < $b ? $piece : array_reverse($piece), $index === 1 ? 0 : 1)];
                }

                $edges[$edge] = $points;
            }
        }

        ksort($edges);

        return new OrthogonalDrawing(
            array_intersect_key($drawing->vertexes, $connections),
            $edges,
            $drawing->bends,
            array_intersect_key($drawing->boxes, $connections),
        );
    }

    /**
     * @param array<int, array<int, true>> $connections
     * @param list<Embedding> $parts
     *
     * @throws IncompatibleConstraintException
     */
    private function draw(array $connections, array $parts): OrthogonalDrawing
    {
        $embeddings = [];

        foreach ($parts as $embedding) {
            $embeddings += array_fill_keys(array_keys($embedding->rotation), $embedding);
        }

        $vertexes = [];
        $edges = [];
        $boxes = [];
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

            $drawing = $this->drawComponent($part, $embeddings[array_key_first($component)]);
            $minX = min([INF, ...array_map(static fn (Point2D $point): float => $point->x, [
                ...array_values($drawing->vertexes),
                ...array_merge([], ...array_values($drawing->boxes)),
                ...array_merge([], ...array_values($drawing->edges)),
            ])]);
            $shift = static fn (Point2D $point): Point2D => new Point2D($point->x - $minX + $left, $point->y);
            $vertexes += array_map($shift, $drawing->vertexes);
            $edges += array_map(static fn (array $polyline): array => array_map($shift, $polyline), $drawing->edges);
            $boxes += array_map(static fn (array $box): array => [$shift($box[0]), $shift($box[1])], $drawing->boxes);
            $bends += $drawing->bends;
            $left += $drawing->width() + self::GAP + 1;
        }

        ksort($vertexes);
        ksort($edges);
        ksort($boxes);

        return new OrthogonalDrawing($vertexes, $edges, $bends, $boxes);
    }

    /**
     * Один связный кусок.
     *
     * Вершина, у которой рёбер больше четырёх, раздувается в цикл из
     * стольких же вспомогательных вершин — по одной на ребро, в том же
     * порядке вокруг, — и грань внутри цикла рисуется прямоугольником без
     * изломов на сторонах. У каждой вспомогательной вершины три ребра:
     * два по циклу и одно своё, поэтому на сетке ей места хватает.
     *
     * @param array<int, array<int, true>> $part
     *
     * @throws IncompatibleConstraintException
     */
    private function drawComponent(array $part, Embedding $embedding): OrthogonalDrawing
    {
        $big = array_filter($part, static fn (array $neighbours): bool => count($neighbours) > 4);

        if ($big === []) {
            return $this->compaction->compact($embedding, $this->shape->shape($embedding));
        }

        $next = max([0, ...array_keys($part)]) + 1;
        $ports = [];

        foreach (array_keys($big) as $vertex) {
            foreach ($embedding->rotation[$vertex] as $neighbour) {
                $ports[$vertex][$neighbour] = $next++;
            }
        }

        $end = static fn (int $vertex, int $neighbour): int => $ports[$vertex][$neighbour] ?? $vertex;
        $rotation = [];

        foreach ($embedding->rotation as $vertex => $around) {
            $count = count($around);

            foreach ($around as $index => $neighbour) {
                $own = $end($neighbour, $vertex);

                if (! isset($ports[$vertex])) {
                    $rotation[$vertex][] = $own;

                    continue;
                }

                // Своё ребро наружу, дальше против часовой стрелки — следующая
                // по циклу и предыдущая.
                $rotation[$ports[$vertex][$neighbour]] = [
                    $own,
                    $ports[$vertex][$around[($index + 1) % $count]],
                    $ports[$vertex][$around[($index - 1 + $count) % $count]],
                ];
            }
        }

        ksort($rotation);
        [$from, $to] = $embedding->halfEdges($embedding->outer)[0];
        $embedding = $this->embedding->fromRotation($rotation, $end($from, $to), $end($to, $from));
        $boxFaces = [];

        foreach ($ports as $around) {
            $wanted = array_values($around);
            sort($wanted);

            foreach ($embedding->faces as $face => $walk) {
                $sorted = $walk;
                sort($sorted);

                if ($face !== $embedding->outer && $sorted === $wanted) {
                    $boxFaces[] = $face;
                }
            }
        }

        $drawing = $this->compaction->compact($embedding, $this->shape->shape($embedding, $boxFaces));
        $vertexes = [];
        $boxes = [];

        foreach (array_keys($part) as $vertex) {
            if (! isset($ports[$vertex])) {
                $vertexes[$vertex] = $drawing->vertexes[$vertex];

                continue;
            }

            $points = array_map(static fn (int $port): Point2D => $drawing->vertexes[$port], array_values($ports[$vertex]));
            $xs = array_map(static fn (Point2D $point): float => $point->x, $points);
            $ys = array_map(static fn (Point2D $point): float => $point->y, $points);
            $boxes[$vertex] = [new Point2D(min($xs), min($ys)), new Point2D(max($xs), max($ys))];
            $vertexes[$vertex] = new Point2D((min($xs) + max($xs)) / 2, (min($ys) + max($ys)) / 2);
        }

        $edges = [];

        foreach ($part as $vertex => $neighbours) {
            foreach (array_keys($neighbours) as $neighbour) {
                if ($vertex > $neighbour) {
                    continue;
                }

                [$a, $b] = [$end($vertex, $neighbour), $end($neighbour, $vertex)];
                $polyline = $drawing->edges[min($a, $b).'-'.max($a, $b)];
                $edges[$vertex.'-'.$neighbour] = $a < $b ? $polyline : array_reverse($polyline);
            }
        }

        return new OrthogonalDrawing($vertexes, $edges, $drawing->bends, $boxes);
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
     * @return list<non-empty-array<int, true>>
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
