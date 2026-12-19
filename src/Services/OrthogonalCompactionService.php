<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\Aggregates\OrthogonalGrid;
use EugeneErg\Graphs\ValueObjects\Embedding;
use EugeneErg\Graphs\ValueObjects\Orthogonal\OrthogonalDrawing;
use EugeneErg\Graphs\ValueObjects\Orthogonal\OrthogonalShape;
use EugeneErg\Graphs\ValueObjects\Point2D;
use LogicException;

/**
 * Длины ортогонального рисунка: из формы (углы и изломы) — целые
 * координаты на сетке.
 *
 * 1. Изломы становятся вспомогательными вершинами, и у каждого полуребра
 *    появляется направление: по сторонам света, от одного к другому
 *    через поворот в вершине.
 * 2. Рисунок обносится прямоугольной рамкой, и каждая грань режется
 *    перегородками на прямоугольники: от каждого вогнутого угла, за
 *    которым идут два выпуклых, проводится перегородка вперёд, до ребра
 *    за вторым выпуклым. В прямоугольнике всё, что лежит выше, — выше на
 *    деле, поэтому дальше хватает простых неравенств.
 * 3. Вершины, связанные горизонтальными рёбрами, стоят на одной высоте,
 *    вертикальное ребро вверх — «выше хотя бы на единицу». Высоты —
 *    длиннейшие пути по этим неравенствам; с абсциссами так же.
 *
 * Получается рисунок без пересечений на целой сетке. Площадь при этом не
 * наименьшая: найти наименьшую — NP-трудная задача. Длиннейшие пути
 * дают самую тесную раскладку при уже нарезанных прямоугольниках.
 */
