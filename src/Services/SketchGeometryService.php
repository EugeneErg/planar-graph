<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\Aggregates\RoutingSketch;
use EugeneErg\Graphs\ValueObjects\Embedding;
use EugeneErg\Graphs\ValueObjects\Orthogonal\OrthogonalShape;
use EugeneErg\Graphs\ValueObjects\Point2D;

/**
 * Геометрия по топологическому эскизу: сколько места нужно, считается,
 * а не ищется.
 *
 * Эскиз вместе с сеткой клеток — плоский граф: узлы сетки, точки
 * пересечений на сторонах, стороны (поделённые точками) и хорды. Форма
 * у него известна сразу: стороны сетки прямые и идут, как шли, хорда
 * сходит со стороны под прямым углом и поворачивает ровно настолько,
 * насколько нужно, чтобы под прямым углом войти в другую: насквозь —
 * без изломов, к соседней стороне — одним, на ту же сторону — двумя.
 * Такую форму сжатие (`OrthogonalCompactionService`) раскладывает по целой
 * сетке без пересечений и без лишнего места — оно уже умеет это для
 * ортогонального рисунка. Линии сетки при этом остаются прямыми, только
 * раздвигаются там, где через проход идёт много дорожек.
 */
final readonly class SketchGeometryService
{
    private const array STEP = [[1, 0], [0, 1], [-1, 0], [0, -1]];

    public function __construct(private OrthogonalCompactionService $compaction)
    {
    }

    /**
     * @return array{list<float>, list<float>, array<string, list<Point2D>>} где встали линии сетки по x и по y и дорожки «a:b»
     */
    public function layout(RoutingSketch $sketch): array
    {
        $columns = count($sketch->xs);
        $rows = count($sketch->ys);
        $node = static fn (int $i, int $j): int => $i * $rows + $j;
        $base = $columns * $rows;
        /** @var array<int, array<int, int>> $ends вершина => сосед => направление конца ребра у вершины */
        $ends = [];
        $link = static function (int $a, int $b, int $direction) use (&$ends): void {
            $ends[$a][$b] = $direction;
            $ends[$b][$a] = ($direction + 2) % 4;
        };

        // Стороны сетки, поделённые точками пересечений.
        for ($i = 0; $i < $columns; $i++) {
            for ($j = 0; $j < $rows; $j++) {
                if ($i + 1 < $columns) {
                    $chain = [$node($i, $j), ...array_map(static fn (int $id): int => $base + $id, $sketch->crossingsOf('h:'.$i.':'.$j)), $node($i + 1, $j)];

                    for ($k = 0; $k + 1 < count($chain); $k++) {
                        $link($chain[$k], $chain[$k + 1], 0);
                    }
                }

                if ($j + 1 < $rows) {
                    $chain = [$node($i, $j), ...array_map(static fn (int $id): int => $base + $id, $sketch->crossingsOf('v:'.$i.':'.$j)), $node($i, $j + 1)];

                    for ($k = 0; $k + 1 < count($chain); $k++) {
                        $link($chain[$k], $chain[$k + 1], 1);
                    }
                }
            }
        }

        // Хорды: конец сходит со стороны внутрь своей клетки.
        $bends = [];

        foreach ($sketch->chords() as $cell => $chords) {
            [$ci, $cj] = array_map(intval(...), explode(':', $cell));

            foreach ($chords as [$p, $q]) {
                $from = $this->into($sketch->sideOfCrossing($p), $ci, $cj);
                $to = $this->into($sketch->sideOfCrossing($q), $ci, $cj);
                $a = $base + $p;
                $b = $base + $q;
                $ends[$a][$b] = $from;
                $ends[$b][$a] = $to;
                $bends[OrthogonalShape::halfEdge($a, $b)] = $this->getTurns($sketch, $p, $q, $from, $to);
                $bends[OrthogonalShape::halfEdge($b, $a)] = array_map(
                    static fn (int $turn): int => -$turn,
                    array_reverse($bends[OrthogonalShape::halfEdge($a, $b)]),
                );
            }
        }

        $rotation = [];

        foreach ($ends as $vertex => $neighbours) {
            asort($neighbours);
            $rotation[$vertex] = array_keys($neighbours);
        }

        $embedding = $this->getEmbedding($rotation, $sketch, $node, $base);
        $angles = [];

        foreach ($embedding->faces as $face => $walk) {
            $count = count($walk);

            foreach ($walk as $position => $vertex) {
                $previous = $walk[($position + $count - 1) % $count];
                $next = $walk[($position + 1) % $count];
                // Пришли по ребру previous→vertex: направление хода — обратное
                // концу этого ребра у vertex. Ушли по концу vertex→next.
                $in = ($ends[$vertex][$previous] + 2) % 4;
                $out = $ends[$vertex][$next];
                $turn = ($out - $in + 4) % 4;
                $angles[$face][$position] = [1 => 1, 0 => 2, 3 => 3, 2 => 4][$turn];
            }
        }

        foreach ($rotation as $from => $neighbours) {
            foreach ($neighbours as $to) {
                $bends[OrthogonalShape::halfEdge($from, $to)] ??= [];
            }
        }

        $drawing = $this->compaction->compact($embedding, new OrthogonalShape(array_map(array_values(...), $angles), $bends));
        $xs = [];
        $ys = [];

        for ($i = 0; $i < $columns; $i++) {
            $xs[] = $drawing->vertexes[$node($i, 0)]->x;
        }

        for ($j = 0; $j < $rows; $j++) {
            $ys[] = $drawing->vertexes[$node(0, $j)]->y;
        }

        $traces = [];

        foreach ($sketch->traces() as $trace => $ids) {
            $points = [];

            for ($k = 0; $k + 1 < count($ids); $k++) {
                $a = $base + $ids[$k];
                $b = $base + $ids[$k + 1];
                $polyline = $drawing->edges[min($a, $b).'-'.max($a, $b)];

                if ($a > $b) {
                    $polyline = array_reverse($polyline);
                }

                array_push($points, ...($points === [] ? $polyline : array_slice($polyline, 1)));
            }

            if ($points === []) {
                $points = [$drawing->vertexes[$base + $ids[0]]];
            }

            $traces[$trace] = $points;
        }

        return [$xs, $ys, $traces];
    }

    /**
     * Направление внутрь клетки (ci, cj) от стороны, на которой лежит
     * пересечение: 0 — вправо, 1 — вверх, 2 — влево, 3 — вниз.
     */
    private function into(string $side, int $ci, int $cj): int
    {
        [$kind, $i, $j] = explode(':', $side);

        return $kind === 'h'
            ? ((int) $j === $cj ? 1 : 3)
            : ((int) $i === $ci ? 0 : 2);
    }

    /**
     * Изломы хорды от p к q: сходит по `$from`, входит в q против `$to`.
     *
     * @return list<int>
     */
    private function getTurns(RoutingSketch $sketch, int $p, int $q, int $from, int $to): array
    {
        $arrive = ($to + 2) % 4;
        $turn = ($arrive - $from + 4) % 4;

        if ($turn === 1) {
            return [1];
        }

        if ($turn === 3) {
            return [-1];
        }

        if ($turn === 0) {
            return [];
        }

        // На ту же сторону: два поворота в сторону q.
        $a = $sketch->crossingPoint($p);
        $b = $sketch->crossingPoint($q);
        [$dx, $dy] = self::STEP[$from];
        $left = $dx * ($b->y - $a->y) - $dy * ($b->x - $a->x) > 0;

        return $left ? [1, 1] : [-1, -1];
    }

    /**
     * Грани обходом полурёбер (грань слева); внешняя — снаружи рамки.
     *
     * @param array<int, list<int>> $rotation
     * @param callable(int, int): int $node
     */
    private function getEmbedding(array $rotation, RoutingSketch $sketch, callable $node, int $base): Embedding
    {
        $position = [];

        foreach ($rotation as $vertex => $order) {
            $position[$vertex] = array_flip($order);
        }

        $used = [];
        $faces = [];

        foreach ($rotation as $start => $order) {
            foreach ($order as $first) {
                if (isset($used[$start][$first])) {
                    continue;
                }

                $walk = [];
                [$a, $b] = [$start, $first];

                while (! isset($used[$a][$b])) {
                    $used[$a][$b] = true;
                    $walk[] = $a;
                    $around = $rotation[$b];
                    $next = $around[($position[$b][$a] - 1 + count($around)) % count($around)];
                    [$a, $b] = [$b, $next];
                }

                $faces[] = $walk;
            }
        }

        // Снаружи рамки — грань слева от хода по нижней стороне рамки
        // справа налево, в угол (0, 0).
        $corner = $node(0, 0);
        $right = $rotation[$corner][0];
        $outer = 0;

        foreach ($faces as $face => $walk) {
            $count = count($walk);

            foreach ($walk as $index => $vertex) {
                if ($vertex === $right && $walk[($index + 1) % $count] === $corner) {
                    $outer = $face;
                }
            }
        }

        unset($sketch, $base);

        return new Embedding($rotation, $faces, $outer);
    }
}
