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
        private GeometryService $geometry,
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

            $drawing = $this->drawComponent($part, array_intersect_key($layout, $component));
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
     * два по циклу и одно своё, поэтому на сетке ей места хватает. Цикл
     * ставится в обычном рисунке на маленькой окружности вокруг вершины —
     * так мала, что ничего чужого в неё не попадает, — и укладка остаётся
     * той же.
     *
     * @param array<int, array<int, true>> $part
     * @param array<int, Point2D> $layout
     *
     * @throws IncompatibleConstraintException
     */
    private function drawComponent(array $part, array $layout): OrthogonalDrawing
    {
        $big = array_filter($part, static fn (array $neighbours): bool => count($neighbours) > 4);

        if ($big === []) {
            $embedding = $this->embedding->fromLayout($layout, $part);

            return $this->compaction->compact($embedding, $this->shape->shape($embedding));
        }

        $radius = $this->getPortRadius($part, $layout);
        $next = max([0, ...array_keys($part)]) + 1;
        $ports = [];
        $coordinates = $layout;

        foreach ($big as $vertex => $neighbours) {
            foreach (array_keys($neighbours) as $neighbour) {
                $from = $layout[$vertex];
                $to = $layout[$neighbour];
                $length = $this->geometry->distance($from, $to);
                $ports[$vertex][$neighbour] = $next;
                $coordinates[$next] = new Point2D(
                    $from->x + ($to->x - $from->x) / $length * $radius,
                    $from->y + ($to->y - $from->y) / $length * $radius,
                );
                $next++;
            }

            unset($coordinates[$vertex]);
        }

        $end = static fn (int $vertex, int $neighbour): int => $ports[$vertex][$neighbour] ?? $vertex;
        $connections = [];

        foreach ($part as $vertex => $neighbours) {
            foreach (array_keys($neighbours) as $neighbour) {
                $connections[$end($vertex, $neighbour)][$end($neighbour, $vertex)] = true;
            }
        }

        foreach ($ports as $vertex => $around) {
            $order = array_values($around);
            usort($order, static fn (int $a, int $b): int => atan2($coordinates[$a]->y - $layout[$vertex]->y, $coordinates[$a]->x - $layout[$vertex]->x)
                <=> atan2($coordinates[$b]->y - $layout[$vertex]->y, $coordinates[$b]->x - $layout[$vertex]->x));
            $count = count($order);

            for ($i = 0; $i < $count; $i++) {
                $connections[$order[$i]][$order[($i + 1) % $count]] = true;
                $connections[$order[($i + 1) % $count]][$order[$i]] = true;
            }
        }

        ksort($connections);
        $embedding = $this->embedding->fromLayout($coordinates, $connections);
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
     * Радиус окружности вокруг вершины, на которой встанут её
     * вспомогательные вершины: меньше трети просвета рисунка, чтобы
     * в окружность не попало ничего чужого.
     *
     * @param array<int, array<int, true>> $part
     * @param array<int, Point2D> $layout
     */
    private function getPortRadius(array $part, array $layout): float
    {
        $smallest = INF;

        foreach ($layout as $vertex => $point) {
            foreach ($layout as $other => $place) {
                if ($vertex !== $other) {
                    $smallest = min($smallest, $this->geometry->distance($point, $place));
                }
            }

            foreach ($part as $from => $neighbours) {
                foreach (array_keys($neighbours) as $to) {
                    if ($from < $to && $vertex !== $from && $vertex !== $to) {
                        $smallest = min($smallest, $this->geometry->distanceToSegment($point, $layout[$from], $layout[$to]));
                    }
                }
            }
        }

        return $smallest / 3;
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