final readonly class OrthogonalCompactionService
{
    public function compact(Embedding $embedding, OrthogonalShape $shape): OrthogonalDrawing
    {
        $grid = $this->expand($embedding, $shape);
        $frame = $this->addFrame($grid, $embedding);

        foreach (array_keys($grid->faces) as $face) {
            if ($face !== $frame) {
                $this->refine($grid, $face);
            }
        }

        return $this->place($grid, $embedding, $shape);
    }

    /**
     * Изломы — вершины, направления — от первого полуребра по поворотам.
     */
    private function expand(Embedding $embedding, OrthogonalShape $shape): OrthogonalGrid
    {
        $grid = new OrthogonalGrid(max([0, ...array_keys($embedding->rotation)]) + 1);
        $chains = [];

        foreach ($embedding->rotation as $from => $neighbours) {
            foreach ($neighbours as $to) {
                if ($from > $to) {
                    continue;
                }

                $chain = [$from];

                foreach ($shape->bends[OrthogonalShape::halfEdge($from, $to)] as $ignored) {
                    $chain[] = $grid->newVertex();
                }

                $chain[] = $to;
                $chains[$from][$to] = $chain;
                $chains[$to][$from] = array_reverse($chain);
            }
        }

        // Повороты по ходу каждой грани: у вершин — из углов, у изломов —
        // из их знаков.
        $turns = [];
        $walks = [];

        foreach ($embedding->faces as $face => $walk) {
            $expanded = [];
            $faceTurns = [];
            $count = count($walk);

            for ($i = 0; $i < $count; $i++) {
                $from = $walk[$i];
                $to = $walk[($i + 1) % $count];
                $chain = $chains[$from][$to];
                $expanded[] = $from;
                $faceTurns[] = 2 - $shape->angles[$face][$i];

                foreach ($shape->bends[OrthogonalShape::halfEdge($from, $to)] as $k => $bend) {
                    $expanded[] = $chain[$k + 1];
                    $faceTurns[] = $bend;
                }
            }

            $walks[$face] = $expanded;
            $turns[$face] = $faceTurns;
        }

        // Направления: первое полуребро смотрит на восток, дальше каждое —
        // предыдущее плюс поворот в вершине между ними. Грани обходятся,
        // пока все полурёбра не получат направление.
        $first = $walks[0];
        /** @var array<int, array<int, int>> $known */
        $known = [$first[0] => [$first[1 % count($first)] => 0]];
        $changed = true;

        while ($changed) {
            $changed = false;

            foreach ($walks as $face => $walk) {
                $count = count($walk);

                for ($i = 0; $i < $count * 2; $i++) {
                    $a = $walk[$i % $count];
                    $b = $walk[($i + 1) % $count];
                    $c = $walk[($i + 2) % $count];

                    if (isset($known[$b][$a]) && ! isset($known[$a][$b])) {
                        $known[$a][$b] = ($known[$b][$a] + 2) % 4;
                        $changed = true;
                    }

                    if (isset($known[$a][$b]) && ! isset($known[$b][$c])) {
                        $known[$b][$c] = ($known[$a][$b] + $turns[$face][($i + 1) % $count] + 4) % 4;
                        $changed = true;
                    }
                }
            }
        }

        foreach ($chains as $from => $targets) {
            foreach ($targets as $to => $chain) {
                if ($from > $to) {
                    continue;
                }

                $length = count($chain);

                for ($k = 0; $k + 1 < $length; $k++) {
                    $direction = $known[$chain[$k]][$chain[$k + 1]]
                        ?? throw new LogicException('Направление не определилось: граф несвязный?');
                    $grid->connect($chain[$k], $chain[$k + 1], $direction, OrthogonalGrid::edgeKey($from, $to));
                }
            }
        }

        foreach ($walks as $face => $walk) {
            $grid->setFace($face, $walk);
        }

        return $grid;
    }

    /**
     * Рамка вокруг рисунка. Снаружи рисунка у какой-то вершины угол
     * в 270° или 360° — из неё и проводится ребро наружу, до стороны
     * рамки. Тогда место между рисунком и рамкой
     * становится обычной внутренней гранью, и режется на прямоугольники
     * так же, как все.
     *
     * @return int номер грани снаружи рамки
     */
    private function addFrame(OrthogonalGrid $grid, Embedding $embedding): int
    {
        $outer = $grid->faces[$embedding->outer];
        $count = count($outer);
        $position = null;

        for ($i = 0; $i < $count; $i++) {
            if ($grid->turn($outer, $i) < 0) {
                $position = $i;

                break;
            }
        }

        if ($position === null) {
            throw new LogicException('Снаружи рисунка нет угла в 270°: у внешней грани так не бывает.');
        }

        // Обход начинается с вершины, из которой пойдёт ребро к рамке.
        $heading = $grid->heading($outer, $position);
        $outer = [...array_slice($outer, $position), ...array_slice($outer, 0, $position)];
        $vertex = $outer[0];
        // Углы рамки против часовой стрелки: юго-запад, юго-восток,
        // северо-восток, северо-запад; сторона i идёт из угла i на восток,
        // север, запад, юг.
        $corners = [$grid->newVertex(), $grid->newVertex(), $grid->newVertex(), $grid->newVertex()];

        for ($side = 0; $side < 4; $side++) {
            $grid->connect($corners[$side], $corners[($side + 1) % 4], $side, null);
        }

        // Ребро на восток упирается в восточную сторону (из угла 1), на
        // север — в северную (из угла 2) и так далее.
        $side = ($heading + 1) % 4;
        $hit = $grid->newVertex();
        $grid->connect($vertex, $hit, $heading, null);
        $start = $corners[$side];
        $end = $corners[($side + 1) % 4];
        $grid->connect($start, $hit, $side, null);
        $grid->connect($hit, $end, $side, null);
        unset($grid->directions[$start][$end], $grid->directions[$end][$start]);
        // Внутри рамки — против часовой стрелки от точки удара обратно к ней,
        // потом по рисунку тем же ходом, что и внешняя грань.
        $around = [$hit, $end];

        for ($k = 2; $k <= 4; $k++) {
            $around[] = $corners[($side + $k) % 4];
        }

        $grid->setFace($embedding->outer, [$vertex, ...$around, $hit, ...$outer]);
        $outside = [];

        for ($k = 4; $k >= 1; $k--) {
            $corner = $corners[($side + $k) % 4];
            $outside[] = $corner;

            if ($k === 1) {
                $outside[] = $hit;
            }
        }

        return $grid->addFace($outside);
    }

    /**
     * Резать грань на прямоугольники, пока в ней есть вогнутые углы.
     */
    private function refine(OrthogonalGrid $grid, int $face): void
    {
        $pending = [$face];

        while ($pending !== []) {
            $current = array_pop($pending);
            $walk = $grid->faces[$current];
            $count = count($walk);
            $found = null;

            for ($i = 0; $i < $count && $found === null; $i++) {
                if ($grid->turn($walk, $i) >= 0) {
                    continue;
                }

                $convex = [];

                for ($step = 1; $step < $count && count($convex) < 2; $step++) {
                    $turn = $grid->turn($walk, ($i + $step) % $count);

                    if ($turn < 0) {
                        break;
                    }

                    if ($turn === 1) {
                        $convex[] = $step;
                    }
                }

                if (count($convex) === 2) {
                    $found = [$i, $convex[1]];
                }
            }

            if ($found === null) {
                continue;
            }

            [$start, $offset] = $found;
            $heading = $grid->heading($walk, $start);
            // Обход — с вогнутого угла: вставки при разрезе идут только
            // после первой вершины, и угол останется в начале.
            $walk = [...array_slice($walk, $start), ...array_slice($walk, 0, $start)];
            $grid->setFace($current, $walk);
            $reflex = $walk[0];
            $corner = $walk[$offset];
            $after = $walk[($offset + 1) % $count];
            $hit = $grid->split($corner, $after);
            $grid->connect($reflex, $hit, $heading, null);
            // Ребро могло встречаться в обходе дважды (мост внутри грани):
            // split вставил вершину в обоих местах, поэтому обход берётся
            // заново, а место разреза ищется по тройке «угол, удар, дальше».
            $walk = $grid->faces[$current];
            $position = 1;

            while (! ($walk[$position - 1] === $corner && $walk[$position] === $hit
                && $walk[($position + 1) % count($walk)] === $after)) {
                $position++;
            }

            $grid->setFace($current, array_slice($walk, 0, $position + 1));
            $pending[] = $current;
            $pending[] = $grid->addFace([$reflex, $hit, ...array_slice($walk, $position + 1)]);
        }
    }

    /**
     * Координаты: длиннейшие пути по неравенствам «выше/правее хотя бы на
     * единицу» между цепочками горизонтальных и вертикальных рёбер.
     */
    private function place(OrthogonalGrid $grid, Embedding $embedding, OrthogonalShape $shape): OrthogonalDrawing
    {
        $rows = $this->getChains($grid, [0, 2]);
        $columns = $this->getChains($grid, [1, 3]);
        $ys = $this->getLevels($grid, $rows, 1);
        $xs = $this->getLevels($grid, $columns, 0);
        $points = [];

        foreach (array_keys($grid->directions) as $vertex) {
            $points[$vertex] = new Point2D($xs[$columns[$vertex]], $ys[$rows[$vertex]]);
        }

        $vertexes = array_intersect_key($points, $embedding->rotation);
        $edges = [];

        foreach ($embedding->rotation as $from => $neighbours) {
            foreach ($neighbours as $to) {
                if ($from < $to) {
                    $edges[OrthogonalGrid::edgeKey($from, $to)] = $this->getPolyline($grid, $points, $from, $to);
                }
            }
        }

        return new OrthogonalDrawing($vertexes, $edges, $shape->bendCount());
    }

    /**
     * Цепочки вершин, связанных рёбрами данных направлений.
     *
     * @param list<int> $directions
     *
     * @return array<int, int> вершина => номер цепочки
     */
    private function getChains(OrthogonalGrid $grid, array $directions): array
    {
        $chain = [];
        $number = 0;

        foreach (array_keys($grid->directions) as $vertex) {
            if (isset($chain[$vertex])) {
                continue;
            }

            $stack = [$vertex];
            $chain[$vertex] = $number;

            while ($stack !== []) {
                $current = array_pop($stack);

                foreach ($grid->directions[$current] as $neighbour => $direction) {
                    if (in_array($direction, $directions, true) && ! isset($chain[$neighbour])) {
                        $chain[$neighbour] = $number;
                        $stack[] = $neighbour;
                    }
                }
            }

            $number++;
        }

        return $chain;
    }

    /**
     * @param array<int, int> $chains
     *
     * @return array<int, int> цепочка => координата
     */
    private function getLevels(OrthogonalGrid $grid, array $chains, int $forward): array
    {
        $after = [];
        $incoming = array_fill(0, max([0, ...$chains]) + 1, 0);

        foreach ($grid->directions as $from => $targets) {
            foreach ($targets as $to => $direction) {
                if ($direction === $forward) {
                    $after[$chains[$from]][] = $chains[$to];
                    $incoming[$chains[$to]]++;
                }
            }
        }

        $level = array_fill(0, count($incoming), 0);
        $queue = array_keys(array_filter($incoming, static fn (int $count): bool => $count === 0));

        while ($queue !== []) {
            $chain = array_shift($queue);

            foreach ($after[$chain] ?? [] as $next) {
                $level[$next] = max($level[$next], $level[$chain] + 1);

                if (--$incoming[$next] === 0) {
                    $queue[] = $next;
                }
            }
        }

        if (array_filter($incoming) !== []) {
            throw new LogicException('Неравенства замкнулись в круг: форма противоречива.');
        }

        return $level;
    }

    /**
     * Исходное ребро — по его кускам от одного конца до другого, без точек
     * посреди прямых участков.
     *
     * @param array<int, Point2D> $points
     *
     * @return list<Point2D>
     */
    private function getPolyline(OrthogonalGrid $grid, array $points, int $from, int $to): array
    {
        $owner = OrthogonalGrid::edgeKey($from, $to);
        $path = [$from];
        $previous = null;
        $current = $from;

        while ($current !== $to) {
            foreach (array_keys($grid->directions[$current]) as $next) {
                if ($next !== $previous && ($grid->owners[OrthogonalGrid::edgeKey($current, $next)] ?? null) === $owner) {
                    [$previous, $current] = [$current, $next];
                    $path[] = $current;

                    continue 2;
                }
            }

            throw new LogicException(sprintf('Ребро %s потерялось.', $owner));
        }

        $result = [];

        foreach ($path as $vertex) {
            $point = $points[$vertex];
            $count = count($result);

            if ($count >= 2) {
                $a = $result[$count - 2];
                $b = $result[$count - 1];

                if (($a->x === $b->x && $b->x === $point->x) || ($a->y === $b->y && $b->y === $point->y)) {
                    array_pop($result);
                }
            }

            $result[] = $point;
        }

        return $result;
    }
}
