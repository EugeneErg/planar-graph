<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\Aggregates\ClearanceCache;
use EugeneErg\Graphs\ValueObjects\Edge;
use EugeneErg\Graphs\ValueObjects\Point2D;

/**
 * Расслабление выравниванием просветов (подробно — `evenSteps`).
 */
final readonly class EvenRelaxation implements RelaxationInterface
{
    /** Предохранитель: сколько шагов выравнивания самое большее за один круг. */
    private const int EVEN_ROUNDS = 5000;

    /** Через сколько кругов без заметного улучшения шаг делится пополам. */
    private const int EVEN_PATIENCE = 5;

    /** По скольким направлениям вершина пробует шагнуть. */
    private const int EVEN_DIRECTIONS = 16;

    public function __construct(
        private GeometryService $geometry,
        private MotionService $motion,
        private ClearanceService $clearance,
        private float $accuracy = 0.01,
    ) {
    }

    /**
     * Все промежуточные состояния расслабления, начиная с исходного.
     * Нужны для анимации: каждый элемент — кадр.
     *
     * @param Edge[] $edges внутренние грани
     * @param array<int, Point2D> $coordinates
     *
     * @return array<int, array<int, Point2D>>
     */
    public function relaxSteps(Edge $outerEdge, array $edges, array $coordinates): array
    {
        return $this->evenSteps($outerEdge, $edges, $coordinates);
    }

    /**
     * Расслабление выравниванием просветов. Просвет вершины — расстояние до
     * ближайшей другой вершины и до ближайшего ребра, которое к ней не
     * приходит. Идеал — когда просветы у всех как можно ровнее и при этом
     * как можно шире: так средняя вершина ломаной встаёт ровно посередине.
     *
     * Вершины по очереди пробуют шагнуть в разные стороны; шаг принимается,
     * если просветы стали ровнее (`compareEven`), а самый узкий не просел.
     * Считается весь рисунок, а не одна
     * вершина: вершина, у которой просторно, отойдёт, если этим освободит
     * место тесным соседям. Шаг — только если рёбра вершины по дороге
     * ничего не задели, поэтому рисунок остаётся плоским. Когда никто
     * никуда не шагнул, шаг делится пополам.
     *
     * @param Edge[] $edges внутренние грани
     * @param array<int, Point2D> $coordinates
     *
     * @return array<int, array<int, Point2D>>
     */
    private function evenSteps(Edge $outerEdge, array $edges, array $coordinates): array
    {
        $neighbours = $this->clearance->getNeighbours($edges);
        $lines = $this->motion->getEdges($this->clearance->getNeighbours(array_merge([$outerEdge], $edges)));
        $fixed = array_flip($outerEdge->vertexes);
        $movable = array_values(array_filter(array_keys($neighbours), static fn (int $vertex): bool => ! isset($fixed[$vertex])));
        $incident = [];

        foreach ($lines as [$vertexA, $vertexB]) {
            $incident[$vertexA][] = $vertexB;
            $incident[$vertexB][] = $vertexA;
        }

        $steps = [$coordinates];
        $ideal = $this->getIdealLength($outerEdge, $coordinates);
        $cache = new ClearanceCache($this->geometry, $coordinates, $lines);

        // Сначала расширяются самые узкие места, потом, не давая самому
        // узкому просесть, выравнивается остальное: иначе выравнивание
        // начиналось бы с тесной догадки и держалось её уровня.
        // Каждый круг идёт, пока рисунок меняется больше, чем на точность:
        // шаг мельчает, когда шагов не находится или они почти ничего
        // не дают, и круг кончается, когда шаг стал меньше точности.
        // Повторять оба круга друг за другом бессмысленно: они меряют разное
        // и перетягивают рисунок друг у друга.
        foreach ([false, true] as $even) {
            $step = $even ? $ideal / 4 : $ideal / 2;
            $mark = $this->clearance->getScore($coordinates, $lines);

            for ($round = 0; $round < self::EVEN_ROUNDS && $step > $this->accuracy; $round++) {
                // Шаги ещё находятся, но рисунок почти не лучшеет: вершины
                // топчутся около своего места. Тогда шаг мельче.
                if ($round % self::EVEN_PATIENCE === self::EVEN_PATIENCE - 1) {
                    $score = $this->clearance->getScore($coordinates, $lines);

                    if (! $this->hasProgress($score, $mark)) {
                        $step /= 2;
                    }

                    $mark = $score;
                }

                $previous = $coordinates;
                $moves = [];

                foreach ($movable as $vertex) {
                    $moved = $this->getEvenMove($vertex, $coordinates, $lines, $incident, $step, $even, $cache);

                    if ($moved !== null) {
                        $coordinates[$vertex] = $moved;
                        $cache->move($vertex, $moved);
                        $moves[] = [$vertex, $moved];
                    }
                }

                if ($moves === []) {
                    $step /= 2;

                    continue;
                }

                // Вершины шагали по очереди, а картинка проигрывает шаг разом:
                // если по дороге что-то пересекается, шаг идёт по одной вершине.
                if (! $this->motion->isTransitionPlanar($previous, $coordinates, $lines)) {
                    $coordinates = $previous;

                    foreach ($moves as [$vertex, $moved]) {
                        $coordinates[$vertex] = $moved;
                        $steps[] = $coordinates;
                    }

                    continue;
                }

                $steps[] = $coordinates;
            }
        }


        return $steps;
    }

    /**
     * Лучший шаг вершины по просветам всего рисунка, или null.
     *
     * Для каждой другой вершины заранее известен её просвет без участия
     * этой (`ClearanceCache`): пока шагает одна, у остальных меняются только
     * расстояния до неё и до её рёбер.
     *
     * @param array<int, Point2D> $coordinates
     * @param array<int, array{int, int}> $lines
     * @param array<int, int[]> $incident
     */
    private function getEvenMove(int $vertex, array $coordinates, array $lines, array $incident, float $step, bool $even, ClearanceCache $cache): ?Point2D
    {
        $base = $cache->without($vertex);

        $own = $incident[$vertex] ?? [];
        $others = [];

        foreach ($base as $other => $clearance) {
            $point = $coordinates[$other];
            $neighbours = [];

            foreach ($own as $neighbour) {
                if ($neighbour !== $other) {
                    $neighbours[] = [$coordinates[$neighbour]->x, $coordinates[$neighbour]->y];
                }
            }

            $others[] = [$point->x, $point->y, $clearance, $neighbours];
        }

        $segments = [];

        foreach ($lines as [$vertexA, $vertexB]) {
            if ($vertexA !== $vertex && $vertexB !== $vertex) {
                $segments[] = [$coordinates[$vertexA]->x, $coordinates[$vertexA]->y, $coordinates[$vertexB]->x, $coordinates[$vertexB]->y];
            }
        }

        $box = [INF, INF, -INF, -INF];

        foreach ($own as $neighbour) {
            $box = [
                min($box[0], $coordinates[$neighbour]->x),
                min($box[1], $coordinates[$neighbour]->y),
                max($box[2], $coordinates[$neighbour]->x),
                max($box[3], $coordinates[$neighbour]->y),
            ];
        }

        $clearances = static fn (Point2D $at): array => self::getClearances($at->x, $at->y, $others, $segments, $box);
        $origin = $coordinates[$vertex];
        $best = $clearances($origin);
        $result = null;

        for ($direction = 0; $direction < self::EVEN_DIRECTIONS; $direction++) {
            $angle = 2 * M_PI * $direction / self::EVEN_DIRECTIONS;
            $candidate = new Point2D($origin->x + cos($angle) * $step, $origin->y + sin($angle) * $step);
            $score = $clearances($candidate);

            if (($even ? $this->compareEven($score, $best) : $this->compareLeximin($score, $best)) > 0 && $this->isFreeMove($vertex, $candidate, $own, $coordinates, $lines)) {
                [$best, $result] = [$score, $candidate];
            }
        }

        return $result;
    }

    /**
     * Просветы всех вершин по возрастанию, если шагающая вершина встанет
     * в (x, y). Считается на числах, без точек-объектов: это самое горячее
     * место расслабления, и формулы те же, что в `GeometryService::distance`
     * и `distanceToSegment`, — значения совпадают до бита.
     *
     * @param list<array{float, float, float, list<array{float, float}>}> $others другие вершины: x, y, просвет без шагающей, соседи шагающей кроме этой
     * @param list<array{float, float, float, float}> $segments чужие для шагающей рёбра
     * @param array{float, float, float, float} $box прямоугольник соседей шагающей вершины
     *
     * @return list<float>
     */
    private static function getClearances(float $x, float $y, array $others, array $segments, array $box): array
    {
        $result = [];
        $mine = INF;
        // Рёбра шагающей вершины лежат в прямоугольнике её соседей и её
        // самой: вершине, которая от этого прямоугольника дальше своего
        // просвета, шаг ничего не меняет — ни расстояния до вершины, ни
        // до её рёбер считать незачем.
        [$minX, $minY, $maxX, $maxY] = [min($box[0], $x), min($box[1], $y), max($box[2], $x), max($box[3], $y)];

        foreach ($others as [$pointX, $pointY, $clearance, $neighbours]) {
            $distance = sqrt(($pointX - $x) ** 2 + ($pointY - $y) ** 2);
            $mine = min($mine, $distance);
            $outsideX = max($minX - $pointX, .0, $pointX - $maxX);
            $outsideY = max($minY - $pointY, .0, $pointY - $maxY);

            if ($outsideX ** 2 + $outsideY ** 2 < $clearance ** 2) {
                $clearance = min($clearance, $distance);

                foreach ($neighbours as [$neighbourX, $neighbourY]) {
                    $clearance = min($clearance, self::toSegment($pointX, $pointY, $x, $y, $neighbourX, $neighbourY));
                }
            }

            $result[] = $clearance;
        }

        foreach ($segments as [$ax, $ay, $bx, $by]) {
            $outsideX = max(min($ax, $bx) - $x, .0, $x - max($ax, $bx));
            $outsideY = max(min($ay, $by) - $y, .0, $y - max($ay, $by));

            if ($outsideX ** 2 + $outsideY ** 2 < $mine ** 2) {
                $mine = min($mine, self::toSegment($x, $y, $ax, $ay, $bx, $by));
            }
        }

        $result[] = $mine;
        sort($result);

        return $result;
    }

    /**
     * `GeometryService::distanceToSegment` на числах.
     */
    private static function toSegment(float $pointX, float $pointY, float $ax, float $ay, float $bx, float $by): float
    {
        $x = $bx - $ax;
        $y = $by - $ay;
        $length = $x ** 2 + $y ** 2;

        if ($length < GeometryService::EPSILON) {
            return sqrt(($pointX - $ax) ** 2 + ($pointY - $ay) ** 2);
        }

        $ratio = max(.0, min(1.0, (($pointX - $ax) * $x + ($pointY - $ay) * $y) / $length));

        return sqrt(($pointX - ($ax + $x * $ratio)) ** 2 + ($pointY - ($ay + $y * $ratio)) ** 2);
    }

    /**
     * Стал ли рисунок заметно лучше: самый узкий просвет шире или просветы
     * в целом шире.
     *
     * @param float[] $now просветы по возрастанию
     * @param float[] $before
     */
    private function hasProgress(array $now, array $before): bool
    {
        return ($now[0] ?? .0) > ($before[0] ?? .0) + 10 * $this->accuracy
            || self::getLogSum($now) > self::getLogSum($before) + 1e-2;
    }

    /**
     * Сумма логарифмов просветов: тесная вершина весит больше просторной.
     *
     * @param float[] $clearances
     */
    private static function getLogSum(array $clearances): float
    {
        return array_sum(array_map(
            static fn (float $clearance): float => log(max($clearance, 1e-9)),
            $clearances,
        ));
    }

    /**
     * Просветы по возрастанию: чей первый заметно отличающийся шире, та
     * укладка и лучше.
     *
     * @param float[] $a
     * @param float[] $b
     */
    private function compareLeximin(array $a, array $b): int
    {
        foreach ($a as $number => $value) {
            $other = $b[$number] ?? .0;

            if (abs($value - $other) > $this->accuracy / 10) {
                return $value <=> $other;
            }
        }

        return 0;
    }

    /**
     * Какая укладка ровнее. Самый узкий просвет проседать не должен; при
     * этом условии лучше та, где просветы в целом ровнее и шире — по сумме
     * логарифмов: тесная вершина весит больше просторной, но и просторная
     * может уступить немного из своего запаса, если тесной от этого
     * заметно легче.
     *
     * @param float[] $a просветы по возрастанию
     * @param float[] $b
     */
    private function compareEven(array $a, array $b): int
    {
        if (($a[0] ?? .0) < ($b[0] ?? .0) - $this->accuracy / 10) {
            return -1;
        }

        $difference = self::getLogSum($a) - self::getLogSum($b);

        return abs($difference) < 1e-4 ? 0 : ($difference > 0 ? 1 : -1);
    }

    /**
     * Проедет ли вершина по прямой, не задев рёбрами ничего чужого. Сама
     * вершина через ребро пройти не может, не задев его своими рёбрами.
     *
     * @param int[] $neighbours
     * @param array<int, Point2D> $coordinates
     * @param array<int, array{int, int}> $edges
     */
    private function isFreeMove(int $vertex, Point2D $target, array $neighbours, array $coordinates, array $edges): bool
    {
        $origin = $coordinates[$vertex];
        // Всё, что заметают вершина и её рёбра, лежит в прямоугольнике
        // старого и нового места и соседей: рёбра вне его задеть нельзя.
        $xs = [$origin->x, $target->x];
        $ys = [$origin->y, $target->y];

        foreach ($neighbours as $neighbour) {
            $xs[] = $coordinates[$neighbour]->x;
            $ys[] = $coordinates[$neighbour]->y;
        }

        [$minX, $maxX, $minY, $maxY] = [min($xs), max($xs), min($ys), max($ys)];
        $edges = array_filter($edges, static fn (array $edge): bool => max($coordinates[$edge[0]]->x, $coordinates[$edge[1]]->x) >= $minX
            && min($coordinates[$edge[0]]->x, $coordinates[$edge[1]]->x) <= $maxX
            && max($coordinates[$edge[0]]->y, $coordinates[$edge[1]]->y) >= $minY
            && min($coordinates[$edge[0]]->y, $coordinates[$edge[1]]->y) <= $maxY);

        // Сама вершина не переходит через чужое ребро — даже через ребро,
        // которое сходится с её собственным в соседе: иначе у соседа
        // меняется порядок рёбер, а с ним и грани.
        foreach ($edges as [$vertexA, $vertexB]) {
            if ($vertexA !== $vertex && $vertexB !== $vertex
                && $this->geometry->segmentsIntersect($origin, $target, $coordinates[$vertexA], $coordinates[$vertexB])
            ) {
                return false;
            }
        }

        foreach ($neighbours as $neighbour) {
            $point = $coordinates[$neighbour];

            foreach ($edges as [$vertexA, $vertexB]) {
                if ($vertexA === $vertex || $vertexB === $vertex || $vertexA === $neighbour || $vertexB === $neighbour) {
                    continue;
                }

                $a = $coordinates[$vertexA];
                $b = $coordinates[$vertexB];

                if ($this->geometry->segmentsIntersectDuringMotion($origin, $target, $point, $point, $a, $a, $b, $b)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Длина ребра, при которой вершины равномерно заполняют внешнюю грань.
     *
     * @param array<int, Point2D> $coordinates
     */
    private function getIdealLength(Edge $outerEdge, array $coordinates): float
    {
        $polygon = array_map(static fn (int $vertex): Point2D => $coordinates[$vertex], $outerEdge->vertexes);
        $area = abs($this->geometry->doubleArea($polygon)) / 2;
        $count = max(count($coordinates), 1);

        return $area > 0 ? sqrt($area / $count) : 1.0;
    }
}
