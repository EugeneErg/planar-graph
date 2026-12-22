<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\ValueObjects\Edge;
use EugeneErg\Graphs\ValueObjects\Point2D;
use Generator;

/**
 * Расслабление подбором весов Татта (подробно — `relaxSteps`).
 *
 * @phpstan-type Model array{
 *     free: list<int>,
 *     outer: list<int>,
 *     links: list<array{int, int, int, int}>,
 *     around: list<list<array{int, int}>>,
 *     real: list<int>,
 *     lines: list<array{int, int}>,
 *     center: Point2D,
 *     radius: float,
 *     start: float,
 *     turn: float,
 *     measured: list<int>,
 *     wires: list<array{int, int, float}>,
 * }
 * @phpstan-type State array{value: float, gradient: array<int, float>, x: array<int, float>, y: array<int, float>, ox: array<int, float>, oy: array<int, float>}
 */
final readonly class TutteWeightsRelaxation implements RelaxationInterface
{
    /** Во сколько раз вес ребра самое большее отходит от единицы: e^LIMIT. */
    private const float LIMIT = 6.0;

    /** Сколько прошлых шагов помнит L-BFGS. */
    private const int MEMORY = 7;

    /** За сколько последних шагов судить, стоит ли искать дальше. */
    private const int WINDOW = 10;

    /** Сколько раз самое большее делится переход между кадрами, пока он не станет плоским. */
    private const int SPLITS = 6;

    /**
     * @param float $tolerance когда остановиться: если за последние шаги
     *     рисунок стал лучше меньше чем на эту долю. 0 — искать до упора
     */
    public function __construct(
        private GeometryService $geometry,
        private MotionService $motion,
        private ?RelaxationInterface $polish = null,
        private int $iterations = 300,
        private float $power = 8.0,
        private float $tolerance = 0.001,
    ) {
    }

    /**
     * Татт с весами: у каждого ребра склеенного графа и у каждого ребра звезды
     * свой вес, у каждой дуги окружности между вершинами внешнего поля своя
     * доля оборота. При положительных весах и выпуклой границе Татт плоский
     * всегда (теорема Татта), а со звездой в каждой грани граф — триангуляция,
     * и любой её плоский рисунок с выпуклой границей — Татт при каких-то весах
     * (теорема Флотера). Поэтому подбор весов перебирает плоские рисунки и
     * только их, а меняя веса, двигает все вершины разом.
     *
     * Подбираются веса под просветы: расстояния вершина — вершина и вершина —
     * чужое ребро. Минимум негладок, поэтому берётся его гладкая замена —
     * степенное среднее `(Σ d^-p)^(-1/p)`: при большом p это почти минимум,
     * но тесное место чуть шире весит и тогда, когда оно не самое тесное.
     * Градиент по всем весам сразу даёт одно решение сопряжённой системы,
     * ищет L-BFGS. Вершины внешнего поля остаются на своей окружности и в
     * своём порядке, поэтому граница выпукла при любых долях.
     *
     * Каждый шаг поиска — кадр. Кадры плоские по теореме, а переход между
     * ними проверяется отдельно: если по прямой что-то пересекается, шаг
     * дробится на промежуточные кадры по самим весам.
     *
     * @param Edge[] $edges внутренние грани
     * @param array<int, Point2D> $coordinates
     *
     * @return array<int, array<int, Point2D>>
     */
    public function relaxSteps(Edge $outerEdge, array $edges, array $coordinates): array
    {
        $result = $this->relaxDetailed($outerEdge, $edges, $coordinates);

        return array_merge($result['frames'], $result['polish']);
    }

    /**
     * То же расслабление по частям: кадры подбора весов и отдельно кадры
     * доводки. Последний кадр подбора — Татт со звёздами, а у него в каждой
     * грани есть точка, из которой видна она вся: на этом держится
     * выворачивание (`BallInsideOutService`).
     *
     * @param Edge[] $edges внутренние грани
     * @param array<int, Point2D> $coordinates
     *
     * @return array{frames: list<array<int, Point2D>>, polish: list<array<int, Point2D>>}
     */
    public function relaxDetailed(Edge $outerEdge, array $edges, array $coordinates): array
    {
        $model = $this->getModel($outerEdge, $edges, $coordinates);

        if ($model === null) {
            return ['frames' => [$coordinates], 'polish' => $this->polish($outerEdge, $edges, [$coordinates])];
        }

        $parameters = array_merge(array_fill(0, count($model['links']), .0), $this->getShares($model, $coordinates));
        [$x, $y] = $this->getStart($model, $coordinates);
        $state = $this->evaluate($model, $parameters, $x, $y);
        $frames = [$coordinates];
        $last = $this->toCoordinates($model, $state, $coordinates);

        if (! $this->motion->isTransitionPlanar($coordinates, $last, $model['lines'])) {
            return ['frames' => $frames, 'polish' => $this->polish($outerEdge, $edges, $frames)];
        }

        $frames[] = $last;

        foreach ($this->descend($model, $parameters, $state) as [$nextParameters, $next]) {
            $frames = array_merge($frames, $this->getFrames($model, $parameters, $nextParameters, $state, $next, $coordinates, $last));
            $last = $frames[count($frames) - 1];
            [$parameters, $state] = [$nextParameters, $next];
        }

        return ['frames' => $frames, 'polish' => $this->polish($outerEdge, $edges, $frames)];
    }

    /**
     * То же, но для проводки: подбирается не самый широкий просвет, а самая
     * короткая длина трасс, измеренная в просветах. Масштаб на такую цель
     * не влияет, и настраивать в ней нечего. Просветы и длина считаются
     * только по трассам: связки и рама невидимы, места им не нужно.
     *
     * Кадров тут нет: движение не показывают, а сам рисунок плоский
     * по теореме Татта.
     *
     * @param Edge[] $edges внутренние грани
     * @param array<int, Point2D> $coordinates
     * @param non-empty-list<array{int, int, float}> $wires трассы: концы и вес длины
     *
     * @return array<int, Point2D>
     */
    public function relaxWires(Edge $outerEdge, array $edges, array $coordinates, array $wires): array
    {
        $model = $this->getModel($outerEdge, $edges, $coordinates);

        if ($model === null) {
            return $coordinates;
        }

        $model['wires'] = $wires;
        $model['measured'] = array_values(array_unique(array_merge(...array_map(
            static fn (array $wire): array => [$wire[0], $wire[1]],
            $wires,
        ))));
        $parameters = array_merge(array_fill(0, count($model['links']), .0), $this->getShares($model, $coordinates));
        $state = $this->evaluate($model, $parameters, ...$this->getStart($model, $coordinates));

        foreach ($this->descend($model, $parameters, $state) as [, $next]) {
            $state = $next;
        }

        return $this->toCoordinates($model, $state, $coordinates);
    }

    /**
     * Спуск L-BFGS по весам: каждый шаг — новые параметры и рисунок по ним.
     *
     * @param Model $model
     * @param array<int, float> $parameters
     * @param State $state
     *
     * @return Generator<int, array{array<int, float>, State}>
     */
    private function descend(array $model, array $parameters, array $state): Generator
    {
        $history = [];
        $values = [];

        for ($iteration = 0; $iteration < $this->iterations; $iteration++) {
            $direction = $this->getDirection($state['gradient'], $history);
            $slope = self::dot($direction, $state['gradient']);

            if ($slope >= 0) {
                $direction = array_map(static fn (float $value): float => -$value, $state['gradient']);
                $slope = self::dot($direction, $state['gradient']);
                $history = [];
            }

            if ($slope > -1e-12) {
                break;
            }

            [$next, $nextParameters] = $this->search($model, $parameters, $state, $direction, $slope);

            // Направление L-BFGS не дало спуска — пробуем просто против градиента.
            if ($next === null && $history !== []) {
                $history = [];
                $direction = array_map(static fn (float $value): float => -$value, $state['gradient']);
                [$next, $nextParameters] = $this->search($model, $parameters, $state, $direction, self::dot($direction, $state['gradient']));
            }

            if ($next === null) {
                break;
            }

            yield [$nextParameters, $next];

            $change = array_map(static fn (float $a, float $b): float => $a - $b, $nextParameters, $parameters);
            $turn = array_map(static fn (float $a, float $b): float => $a - $b, $next['gradient'], $state['gradient']);

            // Кривизна вдоль шага отрицательна — в историю такой шаг не годится.
            if (self::dot($change, $turn) > 1e-12) {
                $history[] = [$change, $turn];
                $history = array_slice($history, -self::MEMORY);
            }

            [$parameters, $state] = [$nextParameters, $next];
            $values[] = $state['value'];

            // Один шаг бывает мелким и посреди спуска, поэтому смотрим
            // на несколько сразу. Значение — логарифм, и порог — это доля.
            if ($iteration >= self::WINDOW && $values[$iteration - self::WINDOW] - $state['value'] < $this->tolerance) {
                break;
            }
        }
    }

    /**
     * Доводка другим расслаблением. Веса дают лишь рисунки, где каждая грань
     * видна из своей звезды, и ищут гладкую замену минимума, а не сам минимум;
     * доводка шагами по вершинам добирает остаток и не даёт итогу выйти хуже,
     * чем у неё одной.
     *
     * @param Edge[] $edges
     * @param non-empty-list<array<int, Point2D>> $frames
     *
     * @return list<array<int, Point2D>>
     */
    private function polish(Edge $outerEdge, array $edges, array $frames): array
    {
        if ($this->polish === null) {
            return [];
        }

        $polished = $this->polish->relaxSteps($outerEdge, $edges, $frames[count($frames) - 1]);
        $result = [];

        foreach (array_slice($polished, 1) as $frame) {
            $result[] = $frame;
        }

        return $result;
    }

    /**
     * Склеенный граф со звёздами, окружность внешнего поля и порядок на ней.
     *
     * @param Edge[] $edges
     * @param array<int, Point2D> $coordinates
     *
     * @return Model|null null, если подбирать нечего
     */
    private function getModel(Edge $outerEdge, array $edges, array $coordinates): ?array
    {
        $outer = array_values(array_unique($outerEdge->vertexes));
        $isOuter = array_flip($outer);
        $real = array_keys($coordinates);
        $free = array_values(array_filter($real, static fn (int $vertex): bool => ! isset($isOuter[$vertex])));

        if ($free === [] || count($outer) < 3) {
            return null;
        }

        $circle = $this->getCircle($outer, $coordinates);

        if ($circle === null) {
            return null;
        }

        $pairs = [];
        $faces = array_filter($edges, static fn (Edge $face): bool => $face->vertexes !== $outerEdge->vertexes);

        foreach ([$outerEdge, ...$faces] as $face) {
            $walk = array_values($face->vertexes);
            $count = count($walk);

            foreach ($walk as $index => $vertex) {
                $next = $walk[($index + 1) % $count];

                if ($vertex !== $next) {
                    $pairs[min($vertex, $next).':'.max($vertex, $next)] = [min($vertex, $next), max($vertex, $next)];
                }
            }
        }

        $lines = array_values($pairs);
        $linked = array_flip(array_merge(...$lines));
        // Вершина без рёбер стоит где стоит: держать её нечему.
        $free = array_values(array_filter($free, static fn (int $vertex): bool => isset($linked[$vertex])));

        if ($free === []) {
            return null;
        }

        $real = array_values(array_filter($real, static fn (int $vertex): bool => isset($linked[$vertex])));
        $star = -1;

        foreach ($faces as $face) {
            foreach (array_unique($face->vertexes) as $vertex) {
                $pairs[$star.':'.$vertex] = [$star, $vertex];
            }

            $free[] = $star;
            $star--;
        }

        $index = array_flip($free);
        $outerIndex = array_flip($outer);
        $links = [];
        $around = array_fill(0, count($free), []);

        foreach ($pairs as [$a, $b]) {
            if (isset($isOuter[$a], $isOuter[$b])) {
                continue;
            }

            // Конец ребра: номер среди свободных или минус (1 + номер на окружности).
            $endA = isset($index[$a]) ? $index[$a] : -1 - $outerIndex[$a];
            $endB = isset($index[$b]) ? $index[$b] : -1 - $outerIndex[$b];
            $number = count($links);
            $links[] = [$endA, $endB, $a, $b];

            if ($endA >= 0) {
                $around[$endA][] = [$number, $endB];
            }

            if ($endB >= 0) {
                $around[$endB][] = [$number, $endA];
            }
        }

        return [
            'free' => $free,
            'outer' => $outer,
            'links' => $links,
            'around' => $around,
            'real' => $real,
            'lines' => $lines,
            'measured' => [],
            'wires' => [],
            ...$circle,
        ];
    }

    /**
     * Окружность, на которой стоит внешнее поле, угол его первой вершины
     * и направление обхода.
     *
     * @param list<int> $outer
     * @param array<int, Point2D> $coordinates
     *
     * @return array{center: Point2D, radius: float, start: float, turn: float}|null
     */
    private function getCircle(array $outer, array $coordinates): ?array
    {
        [$a, $b, $c] = [$coordinates[$outer[0]], $coordinates[$outer[1]], $coordinates[$outer[2]]];
        $d = 2 * ($a->x * ($b->y - $c->y) + $b->x * ($c->y - $a->y) + $c->x * ($a->y - $b->y));

        if (abs($d) < GeometryService::EPSILON) {
            return null;
        }

        $sa = $a->x ** 2 + $a->y ** 2;
        $sb = $b->x ** 2 + $b->y ** 2;
        $sc = $c->x ** 2 + $c->y ** 2;
        $center = new Point2D(
            ($sa * ($b->y - $c->y) + $sb * ($c->y - $a->y) + $sc * ($a->y - $b->y)) / $d,
            ($sa * ($c->x - $b->x) + $sb * ($a->x - $c->x) + $sc * ($b->x - $a->x)) / $d,
        );
        $radius = $this->geometry->distance($center, $a);

        foreach ($outer as $vertex) {
            if (abs($this->geometry->distance($center, $coordinates[$vertex]) - $radius) > 1e-6 * max(1.0, $radius)) {
                return null;
            }
        }

        $angle = static fn (Point2D $point): float => atan2($point->y - $center->y, $point->x - $center->x);
        $turn = $this->getTurn(array_map(static fn (int $vertex): float => $angle($coordinates[$vertex]), $outer));

        return $turn === null ? null : ['center' => $center, 'radius' => $radius, 'start' => $angle($a), 'turn' => $turn];
    }

    /**
     * В какую сторону обход идёт по окружности: +1 или -1, null — если
     * вершины стоят не по порядку.
     *
     * @param array<int, float> $angles
     */
    private function getTurn(array $angles): ?float
    {
        foreach ([1.0, -1.0] as $turn) {
            $total = .0;

            foreach (self::getGaps($angles, $turn) as $gap) {
                $total += $gap;
            }

            if (abs($total - 2 * M_PI) < 1e-6) {
                return $turn;
            }
        }

        return null;
    }

    /**
     * Дуги между соседями по обходу, в сторону обхода.
     *
     * @param array<int, float> $angles
     *
     * @return array<int, float>
     */
    private static function getGaps(array $angles, float $turn): array
    {
        $count = count($angles);
        $result = [];

        foreach ($angles as $index => $angle) {
            $result[] = fmod(fmod($turn * ($angles[($index + 1) % $count] - $angle), 2 * M_PI) + 2 * M_PI, 2 * M_PI);
        }

        return $result;
    }

    /**
     * Доли оборота в параметрах: логарифмы дуг, как они стоят сейчас.
     *
     * @param Model $model
     * @param array<int, Point2D> $coordinates
     *
     * @return array<int, float>
     */
    private function getShares(array $model, array $coordinates): array
    {
        $center = $model['center'];
        $angles = array_map(
            static fn (int $vertex): float => atan2($coordinates[$vertex]->y - $center->y, $coordinates[$vertex]->x - $center->x),
            $model['outer'],
        );

        return array_map(static fn (float $gap): float => log(max($gap, 1e-9)), self::getGaps($angles, $model['turn']));
    }

    /**
     * Начальное приближение для решателя: свободные вершины там, где стоят,
     * звёзды — в середине своих граней.
     *
     * @param Model $model
     * @param array<int, Point2D> $coordinates
     *
     * @return array{array<int, float>, array<int, float>}
     */
    private function getStart(array $model, array $coordinates): array
    {
        $x = [];
        $y = [];

        foreach ($model['free'] as $position => $vertex) {
            if ($vertex >= 0) {
                $x[] = $coordinates[$vertex]->x;
                $y[] = $coordinates[$vertex]->y;

                continue;
            }

            [$sumX, $sumY, $count] = [.0, .0, 0];

            foreach ($model['around'][$position] as [, $other]) {
                $point = $other >= 0 ? $coordinates[$model['free'][$other]] : $coordinates[$model['outer'][-1 - $other]];
                [$sumX, $sumY, $count] = [$sumX + $point->x, $sumY + $point->y, $count + 1];
            }

            $x[] = $sumX / max($count, 1);
            $y[] = $sumY / max($count, 1);
        }

        return [$x, $y];
    }

    /**
     * Рисунок при этих параметрах, гладкий минимум просветов и его градиент.
     *
     * @param Model $model
     * @param array<int, float> $parameters
     * @param array<int, float> $x начальное приближение
     * @param array<int, float> $y
     *
     * @return State
     */
    private function evaluate(array $model, array $parameters, array $x, array $y): array
    {
        $linkCount = count($model['links']);
        $weights = [];

        for ($number = 0; $number < $linkCount; $number++) {
            $weights[] = exp(self::LIMIT * tanh($parameters[$number]));
        }

        $shares = array_slice($parameters, $linkCount);
        [$angles, $fractions] = $this->getAngles($model, $shares);
        $ox = [];
        $oy = [];

        foreach ($angles as $angle) {
            $ox[] = $model['center']->x + $model['radius'] * cos($angle);
            $oy[] = $model['center']->y + $model['radius'] * sin($angle);
        }

        $diagonal = array_fill(0, count($model['free']), .0);
        $rightX = $diagonal;
        $rightY = $diagonal;

        foreach ($model['links'] as $number => [$a, $b]) {
            $weight = $weights[$number];

            foreach ([[$a, $b], [$b, $a]] as [$here, $there]) {
                if ($here < 0) {
                    continue;
                }

                $diagonal[$here] += $weight;

                if ($there < 0) {
                    $rightX[$here] += $weight * $ox[-1 - $there];
                    $rightY[$here] += $weight * $oy[-1 - $there];
                }
            }
        }

        $x = $this->solve($model['around'], $weights, $diagonal, $rightX, $x);
        $y = $this->solve($model['around'], $weights, $diagonal, $rightY, $y);
        [$value, $gradientX, $gradientY, $outerX, $outerY] = $this->getObjective($model, $x, $y, $ox, $oy);
        $adjointX = $this->solve($model['around'], $weights, $diagonal, $gradientX, array_fill(0, count($x), .0));
        $adjointY = $this->solve($model['around'], $weights, $diagonal, $gradientY, array_fill(0, count($y), .0));
        $gradient = [];

        foreach ($model['links'] as $number => [$a, $b]) {
            $ax = $a >= 0 ? $x[$a] : $ox[-1 - $a];
            $ay = $a >= 0 ? $y[$a] : $oy[-1 - $a];
            $bx = $b >= 0 ? $x[$b] : $ox[-1 - $b];
            $by = $b >= 0 ? $y[$b] : $oy[-1 - $b];
            $la = $a >= 0 ? [$adjointX[$a], $adjointY[$a]] : [.0, .0];
            $lb = $b >= 0 ? [$adjointX[$b], $adjointY[$b]] : [.0, .0];
            $weight = $weights[$number];
            $derivative = -$weight * (($la[0] - $lb[0]) * ($ax - $bx) + ($la[1] - $lb[1]) * ($ay - $by));
            $tanh = tanh($parameters[$number]);
            $gradient[] = $derivative * self::LIMIT * (1 - $tanh * $tanh);

            // Вершина окружности тянет соседа через правую часть системы.
            if ($a < 0 && $b >= 0) {
                $outerX[-1 - $a] += $weight * $adjointX[$b];
                $outerY[-1 - $a] += $weight * $adjointY[$b];
            } elseif ($b < 0 && $a >= 0) {
                $outerX[-1 - $b] += $weight * $adjointX[$a];
                $outerY[-1 - $b] += $weight * $adjointY[$a];
            }
        }

        // Угол i-й вершины — начало плюс оборот на сумму долей до неё.
        $count = count($angles);
        $byAngle = [];

        foreach ($angles as $position => $angle) {
            $byAngle[] = ($outerX[$position] * -sin($angle) + $outerY[$position] * cos($angle)) * $model['radius'];
        }

        $byFraction = array_fill(0, $count, .0);
        $tail = .0;

        for ($position = $count - 1; $position >= 1; $position--) {
            $tail += $byAngle[$position];
            $byFraction[$position - 1] = $tail * 2 * M_PI * $model['turn'];
        }

        $mean = self::dot($byFraction, $fractions);

        foreach ($fractions as $position => $fraction) {
            $gradient[] = $fraction * ($byFraction[$position] - $mean);
        }

        return ['value' => $value, 'gradient' => $gradient, 'x' => $x, 'y' => $y, 'ox' => $ox, 'oy' => $oy];
    }

    /**
     * Углы вершин окружности по долям оборота.
     *
     * @param Model $model
     * @param array<int, float> $shares
     *
     * @return array{array<int, float>, array<int, float>} углы и доли
     */
    private function getAngles(array $model, array $shares): array
    {
        $top = -INF;

        foreach ($shares as $share) {
            $top = max($top, $share);
        }

        $exponents = array_map(static fn (float $share): float => exp($share - $top), $shares);
        $total = array_sum($exponents);
        $fractions = array_map(static fn (float $value): float => $value / $total, $exponents);
        $angles = [];
        $sum = .0;

        foreach ($fractions as $fraction) {
            $angles[] = $model['start'] + $model['turn'] * 2 * M_PI * $sum;
            $sum += $fraction;
        }

        return [$angles, $fractions];
    }

    /**
     * Сопряжённые градиенты для взвешенного лапласиана свободных вершин.
     *
     * @param list<list<array{int, int}>> $around
     * @param array<int, float> $weights
     * @param array<int, float> $diagonal
     * @param array<int, float> $right
     * @param array<int, float> $value начальное приближение
     *
     * @return array<int, float>
     */
    private function solve(array $around, array $weights, array $diagonal, array $right, array $value): array
    {
        $size = count($right);
        $product = self::multiply($around, $weights, $diagonal, $value);
        $residual = [];

        for ($i = 0; $i < $size; $i++) {
            $residual[] = $right[$i] - $product[$i];
        }

        // Якоби: делить на диагональ — веса бывают в сотни раз разные.
        $preconditioned = [];

        for ($i = 0; $i < $size; $i++) {
            $preconditioned[] = $residual[$i] / $diagonal[$i];
        }

        $direction = $preconditioned;
        $norm = self::dot($residual, $preconditioned);
        $limit = 1e-26 * max(1.0, self::dot($right, $right));

        for ($step = 0; $step < 4 * $size + 10 && self::dot($residual, $residual) > $limit; $step++) {
            $applied = self::multiply($around, $weights, $diagonal, $direction);
            $curvature = self::dot($direction, $applied);

            if ($curvature <= 0.0) {
                break;
            }

            $alpha = $norm / $curvature;

            for ($i = 0; $i < $size; $i++) {
                $value[$i] += $alpha * $direction[$i];
                $residual[$i] -= $alpha * $applied[$i];
                $preconditioned[$i] = $residual[$i] / $diagonal[$i];
            }

            $next = self::dot($residual, $preconditioned);
            $beta = $next / $norm;
            $norm = $next;

            for ($i = 0; $i < $size; $i++) {
                $direction[$i] = $preconditioned[$i] + $beta * $direction[$i];
            }
        }

        return $value;
    }

    /**
     * Взвешенный лапласиан свободных вершин на вектор.
     *
     * @param list<list<array{int, int}>> $around
     * @param array<int, float> $weights
     * @param array<int, float> $diagonal
     * @param array<int, float> $vector
     *
     * @return array<int, float>
     */
    private static function multiply(array $around, array $weights, array $diagonal, array $vector): array
    {
        $result = [];

        foreach ($diagonal as $i => $value) {
            $sum = $value * $vector[$i];

            foreach ($around[$i] as [$number, $other]) {
                if ($other >= 0) {
                    $sum -= $weights[$number] * $vector[$other];
                }
            }

            $result[] = $sum;
        }

        return $result;
    }

    /**
     * Гладкий минимум просветов `(1/p) ln Σ d^-p` (меньше — лучше), у проводки
     * — вместе с логарифмом её длины (`relaxWires`), и его градиент по свободным вершинам и по вершинам окружности.
     *
     * @param Model $model
     * @param array<int, float> $x
     * @param array<int, float> $y
     * @param array<int, float> $ox
     * @param array<int, float> $oy
     *
     * @return array{float, array<int, float>, array<int, float>, array<int, float>, array<int, float>}
     */
    private function getObjective(array $model, array $x, array $y, array $ox, array $oy): array
    {
        // Места по номеру вершины. Это самое частое место расчёта, поэтому
        // тут одни числа: массив на каждое расстояние стоил дороже самого
        // расстояния.
        $px = [];
        $py = [];

        foreach ($model['free'] as $position => $vertex) {
            if ($vertex >= 0) {
                $px[$vertex] = $x[$position];
                $py[$vertex] = $y[$position];
            }
        }

        foreach ($model['outer'] as $position => $vertex) {
            $px[$vertex] = $ox[$position];
            $py[$vertex] = $oy[$position];
        }

        $vertexes = $model['wires'] === [] ? array_keys($px) : $model['measured'];
        $lines = $model['wires'] === [] ? $model['lines'] : $model['wires'];
        $count = count($vertexes);
        $pullX = array_fill_keys(array_keys($px), .0);
        $pullY = $pullX;
        // Квадраты расстояний: сначала между вершинами, потом от вершины до
        // чужого ребра, вместе с местом ближайшей точки на ребре.
        $squares = [];
        $ratios = [];

        for ($i = 0; $i < $count; $i++) {
            $ax = $px[$vertexes[$i]];
            $ay = $py[$vertexes[$i]];

            for ($j = $i + 1; $j < $count; $j++) {
                $dx = $ax - $px[$vertexes[$j]];
                $dy = $ay - $py[$vertexes[$j]];
                $squares[] = $dx * $dx + $dy * $dy;
            }
        }

        foreach ($lines as [$u, $v]) {
            $ux = $px[$u];
            $uy = $py[$u];
            $ex = $px[$v] - $ux;
            $ey = $py[$v] - $uy;
            $length = max($ex * $ex + $ey * $ey, 1e-18);

            foreach ($vertexes as $w) {
                if ($w === $u || $w === $v) {
                    continue;
                }

                $dx = $px[$w] - $ux;
                $dy = $py[$w] - $uy;
                $ratio = ($dx * $ex + $dy * $ey) / $length;
                $ratio = $ratio < .0 ? .0 : ($ratio > 1.0 ? 1.0 : $ratio);
                $dx -= $ratio * $ex;
                $dy -= $ratio * $ey;
                $ratios[] = $ratio;
                $squares[] = $dx * $dx + $dy * $dy;
            }
        }

        $minimum = max(min([INF, ...$squares]), 1e-24);
        $half = $this->power / 2;
        $sum = .0;
        $shares = [];

        foreach ($squares as $square) {
            $sum += $shares[] = ($minimum / max($square, 1e-24)) ** $half;
        }

        $value = -log($minimum) / 2 + log($sum) / $this->power;
        $number = 0;

        // Второй проход — тяга: у каждой пары производная её расстояния.
        for ($i = 0; $i < $count; $i++) {
            $a = $vertexes[$i];

            for ($j = $i + 1; $j < $count; $j++, $number++) {
                $b = $vertexes[$j];
                $coefficient = -$shares[$number] / ($sum * max($squares[$number], 1e-24));
                $gx = $coefficient * ($px[$a] - $px[$b]);
                $gy = $coefficient * ($py[$a] - $py[$b]);
                $pullX[$a] += $gx;
                $pullY[$a] += $gy;
                $pullX[$b] -= $gx;
                $pullY[$b] -= $gy;
            }
        }

        $offset = $number;

        foreach ($lines as [$u, $v]) {
            $ux = $px[$u];
            $uy = $py[$u];
            $ex = $px[$v] - $ux;
            $ey = $py[$v] - $uy;

            foreach ($vertexes as $w) {
                if ($w === $u || $w === $v) {
                    continue;
                }

                $ratio = $ratios[$number - $offset];
                $coefficient = -$shares[$number] / ($sum * max($squares[$number], 1e-24));
                $number++;
                $gx = $coefficient * ($px[$w] - $ux - $ratio * $ex);
                $gy = $coefficient * ($py[$w] - $uy - $ratio * $ey);
                $pullX[$w] += $gx;
                $pullY[$w] += $gy;
                $pullX[$u] -= (1 - $ratio) * $gx;
                $pullY[$u] -= (1 - $ratio) * $gy;
                $pullX[$v] -= $ratio * $gx;
                $pullY[$v] -= $ratio * $gy;
            }
        }

        // Длина проводки, измеренная в просветах: логарифмы складываются.
        if ($model['wires'] !== []) {
            $total = .0;

            foreach ($model['wires'] as [$u, $v, $weight]) {
                $total += $weight * max(hypot($px[$u] - $px[$v], $py[$u] - $py[$v]), 1e-12);
            }

            $value += log($total);

            foreach ($model['wires'] as [$u, $v, $weight]) {
                $dx = $px[$u] - $px[$v];
                $dy = $py[$u] - $py[$v];
                $coefficient = $weight / ($total * max(hypot($dx, $dy), 1e-12));
                $pullX[$u] += $coefficient * $dx;
                $pullY[$u] += $coefficient * $dy;
                $pullX[$v] -= $coefficient * $dx;
                $pullY[$v] -= $coefficient * $dy;
            }
        }

        $gradientX = [];
        $gradientY = [];
        $outerX = [];
        $outerY = [];

        foreach ($model['free'] as $vertex) {
            // Звёзды невидимы, их ничто не тянет.
            $gradientX[] = $pullX[$vertex] ?? .0;
            $gradientY[] = $pullY[$vertex] ?? .0;
        }

        foreach ($model['outer'] as $vertex) {
            $outerX[] = $pullX[$vertex];
            $outerY[] = $pullY[$vertex];
        }

        return [$value, $gradientX, $gradientY, $outerX, $outerY];
    }

    /**
     * Направление L-BFGS по истории шагов.
     *
     * @param array<int, float> $gradient
     * @param list<array{array<int, float>, array<int, float>}> $history
     *
     * @return array<int, float>
     */
    private function getDirection(array $gradient, array $history): array
    {
        $q = $gradient;
        $alphas = [];

        foreach (array_reverse($history, true) as $index => [$s, $y]) {
            $rho = 1 / self::dot($y, $s);
            $alphas[$index] = $rho * self::dot($s, $q);

            foreach ($q as $i => $value) {
                $q[$i] = $value - $alphas[$index] * $y[$i];
            }
        }

        if ($history !== []) {
            [$s, $y] = $history[count($history) - 1];
            $scale = self::dot($s, $y) / self::dot($y, $y);
            $q = array_map(static fn (float $value): float => $value * $scale, $q);
        }

        foreach ($history as $index => [$s, $y]) {
            $rho = 1 / self::dot($y, $s);
            $beta = $rho * self::dot($y, $q);

            foreach ($q as $i => $value) {
                $q[$i] = $value + $s[$i] * ($alphas[$index] - $beta);
            }
        }

        return array_map(static fn (float $value): float => -$value, $q);
    }

    /**
     * Шаг вдоль направления, пока значение убывает достаточно (Армихо),
     * и кривизна для L-BFGS положительна.
     *
     * @param Model $model
     * @param array<int, float> $parameters
     * @param State $state
     * @param array<int, float> $direction
     *
     * @return array{State|null, array<int, float>}
     */
    private function search(array $model, array $parameters, array $state, array $direction, float $slope): array
    {
        $step = 1.0;

        for ($attempt = 0; $attempt < 30; $attempt++) {
            $candidate = [];

            foreach ($parameters as $i => $value) {
                $candidate[] = $value + $step * $direction[$i];
            }

            $next = $this->evaluate($model, $candidate, $state['x'], $state['y']);

            if ($next['value'] <= $state['value'] + 1e-4 * $step * $slope) {
                return [$next, $candidate];
            }

            $step /= 2;
        }

        return [null, $parameters];
    }

    /**
     * Кадры шага: если переход по прямой задевает чужое, шаг дробится
     * по весам, и каждый промежуточный рисунок — тоже Татт, то есть плоский.
     *
     * @param Model $model
     * @param array<int, float> $from
     * @param array<int, float> $to
     * @param State $state
     * @param State $next
     * @param array<int, Point2D> $coordinates
     * @param array<int, Point2D> $last
     *
     * @return list<array<int, Point2D>>
     */
    private function getFrames(array $model, array $from, array $to, array $state, array $next, array $coordinates, array $last, int $depth = 0): array
    {
        $target = $this->toCoordinates($model, $next, $coordinates);

        if ($this->motion->isTransitionPlanar($last, $target, $model['lines'])) {
            return [$target];
        }

        if ($depth >= self::SPLITS) {
            return [$target];
        }

        $middle = array_map(static fn (float $a, float $b): float => ($a + $b) / 2, $from, $to);
        $half = $this->evaluate($model, $middle, $state['x'], $state['y']);
        $first = $this->getFrames($model, $from, $middle, $state, $half, $coordinates, $last, $depth + 1);

        return array_merge($first, $this->getFrames($model, $middle, $to, $half, $next, $coordinates, $first[count($first) - 1], $depth + 1));
    }

    /**
     * @param Model $model
     * @param State $state
     * @param array<int, Point2D> $coordinates
     *
     * @return array<int, Point2D>
     */
    private function toCoordinates(array $model, array $state, array $coordinates): array
    {
        foreach ($model['free'] as $position => $vertex) {
            if ($vertex >= 0) {
                $coordinates[$vertex] = new Point2D($state['x'][$position], $state['y'][$position]);
            }
        }

        foreach ($model['outer'] as $position => $vertex) {
            $coordinates[$vertex] = new Point2D($state['ox'][$position], $state['oy'][$position]);
        }

        return $coordinates;
    }

    /**
     * @param array<int, float> $a
     * @param array<int, float> $b
     */
    private static function dot(array $a, array $b): float
    {
        $sum = .0;

        foreach ($a as $i => $value) {
            $sum += $value * $b[$i];
        }

        return $sum;
    }
}
