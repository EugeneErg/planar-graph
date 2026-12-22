<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\ValueObjects\Point2D;

/**
 * Переход из рисунка конца выворачивания — рёбра на нём кривые — в итоговую
 * укладку, плоский в каждом кадре по теореме, а не по проверке.
 *
 * Конец поворота — плоский рисунок с кривыми рёбрами, итоговая укладка —
 * плоский рисунок с прямыми, и смешивать их по точкам нельзя: кривое ребро
 * у полюса обегает полкруга, и выпрямляясь, проходит поперёк чужих.
 * Поэтому переход идёт по весам Татта (Флотер — Готсман): если рисунок —
 * триангуляция с неподвижной выпуклой рамкой, то при положительных весах
 * плоский любой Татт, и, плавно меняя веса, получаешь плоский рисунок
 * в каждый момент.
 *
 * Триангуляция строится на склеенном графе со звёздами: у каждой его грани
 * звезда — точка, из которой видна вся грань, — и грань режется рёбрами
 * звезды на треугольники «звезда, концы ребра». Кривые рёбра и рёбра звёзд
 * в конце поворота — ломаные (`getParams`), каждый такой кривой
 * треугольник режется на настоящие (`getEars`). Бывшая внешняя грань
 * получает звезду в образе бесконечности — в середине круга; новая внешняя
 * звезды не имеет: от её вершин к полюсу идут радиальные рёбра до рамки.
 *
 * Шагов два, потому что общей триангуляции у кривого и прямого рисунков
 * может не быть: ломаная у полюса закручивается сильнее чем на пол-оборота,
 * и треугольник из её точек в прямом рисунке вырождается.
 *
 * 1. Выпрямление в своей триангуляции: точки ломаной получают веса
 *    «по половине соседям по ребру» — и ложатся на отрезок; вершины и звёзды —
 *    веса средних значений итоговой укладки, так что рисунок сразу идёт
 *    к ней, а не сжимается в точку.
 * 2. Переход в итоговую по триангуляции склеенного графа со звёздами без
 *    точек на рёбрах: она годится в обоих рисунках, и переход кончается
 *    ровно итоговой укладкой.
 */
final readonly class PlanarMorphService
{
    /** Насколько кривая может отойти от хорды своего куска ломаной. */
    private const float TOLERANCE = 2e-3;

    /** Самый длинный кусок ломаной. */
    private const float LONGEST = 0.25;

    private const int DEPTH = 14;

    /** Сколько раз самое большее уточняются ломаные, задевшие друг друга. */
    private const int REFINE = 30;

    /**
     * Рамка — на этом расстоянии от края круга проекции, но не дальше
     * половины пути от звезды нового внешнего поля до ближайшего ребра:
     * после поворота звезда — край круга, и рамка обязана обойти всё.
     */
    private const float FRAME = 0.04;

    /** Узлов рамки на полный оборот. */
    private const int RING = 128;

    /** Рамка итоговой укладки — за её окружностью. */
    private const float END_FRAME = 1.05;

    /** Сколько раз промежуток между состояниями можно делить пополам. */
    private const int REFINE_DEPTH = 6;

    /** Вес точки ломаной к узлам не на её ребре, когда ребро выпрямлено. */
    private const float STRAIGHT = 1e-9;

    /**
     * @param callable(Point2D): Point2D $turn где точка исходного рисунка окажется в конце поворота
     * @param array<int, Point2D> $start вершины до поворота; звезда нового внешнего поля — в начале координат
     * @param array<array-key, list<int>> $faces внутренние грани итоговой укладки — обходы
     * @param array-key $hole бывшая внешняя грань: её звезда — образ бесконечности
     * @param array<array-key, Point2D> $startStars звёзды остальных граней до поворота
     * @param list<int> $outer обход нового внешнего поля, без повторов вершин
     * @param array<int, Point2D> $end итоговая укладка, совмещённая с концом поворота: внешнее поле — на окружности вокруг начала координат
     * @param array<array-key, Point2D> $endStars звёзды граней в итоговой укладке
     * @param list<array{int, int}> $edges настоящие рёбра — их ломаные и отдаются, вместе с рёбрами нового внешнего поля
     *
     * @return list<array{vertexes: array<int, Point2D>, chains: array<string, array{params: list<float>, points: list<Point2D>}>}>|null
     *                                                                                                                                   кадры перехода, первый — конец поворота, время равномерное; null, если построить не удалось
     */
    public function morph(
        callable $turn,
        array $start,
        array $faces,
        int|string $hole,
        array $startStars,
        array $outer,
        array $end,
        array $endStars,
        array $edges,
        int $steps,
    ): ?array {
        if (count(array_unique($outer)) !== count($outer) || count($outer) < 3) {
            return null;
        }

        $gap = $this->getFrameGap($start, $faces, $hole, $startStars, $outer);
        $chains = $this->getChains($turn, $start, $faces, $hole, $startStars, $outer, $end, $endStars, $gap);

        if ($chains === null) {
            return null;
        }

        $extra = [];

        for ($round = 0; $round <= self::REFINE; $round++) {
            $drawing = $this->getDrawing($turn, $start, $outer, $faces, $hole, $startStars, $end, $endStars, $chains, $extra, $gap);
            $touching = $this->getTouching($drawing);

            if ($touching === []) {
                return $this->getFrames($drawing, $faces, $outer, $edges, $steps);
            }

            foreach ($touching as [$key, $low, $high]) {
                $extra[$key][] = ($low + $high) / 2;
            }
        }

        return null;
    }

    /**
     * Кривые рёбра склеенного графа и звёзд: откуда, куда и как идут
     * в обоих рисунках.
     *
     * @param callable(Point2D): Point2D $turn
     * @param array<int, Point2D> $start
     * @param array<array-key, list<int>> $faces
     * @param array<array-key, Point2D> $startStars
     * @param list<int> $outer
     * @param array<int, Point2D> $end
     * @param array<array-key, Point2D> $endStars
     * @param float $gap рамка — на этом расстоянии от звезды нового внешнего поля
     *
     * @return array<string, array{string, string, callable(float): Point2D, callable(float): Point2D}>|null
     */
    private function getChains(
        callable $turn,
        array $start,
        array $faces,
        int|string $hole,
        array $startStars,
        array $outer,
        array $end,
        array $endStars,
        float $gap,
    ): ?array {
        $result = [];
        $pairs = [];

        foreach ([...array_values($faces), $outer] as $walk) {
            $count = count($walk);

            foreach ($walk as $index => $vertex) {
                $next = $walk[($index + 1) % $count];

                if ($vertex !== $next) {
                    $pairs[min($vertex, $next).':'.max($vertex, $next)] = [min($vertex, $next), max($vertex, $next)];
                }
            }
        }

        foreach ($pairs as [$a, $b]) {
            $result['e:'.$a.':'.$b] = [
                'v:'.$a,
                'v:'.$b,
                static fn (float $share): Point2D => $turn(self::lerp($start[$a], $start[$b], $share)),
                static fn (float $share): Point2D => self::lerp($end[$a], $end[$b], $share),
            ];
        }

        foreach ($faces as $key => $walk) {
            if (! isset($endStars[$key]) || ($key !== $hole && ! isset($startStars[$key]))) {
                return null;
            }

            foreach (array_unique($walk) as $vertex) {
                $from = $key === $hole
                    // Из вершины бывшей внешней грани наружу, к бесконечности:
                    // после поворота это отрезок к середине круга.
                    ? static function (float $share) use ($turn, $start, $vertex): Point2D {
                        $point = $start[$vertex];
                        $length = hypot($point->x, $point->y);
                        $factor = 1 + (1 - $share) * (2 / $length - 1) * 0.999;

                        return $turn(new Point2D($point->x * $factor, $point->y * $factor));
                    }
                : static fn (float $share): Point2D => $turn(self::lerp($startStars[$key], $start[$vertex], $share));
                $result['s:'.$key.':'.$vertex] = [
                    'star:'.$key,
                    'v:'.$vertex,
                    $from,
                    static fn (float $share): Point2D => self::lerp($endStars[$key], $end[$vertex], $share),
                ];
            }
        }

        foreach ($outer as $vertex) {
            $point = $start[$vertex];
            $share = $gap / hypot($point->x, $point->y);
            $corner = self::getFrameCorner($end[$vertex]);
            $result['t:'.$vertex] = [
                'f:'.$vertex,
                'v:'.$vertex,
                static fn (float $part): Point2D => $turn(new Point2D(
                    $point->x * ($share + (1 - $share) * $part),
                    $point->y * ($share + (1 - $share) * $part),
                )),
                static fn (float $part): Point2D => self::lerp($corner, $end[$vertex], $part),
            ];
        }

        return $result;
    }

    /**
     * Насколько от звезды нового внешнего поля отстоит рамка до поворота:
     * поворот переводит расстояние от звезды в расстояние от края круга.
     *
     * @param array<int, Point2D> $start
     * @param array<array-key, list<int>> $faces
     * @param array<array-key, Point2D> $startStars
     * @param list<int> $outer
     */
    private function getFrameGap(array $start, array $faces, int|string $hole, array $startStars, array $outer): float
    {
        $nearest = self::FRAME * 2;
        $origin = new Point2D();
        $segments = [];

        foreach ([...array_values($faces), $outer] as $walk) {
            $count = count($walk);

            foreach ($walk as $index => $vertex) {
                $segments[] = [$start[$vertex], $start[$walk[($index + 1) % $count]]];
            }
        }

        foreach ($faces as $key => $walk) {
            if ($key === $hole) {
                continue;
            }

            foreach ($walk as $vertex) {
                $segments[] = [$startStars[$key], $start[$vertex]];
            }
        }

        foreach ($segments as [$a, $b]) {
            $nearest = min($nearest, self::toSegment($origin, $a, $b));
        }

        return $nearest / 2;
    }

    private static function toSegment(Point2D $point, Point2D $a, Point2D $b): float
    {
        $x = $b->x - $a->x;
        $y = $b->y - $a->y;
        $length = $x * $x + $y * $y;
        $ratio = $length > 0 ? max(.0, min(1.0, (($point->x - $a->x) * $x + ($point->y - $a->y) * $y) / $length)) : .0;

        return hypot($point->x - $a->x - $ratio * $x, $point->y - $a->y - $ratio * $y);
    }

    private static function getFrameCorner(Point2D $point): Point2D
    {
        $length = hypot($point->x, $point->y);
        $radius = self::END_FRAME * $length;

        return new Point2D($point->x / $length * $radius, $point->y / $length * $radius);
    }

    /**
     * Рисунок конца поворота ломаными и тот же граф в итоговой укладке.
     *
     * @param callable(Point2D): Point2D $turn
     * @param array<int, Point2D> $start
     * @param array<array-key, list<int>> $faces
     * @param array<array-key, Point2D> $startStars
     * @param list<int> $outer
     * @param array<int, Point2D> $end
     * @param array<array-key, Point2D> $endStars
     * @param array<string, array{string, string, callable(float): Point2D, callable(float): Point2D}> $chains
     * @param array<string, list<float>> $extra
     * @param float $gap рамка — на этом расстоянии от звезды нового внешнего поля
     *
     * @return array{
     *     from: list<Point2D>,
     *     to: list<Point2D>,
     *     names: array<string, int>,
     *     chains: array<string, array{nodes: list<int>, params: list<float>}>,
     *     ring: list<int>,
     *     segments: list<array{int, int, string, float, float}>,
     * }
     */
    private function getDrawing(
        callable $turn,
        array $start,
        array $outer,
        array $faces,
        int|string $hole,
        array $startStars,
        array $end,
        array $endStars,
        array $chains,
        array $extra,
        float $gap,
    ): array {
        $from = [];
        $to = [];
        $names = [];
        $add = static function (string $name, Point2D $p, Point2D $q) use (&$from, &$to, &$names): int {
            $names[$name] = count($from);
            $from[] = $p;
            $to[] = $q;

            return $names[$name];
        };

        foreach ($start as $vertex => $point) {
            $add('v:'.$vertex, $turn($point), $end[$vertex]);
        }

        foreach (array_keys($faces) as $key) {
            $add('star:'.$key, $key === $hole ? new Point2D() : $turn($startStars[$key]), $endStars[$key]);
        }

        foreach ($outer as $vertex) {
            $point = $start[$vertex];
            $share = $gap / hypot($point->x, $point->y);
            $add('f:'.$vertex, $turn(new Point2D($point->x * $share, $point->y * $share)), self::getFrameCorner($end[$vertex]));
        }

        $result = [];
        $segments = [];

        foreach ($chains as $key => [$head, $tail, $curve, $line]) {
            $params = $this->getParams($curve, $extra[$key] ?? []);
            $nodes = [$names[$head]];

            foreach ($params as $number => $param) {
                $nodes[] = $add($key.':'.$number, $curve($param), $line($param));
            }

            $nodes[] = $names[$tail];
            $all = [0.0, ...$params, 1.0];

            for ($i = 0; $i + 1 < count($nodes); $i++) {
                $segments[] = [$nodes[$i], $nodes[$i + 1], $key, $all[$i], $all[$i + 1]];
            }

            $result[$key] = ['nodes' => $nodes, 'params' => $all];
        }

        $ring = $this->getRing($outer, $names, $from, $to, $add, $gap);

        foreach ($ring as $i => $node) {
            $segments[] = [$node, $ring[($i + 1) % count($ring)], '', .0, .0];
        }

        return ['from' => $from, 'to' => $to, 'names' => $names, 'chains' => $result, 'ring' => $ring, 'segments' => $segments];
    }

    /**
     * Рамка: углы радиальных рёбер и узлы между ними по дуге. Итоговая
     * рамка — на своей окружности, с узлами в том же порядке.
     *
     * @param list<int> $outer
     * @param array<string, int> $names
     * @param list<Point2D> $from
     * @param list<Point2D> $to
     * @param callable(string, Point2D, Point2D): int $add
     * @param float $gap зазор между рамкой и рисунком
     *
     * @return list<int>
     */
    private function getRing(array $outer, array $names, array $from, array $to, callable $add, float $gap): array
    {
        $count = count($outer);
        $fromAngles = [];
        $toAngles = [];

        foreach ($outer as $vertex) {
            $fromAngles[] = atan2($from[$names['f:'.$vertex]]->y, $from[$names['f:'.$vertex]]->x);
            $toAngles[] = atan2($to[$names['f:'.$vertex]]->y, $to[$names['f:'.$vertex]]->x);
        }

        $sum = 0.0;

        for ($i = 0; $i < $count; $i++) {
            $sum += self::wrap($fromAngles[($i + 1) % $count] - $fromAngles[$i]);
        }

        $direction = $sum >= 0 ? 1.0 : -1.0;
        $fromRadius = hypot($from[$names['f:'.$outer[0]]]->x, $from[$names['f:'.$outer[0]]]->y);
        $toRadius = hypot($to[$names['f:'.$outer[0]]]->x, $to[$names['f:'.$outer[0]]]->y);
        $result = [];

        foreach ($outer as $i => $vertex) {
            $result[] = $names['f:'.$vertex];
            $fromGap = fmod($direction * ($fromAngles[($i + 1) % $count] - $fromAngles[$i]) + 4 * M_PI, 2 * M_PI);
            $toGap = fmod($direction * ($toAngles[($i + 1) % $count] - $toAngles[$i]) + 4 * M_PI, 2 * M_PI);
            // Хорда рамки прогибается внутрь: прогиб меньше половины зазора.
            $step = sqrt(2 * $gap / $fromRadius);
            $pieces = max(2, (int) (self::RING * $fromGap / (2 * M_PI)), (int) ceil($fromGap / $step));

            for ($j = 1; $j < $pieces; $j++) {
                $p = $fromAngles[$i] + $direction * $fromGap * $j / $pieces;
                $q = $toAngles[$i] + $direction * $toGap * $j / $pieces;
                $result[] = $add(
                    'r:'.$i.':'.$j,
                    new Point2D($fromRadius * cos($p), $fromRadius * sin($p)),
                    new Point2D($toRadius * cos($q), $toRadius * sin($q)),
                );
            }
        }

        return $result;
    }

    /**
     * Точки ломаной: делением пополам, пока кривая не отходит от хорды
     * куска, и ещё уточнения там, где ломаные задели друг друга.
     *
     * @param callable(float): Point2D $curve
     * @param list<float> $extra
     *
     * @return list<float>
     */
    private function getParams(callable $curve, array $extra): array
    {
        $result = [];
        $stack = [[0.0, 1.0, $curve(0.0), $curve(1.0), 0]];

        while ($stack !== []) {
            [$low, $high, $p, $q, $depth] = array_pop($stack);
            $middle = ($low + $high) / 2;
            $m = $curve($middle);
            $deviation = hypot($m->x - ($p->x + $q->x) / 2, $m->y - ($p->y + $q->y) / 2);

            if ($depth < self::DEPTH && ($depth < 1 || $deviation > self::TOLERANCE || hypot($q->x - $p->x, $q->y - $p->y) > self::LONGEST)) {
                $result[] = $middle;
                $stack[] = [$low, $middle, $p, $m, $depth + 1];
                $stack[] = [$middle, $high, $m, $q, $depth + 1];
            }
        }

        foreach ($extra as $param) {
            $result[] = $param;
        }

        sort($result);
        $unique = [];

        foreach ($result as $param) {
            if ($param > 0.0 && $param < 1.0 && ($unique === [] || $param - $unique[count($unique) - 1] > 1e-12)) {
                $unique[] = $param;
            }
        }

        return $unique;
    }

    /**
     * Куски ломаных, задевшие друг друга: какую ломаную и где уточнить.
     * Задевают они только от грубой выборки — сами кривые образы
     * непересекающихся отрезков, — поэтому уточнения сходятся.
     *
     * @param array{from: list<Point2D>, segments: list<array{int, int, string, float, float}>} $drawing
     *
     * @return list<array{string, float, float}>
     */
    private function getTouching(array $drawing): array
    {
        $points = $drawing['from'];
        $segments = $drawing['segments'];
        $cell = 0.05;
        $grid = [];

        foreach ($segments as $number => [$a, $b]) {
            $p = $points[$a];
            $q = $points[$b];

            for ($x = (int) floor(min($p->x, $q->x) / $cell); $x <= (int) floor(max($p->x, $q->x) / $cell); $x++) {
                for ($y = (int) floor(min($p->y, $q->y) / $cell); $y <= (int) floor(max($p->y, $q->y) / $cell); $y++) {
                    $grid[$x.':'.$y][] = $number;
                }
            }
        }

        $result = [];
        $seen = [];

        foreach ($grid as $list) {
            $count = count($list);

            for ($i = 0; $i < $count; $i++) {
                [$a, $b] = $segments[$list[$i]];

                for ($j = $i + 1; $j < $count; $j++) {
                    [$c, $d] = $segments[$list[$j]];

                    if ($a === $c || $a === $d || $b === $c || $b === $d) {
                        continue;
                    }

                    $pair = min($list[$i], $list[$j]).':'.max($list[$i], $list[$j]);

                    if (isset($seen[$pair])) {
                        continue;
                    }

                    $seen[$pair] = true;

                    if (self::touch($points[$a], $points[$b], $points[$c], $points[$d])) {
                        foreach ([$segments[$list[$i]], $segments[$list[$j]]] as [, , $key, $low, $high]) {
                            if ($key !== '') {
                                $result[] = [$key, $low, $high];
                            }
                        }
                    }
                }
            }
        }

        return $result;
    }

    private static function touch(Point2D $a, Point2D $b, Point2D $c, Point2D $d): bool
    {
        return self::orient($c, $d, $a) * self::orient($c, $d, $b) <= 0
            && self::orient($a, $b, $c) * self::orient($a, $b, $d) <= 0;
    }

    /**
     * Оба шага перехода.
     *
     * @param array{
     *     from: list<Point2D>,
     *     to: list<Point2D>,
     *     names: array<string, int>,
     *     chains: array<string, array{nodes: list<int>, params: list<float>}>,
     *     ring: list<int>,
     *     segments: list<array{int, int, string, float, float}>,
     * } $drawing
     * @param array<array-key, list<int>> $faces
     * @param list<int> $outer
     * @param list<array{int, int}> $edges
     *
     * @return list<array{vertexes: array<int, Point2D>, chains: array<string, array{params: list<float>, points: list<Point2D>}>}>|null
     */
    private function getFrames(array $drawing, array $faces, array $outer, array $edges, int $steps): ?array
    {
        ['from' => $from, 'to' => $to, 'names' => $names, 'chains' => $chains, 'ring' => $ring] = $drawing;
        $triangles = [];

        foreach ($this->getRegions($faces, $outer, $names, $chains, $ring) as $region) {
            $ears = $this->getEars($region, $from);

            if ($ears === null) {
                return null;
            }

            array_push($triangles, ...$ears);
        }

        $boundary = array_flip($ring);
        $rings = $this->getRings($triangles, $from, $boundary);

        // Шаг 1: ломаные выпрямляются, узлы склеенного графа идут к итоговой.
        $straight = $to;
        $along = [];

        foreach ($chains as $chain) {
            $nodes = $chain['nodes'];
            $last = count($nodes) - 1;

            for ($i = 1; $i < $last; $i++) {
                $straight[$nodes[$i]] = self::lerp($to[$nodes[0]], $to[$nodes[$last]], $i / $last);
                $along[$nodes[$i]] = [$nodes[$i - 1], $nodes[$i + 1]];
            }
        }

        $first = [];
        $second = [];

        foreach ($rings as $node => $around) {
            $weights = $this->getMeanValue($node, $around, $from);

            if ($weights === null) {
                return null;
            }

            $first[$node] = $weights;

            if (isset($along[$node])) {
                $raw = array_map(
                    static fn (int $other): float => in_array($other, $along[$node], true) ? 0.5 : self::STRAIGHT,
                    $around,
                );
                $total = array_sum($raw);
                $second[$node] = array_map(static fn (float $weight): float => $weight / $total, $raw);
            } else {
                $second[$node] = $this->getMeanValue($node, $around, $straight, true) ?? $weights;
            }
        }

        $result = [];
        $current = $from;
        $realChains = [];

        $count = count($outer);
        $pairs = $edges;

        foreach ($outer as $index => $vertex) {
            $pairs[] = [$vertex, $outer[($index + 1) % $count]];
        }

        foreach ($pairs as [$a, $b]) {
            $key = 'e:'.min($a, $b).':'.max($a, $b);

            if (! isset($chains[$key])) {
                return null;
            }

            $realChains[$key] = $chains[$key];
        }

        // Время здесь равномерное: разгон и торможение задаёт тот, кто
        // проигрывает переход, — иначе между шагами движение замирает.
        $result[] = $this->getFrame($from, $names, $realChains);

        $stepA = function (float $share, array $guess) use ($rings, $first, $second, $from, $boundary): array {
            /** @var array<int, Point2D> $guess */
            return $this->solve($rings, $first, $second, $share, $from, $guess, $boundary);
        };

        foreach ($this->getPath($stepA, $from, $triangles, $steps) as $layout) {
            $result[] = $this->getFrame($layout, $names, $realChains);
            $current = $layout;
        }

        // Шаг 2: склеенный граф со звёздами без точек на рёбрах.
        $kept = [];

        foreach ($names as $name => $node) {
            if (preg_match('/^(v|star|f|r):/', $name) === 1) {
                $kept[$node] = true;
            }
        }

        $coarse = [];

        foreach ($faces as $key => $walk) {
            $star = $names['star:'.$key];
            $count = count($walk);

            foreach ($walk as $index => $vertex) {
                $next = $walk[($index + 1) % $count];

                if ($vertex !== $next) {
                    $coarse[] = [$star, $names['v:'.$vertex], $names['v:'.$next]];
                }
            }
        }

        $count = count($outer);

        foreach ($outer as $index => $vertex) {
            $next = $outer[($index + 1) % $count];
            $from0 = array_search($names['f:'.$vertex], $ring, true);
            $polygon = [];

            for ($i = (int) $from0; $ring[$i] !== $names['f:'.$next]; $i = ($i + 1) % count($ring)) {
                $polygon[] = $ring[$i];
            }

            $polygon[] = $names['f:'.$next];
            $polygon[] = $names['v:'.$next];
            $polygon[] = $names['v:'.$vertex];
            $ears = $this->getEars($polygon, $current);

            if ($ears === null) {
                return null;
            }

            array_push($coarse, ...$ears);
        }

        // Треугольники должны быть годны в обоих рисунках.
        foreach ($coarse as [$a, $b, $c]) {
            $here = self::orient($current[$a], $current[$b], $current[$c]);
            $there = self::orient($to[$a], $to[$b], $to[$c]);

            if ($here === 0.0 || $there === 0.0 || ($here > 0) !== ($there > 0)) {
                return null;
            }
        }

        $coarseRings = $this->getRings($coarse, $current, $boundary);

        $begin = [];
        $finish = [];

        foreach ($coarseRings as $node => $around) {
            $here = $this->getMeanValue($node, $around, $current);
            $there = $this->getMeanValue($node, $around, $to);

            if ($here === null || $there === null) {
                return null;
            }

            $begin[$node] = $here;
            $finish[$node] = $there;
        }

        $origin = $current;
        $straightChains = [];

        foreach ($realChains as $key => $chain) {
            $nodes = $chain['nodes'];
            $straightChains[$key] = ['nodes' => [$nodes[0], $nodes[count($nodes) - 1]], 'params' => [0.0, 1.0]];
        }

        $stepB = function (float $share, array $guess) use ($origin, $ring, $to, $coarseRings, $begin, $finish, $boundary, $kept): array {
            /** @var array<int, Point2D> $guess */
            $frame = $origin;

            foreach ($ring as $node) {
                $frame[$node] = self::polar($origin[$node], $to[$node], $share);
            }

            $layout = $this->solve($coarseRings, $begin, $finish, $share, $frame, $guess, $boundary);

            if ($share >= 1.0) {
                foreach (array_keys($kept) as $node) {
                    $layout[$node] = $to[$node];
                }
            }

            return $layout;
        };

        foreach ($this->getPath($stepB, $origin, $coarse, $steps) as $layout) {
            $result[] = $this->getFrame($layout, $names, $straightChains);
        }

        return $result;
    }

    /**
     * Состояния перехода от доли 0 до 1. Между соседними состояниями
     * картинка идёт по прямой, а не по пути весов, и прямая плоская, только
     * если ни один треугольник по дороге не вывернулся. Где вывернулся,
     * промежуток делится пополам — новым состоянием по весам, — пока
     * не станет плоским.
     *
     * @param callable(float, array<int, Point2D>): array<int, Point2D> $state
     * @param array<int, Point2D> $start
     * @param list<array{int, int, int}> $triangles
     *
     * @return list<array<int, Point2D>>
     */
    private function getPath(callable $state, array $start, array $triangles, int $steps): array
    {
        $result = [];
        $previous = $start;
        $share = 0.0;

        for ($k = 1; $k <= $steps; $k++) {
            $next = $k / $steps;
            $layout = $state($next, $previous);
            array_push($result, ...$this->refine($state, $share, $previous, $next, $layout, $triangles, 0));
            [$previous, $share] = [$layout, $next];
        }

        return $result;
    }

    /**
     * @param callable(float, array<int, Point2D>): array<int, Point2D> $state
     * @param array<int, Point2D> $from
     * @param array<int, Point2D> $to
     * @param list<array{int, int, int}> $triangles
     *
     * @return non-empty-list<array<int, Point2D>> состояния после `$from`, последнее — `$to`
     */
    private function refine(callable $state, float $low, array $from, float $high, array $to, array $triangles, int $depth): array
    {
        if ($depth >= self::REFINE_DEPTH || $this->keepsOrientation($from, $to, $triangles)) {
            return [$to];
        }

        $middle = ($low + $high) / 2;
        $guess = [];

        foreach ($from as $node => $point) {
            $guess[$node] = self::lerp($point, $to[$node], 0.5);
        }

        $layout = $state($middle, $guess);

        return [
            ...$this->refine($state, $low, $from, $middle, $layout, $triangles, $depth + 1),
            ...$this->refine($state, $middle, $layout, $high, $to, $triangles, $depth + 1),
        ];
    }

    /**
     * Не вывернется ли треугольник, пока вершины идут по прямой. Площадь
     * движущегося треугольника — квадратный трёхчлен от времени; её знак
     * проверяется на концах и в вершине параболы.
     *
     * @param array<int, Point2D> $from
     * @param array<int, Point2D> $to
     * @param list<array{int, int, int}> $triangles
     */
    private function keepsOrientation(array $from, array $to, array $triangles): bool
    {
        foreach ($triangles as [$a, $b, $c]) {
            $ux = $from[$b]->x - $from[$a]->x;
            $uy = $from[$b]->y - $from[$a]->y;
            $vx = $from[$c]->x - $from[$a]->x;
            $vy = $from[$c]->y - $from[$a]->y;
            $dux = $to[$b]->x - $to[$a]->x - $ux;
            $duy = $to[$b]->y - $to[$a]->y - $uy;
            $dvx = $to[$c]->x - $to[$a]->x - $vx;
            $dvy = $to[$c]->y - $to[$a]->y - $vy;
            $constant = $ux * $vy - $uy * $vx;
            $linear = $ux * $dvy - $uy * $dvx + $dux * $vy - $duy * $vx;
            $square = $dux * $dvy - $duy * $dvx;
            $end = $constant + $linear + $square;

            if ($constant * $end <= 0.0) {
                return false;
            }

            if ($square !== 0.0) {
                $top = -$linear / (2 * $square);

                if ($top > 0.0 && $top < 1.0 && $constant * ($constant + $linear * $top + $square * $top * $top) <= 0.0) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Области, которые режутся на треугольники: у каждой грани — по
     * кривому треугольнику «звезда, ребро», у внешнего поля — по сектору
     * между рамкой и ребром.
     *
     * @param array<array-key, list<int>> $faces
     * @param list<int> $outer
     * @param array<string, int> $names
     * @param array<string, array{nodes: list<int>, params: list<float>}> $chains
     * @param list<int> $ring
     *
     * @return list<list<int>>
     */
    private function getRegions(array $faces, array $outer, array $names, array $chains, array $ring): array
    {
        $path = static function (int $a, int $b) use ($chains): array {
            $key = 'e:'.min($a, $b).':'.max($a, $b);
            $nodes = $chains[$key]['nodes'];

            return $a < $b ? $nodes : array_reverse($nodes);
        };
        $result = [];

        foreach ($faces as $key => $walk) {
            $count = count($walk);

            foreach ($walk as $index => $vertex) {
                $next = $walk[($index + 1) % $count];

                if ($vertex === $next) {
                    continue;
                }

                $toVertex = $chains['s:'.$key.':'.$vertex]['nodes'];
                $toNext = $chains['s:'.$key.':'.$next]['nodes'];
                $result[] = [
                    ...array_slice($toVertex, 0, -1),
                    ...array_slice($path($vertex, $next), 0, -1),
                    ...array_slice(array_reverse($toNext), 0, -1),
                ];
            }
        }

        $count = count($outer);

        foreach ($outer as $index => $vertex) {
            $next = $outer[($index + 1) % $count];
            $start = (int) array_search($names['f:'.$vertex], $ring, true);
            $polygon = [];

            for ($i = $start; $ring[$i] !== $names['f:'.$next]; $i = ($i + 1) % count($ring)) {
                $polygon[] = $ring[$i];
            }

            $result[] = [
                ...$polygon,
                ...array_slice($chains['t:'.$next]['nodes'], 0, -1),
                ...array_slice($path($next, $vertex), 0, -1),
                ...array_slice(array_reverse($chains['t:'.$vertex]['nodes']), 0, -1),
            ];
        }

        return $result;
    }

    /**
     * Отрезание ушей. Многоугольник простой, но с почти прямыми кусками,
     * поэтому ухо берётся только с положительной площадью.
     *
     * @param list<int> $polygon
     * @param array<int, Point2D> $points
     *
     * @return list<array{int, int, int}>|null
     */
    private function getEars(array $polygon, array $points): ?array
    {
        $area = 0.0;
        $count = count($polygon);

        for ($i = 0; $i < $count; $i++) {
            $p = $points[$polygon[$i]];
            $q = $points[$polygon[($i + 1) % $count]];
            $area += $p->x * $q->y - $q->x * $p->y;
        }

        if ($area < 0) {
            $polygon = array_reverse($polygon);
        }

        $result = [];

        while (count($polygon) > 3) {
            $count = count($polygon);
            $found = false;

            for ($i = 0; $i < $count; $i++) {
                $a = $polygon[($i + $count - 1) % $count];
                $b = $polygon[$i];
                $c = $polygon[($i + 1) % $count];

                $pa = $points[$a];
                $pb = $points[$b];
                $pc = $points[$c];
                $scale = hypot($pb->x - $pa->x, $pb->y - $pa->y) * hypot($pc->x - $pb->x, $pc->y - $pb->y);

                // Почти прямой угол ухом не берётся: треугольник вышел бы
                // вырожденным.
                if (self::orient($pa, $pb, $pc) <= 1e-9 * $scale) {
                    continue;
                }

                $inside = false;
                $tiny = 1e-12 * $scale;

                foreach ($polygon as $other) {
                    if ($other === $a || $other === $b || $other === $c) {
                        continue;
                    }

                    $point = $points[$other];

                    // Точки на продолжении сторон уха не мешают; на диагонали — мешают.
                    if (self::orient($pa, $pb, $point) > $tiny
                        && self::orient($pb, $pc, $point) > $tiny
                        && self::orient($pc, $pa, $point) >= -$tiny
                    ) {
                        $inside = true;

                        break;
                    }
                }

                if (! $inside) {
                    $result[] = [$a, $b, $c];
                    array_splice($polygon, $i, 1);
                    $found = true;

                    break;
                }
            }

            if (! $found) {
                return null;
            }
        }

        [$a, $b, $c] = $polygon;

        if (self::orient($points[$a], $points[$b], $points[$c]) <= 0) {
            return null;
        }

        $result[] = [$a, $b, $c];

        return $result;
    }

    /**
     * Соседи каждого внутреннего узла по кругу.
     *
     * @param list<array{int, int, int}> $triangles
     * @param array<int, Point2D> $points
     * @param array<int, int> $boundary
     *
     * @return array<int, list<int>>
     */
    private function getRings(array $triangles, array $points, array $boundary): array
    {
        $around = [];

        foreach ($triangles as [$a, $b, $c]) {
            $around[$a][$b] = $around[$a][$c] = true;
            $around[$b][$a] = $around[$b][$c] = true;
            $around[$c][$a] = $around[$c][$b] = true;
        }

        $result = [];

        foreach ($around as $node => $others) {
            if (isset($boundary[$node])) {
                continue;
            }

            $centre = $points[$node];
            $list = array_keys($others);
            usort($list, static fn (int $p, int $q): int => atan2($points[$p]->y - $centre->y, $points[$p]->x - $centre->x)
                <=> atan2($points[$q]->y - $centre->y, $points[$q]->x - $centre->x));
            $result[$node] = $list;
        }

        ksort($result);

        return $result;
    }

    /**
     * Веса средних значений (Флотер): с ними узел — ровно среднее соседей.
     * Положительны, если узел в ядре своего кольца; иначе — null, а при
     * `$clamp` отрицательные заменяются крошечными.
     *
     * @param list<int> $around
     * @param array<int, Point2D> $points
     *
     * @return list<float>|null
     */
    private function getMeanValue(int $node, array $around, array $points, bool $clamp = false): ?array
    {
        $centre = $points[$node];
        $count = count($around);
        $angles = [];

        for ($i = 0; $i < $count; $i++) {
            $p = $points[$around[$i]];
            $q = $points[$around[($i + 1) % $count]];
            $ax = $p->x - $centre->x;
            $ay = $p->y - $centre->y;
            $bx = $q->x - $centre->x;
            $by = $q->y - $centre->y;
            $angles[] = atan2($ax * $by - $ay * $bx, $ax * $bx + $ay * $by);
        }

        $weights = [];

        for ($i = 0; $i < $count; $i++) {
            $p = $points[$around[$i]];
            $distance = max(hypot($p->x - $centre->x, $p->y - $centre->y), 1e-300);
            $weights[] = (tan($angles[($i + $count - 1) % $count] / 2) + tan($angles[$i] / 2)) / $distance;
        }

        $top = -INF;
        $bottom = INF;

        foreach ($weights as $weight) {
            $top = max($top, $weight);
            $bottom = min($bottom, $weight);
        }

        if (! is_finite($top) || $top <= 0.0 || (! $clamp && $bottom <= 0.0)) {
            return null;
        }

        $weights = array_map(static fn (float $weight): float => max($weight, 1e-6 * $top), $weights);
        $sum = array_sum($weights);

        return array_map(static fn (float $weight): float => $weight / $sum, $weights);
    }

    /**
     * Татт со смесью весов: каждый узел — среднее соседей с весами
     * `(1 - доля) · первые + доля · вторые`. Решается BiCGSTAB с прошлого кадра.
     *
     * @param array<int, list<int>> $rings
     * @param array<int, list<float>> $first
     * @param array<int, list<float>> $second
     * @param array<int, Point2D> $fixed где стоят узлы рамки
     * @param array<int, Point2D> $guess
     * @param array<int, int> $boundary
     *
     * @return array<int, Point2D>
     */
    private function solve(array $rings, array $first, array $second, float $share, array $fixed, array $guess, array $boundary): array
    {
        $free = array_keys($rings);
        $index = array_flip($free);
        $rows = [];
        $rightX = [];
        $rightY = [];

        foreach ($free as $row => $node) {
            $cols = [];
            $bx = 0.0;
            $by = 0.0;

            foreach ($rings[$node] as $i => $other) {
                $weight = (1 - $share) * $first[$node][$i] + $share * $second[$node][$i];

                if (isset($index[$other])) {
                    $cols[] = [$index[$other], $weight];
                } else {
                    $bx += $weight * $fixed[$other]->x;
                    $by += $weight * $fixed[$other]->y;
                }
            }

            $rows[$row] = $cols;
            $rightX[] = $bx;
            $rightY[] = $by;
        }

        $x = $this->bicgstab($rows, $rightX, array_map(static fn (int $node): float => $guess[$node]->x, $free));
        $y = $this->bicgstab($rows, $rightY, array_map(static fn (int $node): float => $guess[$node]->y, $free));
        $result = $fixed;

        foreach ($free as $row => $node) {
            $result[$node] = new Point2D($x[$row], $y[$row]);
        }

        foreach (array_keys($boundary) as $node) {
            $result[$node] = $fixed[$node];
        }

        return $result;
    }

    /**
     * @param array<int, list<array{int, float}>> $rows строки матрицы без единицы на диагонали: (1 - Λ) x
     * @param list<float> $right
     * @param array<int, float> $x
     *
     * @return array<int, float>
     */
    private function bicgstab(array $rows, array $right, array $x): array
    {
        $size = count($right);
        $ax = self::multiply($rows, $x);
        $r = [];

        for ($i = 0; $i < $size; $i++) {
            $r[] = $right[$i] - $ax[$i];
        }

        $hat = $r;
        $rho = $alpha = $omega = 1.0;
        $v = $p = array_fill(0, $size, 0.0);
        $limit = 1e-26 * max(1.0, self::dot($right, $right));

        for ($step = 0; $step < 4 * $size + 50 && self::dot($r, $r) > $limit; $step++) {
            $next = self::dot($hat, $r);

            if ($next === 0.0) {
                break;
            }

            $beta = ($next / $rho) * ($alpha / $omega);
            $rho = $next;

            for ($i = 0; $i < $size; $i++) {
                $p[$i] = $r[$i] + $beta * ($p[$i] - $omega * $v[$i]);
            }

            $v = self::multiply($rows, $p);
            $denominator = self::dot($hat, $v);

            if ($denominator === 0.0) {
                break;
            }

            $alpha = $rho / $denominator;
            $s = [];

            for ($i = 0; $i < $size; $i++) {
                $s[] = $r[$i] - $alpha * $v[$i];
            }

            $t = self::multiply($rows, $s);
            $tt = self::dot($t, $t);
            $omega = $tt > 0 ? self::dot($t, $s) / $tt : 0.0;

            for ($i = 0; $i < $size; $i++) {
                $x[$i] += $alpha * $p[$i] + $omega * $s[$i];
                $r[$i] = $s[$i] - $omega * $t[$i];
            }

            if ($omega === 0.0) {
                break;
            }
        }

        return $x;
    }

    /**
     * @param array<int, list<array{int, float}>> $rows
     * @param array<int, float> $vector
     *
     * @return list<float>
     */
    private static function multiply(array $rows, array $vector): array
    {
        $result = [];

        foreach ($rows as $i => $row) {
            $sum = $vector[$i];

            foreach ($row as [$j, $weight]) {
                $sum -= $weight * $vector[$j];
            }

            $result[] = $sum;
        }

        return $result;
    }

    /**
     * @param array<int, float> $a
     * @param array<int, float> $b
     */
    private static function dot(array $a, array $b): float
    {
        $sum = 0.0;

        foreach ($a as $i => $value) {
            $sum += $value * $b[$i];
        }

        return $sum;
    }

    /**
     * @param array<int, Point2D> $points
     * @param array<string, int> $names
     * @param array<string, array{nodes: list<int>, params: list<float>}> $chains
     *
     * @return array{vertexes: array<int, Point2D>, chains: array<string, array{params: list<float>, points: list<Point2D>}>}
     */
    private function getFrame(array $points, array $names, array $chains): array
    {
        $vertexes = [];

        foreach ($names as $name => $node) {
            if (str_starts_with($name, 'v:')) {
                $vertexes[(int) substr($name, 2)] = $points[$node];
            }
        }

        $result = [];

        foreach ($chains as $key => $chain) {
            $result[$key] = [
                'params' => $chain['params'],
                'points' => array_map(static fn (int $node): Point2D => $points[$node], $chain['nodes']),
            ];
        }

        return ['vertexes' => $vertexes, 'chains' => $result];
    }

    private static function polar(Point2D $from, Point2D $to, float $share): Point2D
    {
        $r0 = hypot($from->x, $from->y);
        $r1 = hypot($to->x, $to->y);
        $a0 = atan2($from->y, $from->x);
        $turn = self::wrap(atan2($to->y, $to->x) - $a0);
        $radius = $r0 + ($r1 - $r0) * $share;
        $angle = $a0 + $turn * $share;

        return new Point2D($radius * cos($angle), $radius * sin($angle));
    }

    private static function wrap(float $angle): float
    {
        return fmod(fmod($angle + M_PI, 2 * M_PI) + 2 * M_PI, 2 * M_PI) - M_PI;
    }

    private static function orient(Point2D $a, Point2D $b, Point2D $c): float
    {
        return ($b->x - $a->x) * ($c->y - $a->y) - ($b->y - $a->y) * ($c->x - $a->x);
    }

    private static function lerp(Point2D $a, Point2D $b, float $share): Point2D
    {
        return new Point2D($a->x + ($b->x - $a->x) * $share, $a->y + ($b->y - $a->y) * $share);
    }
}
