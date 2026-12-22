<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\Aggregates\SliceAggregate;
use EugeneErg\Graphs\Exceptions\IncompatibleConstraintException;
use EugeneErg\Graphs\Exceptions\InvalidConnectionException;
use EugeneErg\Graphs\Exceptions\InvalidVertexValueException;
use EugeneErg\Graphs\Exceptions\NotPlanarGraphException;
use EugeneErg\Graphs\ValueObjects\ConstSlice;
use EugeneErg\Graphs\ValueObjects\Constraint\OuterFace;
use EugeneErg\Graphs\ValueObjects\InsideOutFrame;
use EugeneErg\Graphs\ValueObjects\Point2D;
use EugeneErg\Graphs\ValueObjects\RecordingSlice;
use EugeneErg\Graphs\ValueObjects\SliceInterface;
use Exception;

/**
 * Выворачивание: укладка переходит в ту же укладку, у которой внешним стало
 * другое поле.
 *
 * Плоскость сворачивается в сферу, сфера поворачивается так, чтобы полюс —
 * та точка, что на плоскости была бесконечностью, — ушёл внутрь выбранного
 * поля, и сфера разворачивается обратно. Поле, в котором оказался полюс,
 * охватывает теперь весь рисунок, то есть стало внешним. Поворот сферы —
 * непрерывное взаимно однозначное отображение, поэтому рёбра по дороге
 * друг друга не пересекают.
 *
 * Разворачивается сфера азимутальной равнопромежуточной проекцией, а не
 * стереографической. Стереографическая уводит полюс в бесконечность: ребро,
 * через которое он проходит, улетает за край, а всё остальное сжимается
 * в точку. Здесь полюс ложится на край круга, и картинка всё время одного
 * размера.
 *
 * Выпрямляется рисунок на ходу: к концу поворота он перетекает на сфере
 * в итоговую укладку, и последний кадр — ровно она. Начинается и кончается
 * выворачивание прямыми рёбрами, без отдельного шага выпрямления.
 */
final readonly class InsideOutService
{
    /**
     * Как далеко от южного полюса сферы ложится самая дальняя вершина:
     * 130° дуги из 180°. Ближе к северному полюсу — и рисунок
     * в начале поворота загибается крючками у края; дальше от него — и в
     * середине поворота всё жмётся к одной стороне.
     */
    private const float SPREAD = 2 * 130 / 180;

    /**
     * Позже этой доли поворота выпрямление не начинается, даже если полюс
     * проходит через ребро у самого конца: иначе выпрямлять пришлось бы
     * рывком.
     */
    private const float SETTLE_LATEST = 0.8;

    /** Итоговая укладка не выходит за этот радиус: круг проекции — радиуса 2. */
    private const float TARGET_LIMIT = 1.95;

    /**
     * Ребро, через которое проходит полюс, режется надвое в этой доле от
     * точки прохода: половины сходятся почти в точку и выглядят одним
     * ребром, а в момент прохода уходят на противоположные края.
     */
    private const float SPLIT = 1e-6;

    /**
     * Кадры возле прохода полюса через ребро, в долях всего угла: первый —
     * совсем рядом, каждый следующий дальше в `NEAR_RATIO` раз, пока не
     * выйдет за `NEAR_WINDOW`.
     *
     * Ребро не прячется: сменить внешнее поле без мгновенного скачка нельзя,
     * но скачок можно сделать таким коротким, что глаз его не увидит. Точка
     * ребра на расстоянии d от полюса обегает край круга, пока полюс
     * проходит отрезок порядка d, — поэтому кадры идут всё гуще к самому
     * проходу, и на каждом масштабе точки сдвигаются между кадрами
     * понемногу. Между двумя ближайшими к проходу кадрами — доли
     * миллисекунды: половины ребра перескакивают с края на край быстрее,
     * чем сменится кадр на экране.
     */
    private const float NEAR_FIRST = 2e-5;

    private const float NEAR_RATIO = 1.8;

    private const float NEAR_WINDOW = 0.03;

    /** Сколько до и после прохода полюса ребро бледное, в долях всего угла. */
    private const float FADE_WINDOW = 0.04;

    /** Сколько направлений оси поворота перебирается. */
    private const int AXES = 24;

    /** Точек на ребре и шагов по времени, по которым ищется проход полюса. */
    private const int CROSS_SAMPLES = 32;

    private const int CROSS_MOMENTS = 200;

    /** Сколько кадров превращения на сфере, кроме сгущения у проходов полюса. */
    private const int MORPH_MOMENTS = 60;

    /** Угол у вершины, начиная с которого ребру хватает обычного числа точек. */
    private const float WIDE_ANGLE = M_PI / 4;

    /** Больше стольких точек на ребре не бывает. */
    private const int MAX_SAMPLES = 200;

    /** Рёбра вершины, выходящие под меньшим углом, на рисунке сливаются. */
    private const float MERGED_ANGLE = M_PI / 180;

    /** Вершина ближе этой доли радиуса к краю круга лежит у самого полюса. */
    private const float RIM_BAND = 0.02;

    /** По какой точке ребра от вершины меряется, куда оно выходит. */
    private const int LEAVING_POINT = 6;

    /** Точек на ребре А, пока на сфере отматывается доводка. */
    private const int UNWIND_SAMPLES = 32;

    /** Насколько сдвигается по ребру точка прохода за шаг по времени. */
    private const float CROSS_MATCH = 0.15;

    /** Какую долю пути переход сжимается до размера итоговой укладки. */
    private const float SHRINK_SHARE = 0.3;

    /** Кривая ребра считается кусками не длиннее этого, в радиусах круга проекции. */
    private const float PIECE = 0.02;

    private const int MAX_DEPTH = 24;

    /**
     * Насколько ломаная, по которой меряется кривая ребра, может отходить
     * от неё. Рёбра вершины, вышедшие под малым углом, на сфере идут
     * в десятитысячных друг от друга, и грубее ломаная их перехлёстывает.
     */
    private const float CURVE_TOLERANCE = 2e-5;

    /** Скачок точки между кадрами, после которого ребро бледнеет, в радиусах круга. */
    private const float JUMP = 0.25;

    /** Сколько длины стоит поворот на радиан, в радиусах круга проекции. */
    private const float BEND = 0.12;

    /** Доли времени: обратная доводка и поворот вместе с переходом. */
    private const array PHASES = [0.06, 0.94];

    public function __construct(
        private PlanarService $planar,
        private GeometryService $geometry,
        private int $turnFrames = 56,
        private int $edgeSamples = 24,
        private ?TutteWeightsRelaxation $relaxation = null,
        private ?PlanarMorphService $morph = null,
        private int $morphFrames = 8,
        private ?MotionService $motion = null,
    ) {
    }

    /**
     * @param array<int, array<int, true>> $connections
     *
     * @return list<InsideOutFrame>
     *
     * @throws IncompatibleConstraintException
     * @throws NotPlanarGraphException
     * @throws InvalidConnectionException
     * @throws InvalidVertexValueException
     * @throws Exception
     */
    public function connectionsToFrames(
        array $connections,
        SliceInterface $slice,
        OuterFace $outerFace,
        float $radius = 100.0,
    ): array {
        $this->checkConnected($connections, $outerFace);
        $recording = new RecordingSlice($slice);

        if ($this->relaxation !== null && $this->morph !== null) {
            $frames = $this->getMorphedFrames($connections, $recording, $outerFace, $radius);

            if ($frames !== null) {
                return $frames;
            }
        }

        // Обе укладки должны быть одной и той же укладкой, различаться
        // только внешним полем. Поэтому развилки второй проходятся так же,
        // как первой: срез мог быть и случайным.
        $before = $this->planar->connectionsToCoordinates(
            $connections,
            new SliceAggregate($recording->getPath() === [] ? $recording : new ConstSlice($recording->getPath())),
            $radius,
        );
        $after = $this->planar->connectionsToCoordinates(
            $connections,
            new SliceAggregate(new ConstSlice($recording->getPath())),
            $radius,
            $outerFace,
        );
        $edges = $this->getEdges($connections);
        $plane = $this->normalize($before);
        $turn = $this->getTurn($plane, $outerFace);
        $crossings = $this->getCrossings($plane, $edges, $turn);
        $samples = $this->getSamples($crossings, $edges);
        $moments = $this->getTurnMoments($crossings, $turn[1]);
        $target = $this->getTarget($after, $plane, $turn);
        $settle = $this->getSettleStart($crossings);
        $frames = [];

        foreach ($moments as $moment) {
            $frames[] = $this->getTurnFrame($plane, $target, $edges, $samples, $turn, $moment, $settle);
        }

        $frames = $this->fade($frames, $moments, $crossings);

        return array_map(fn (InsideOutFrame $frame): InsideOutFrame => $this->scale($frame, $radius / 2), $frames);
    }

    /**
     * Выворачивание без смеси: поворот сферы на пол-оборота вокруг звезды
     * выбранного поля и переход по весам Татта в итоговую укладку
     * (`PlanarMorphService`). Каждый кадр плоский по теореме. Начинается
     * с обычной укладки: доводка сначала отматывается назад к Татту — у Татта
     * у каждой грани есть звезда, — а в конце проигрывается вперёд.
     *
     * null — если так не вышло (поле уже внешнее, у укладки нет звёзд, ...):
     * тогда работает прежняя смесь.
     *
     * @param array<int, array<int, true>> $connections
     *
     * @return list<InsideOutFrame>|null
     *
     * @throws IncompatibleConstraintException
     * @throws NotPlanarGraphException
     * @throws InvalidConnectionException
     * @throws InvalidVertexValueException
     * @throws Exception
     */
    private function getMorphedFrames(array $connections, RecordingSlice $recording, OuterFace $outerFace, float $radius): ?array
    {
        if ($this->relaxation === null || $this->morph === null) {
            return null;
        }

        $first = $this->planar->connectionsToModel($connections, new SliceAggregate($recording), $radius);
        $second = $this->planar->connectionsToModel(
            $connections,
            new SliceAggregate(new ConstSlice($recording->getPath())),
            $radius,
            $outerFace,
        );

        if ($first === null || $second === null || $outerFace->matches($first['outer'])) {
            return null;
        }

        $before = $this->relaxation->relaxDetailed($first['outer'], $first['faces'], $first['start']);
        $after = $this->relaxation->relaxDetailed($second['outer'], $second['faces'], $second['start']);
        $fieldKey = null;

        foreach ($first['faces'] as $key => $face) {
            if ($outerFace->matches($face)) {
                $fieldKey = $key;
            }
        }

        if ($fieldKey === null || ! isset($before['stars'][$fieldKey])) {
            return null;
        }

        // Грани второй укладки — те же грани, что у первой, кроме внешних.
        $hole = null;
        $starts = [];
        $walks = [];

        foreach ($second['faces'] as $key => $face) {
            $walks[$key] = array_values($face->vertexes);

            if ($face->vertexes === $first['outer']->vertexes) {
                $hole = $key;

                continue;
            }

            foreach ($first['faces'] as $otherKey => $other) {
                if ($other->vertexes === $face->vertexes && isset($before['stars'][$otherKey])) {
                    $starts[$key] = $before['stars'][$otherKey];
                }
            }

            if (! isset($starts[$key])) {
                return null;
            }
        }

        if ($hole === null) {
            return null;
        }

        $tutte = $before['frames'][count($before['frames']) - 1];
        $centre = $this->getPole(
            array_map(static fn (int $vertex): Point2D => $tutte[$vertex], array_values($first['faces'][$fieldKey]->vertexes)),
            $before['stars'][$fieldKey],
        );
        $farthest = 0.0;

        foreach ($tutte as $point) {
            $farthest = max($farthest, $this->geometry->distance($point, $centre));
        }

        $factor = self::SPREAD / $farthest;
        $toPlane = static fn (Point2D $point): Point2D => new Point2D(($point->x - $centre->x) * $factor, ($point->y - $centre->y) * $factor);
        $plane = array_map($toPlane, $tutte);
        $starts = array_map($toPlane, $starts);
        $edges = $this->getEdges($connections);
        $axis = $this->getAxis($plane, $edges);
        $turnPoint = static fn (Point2D $point): Point2D => self::down(self::rotate(self::up($point), $axis, M_PI));
        $outer = array_values($second['outer']->vertexes);
        $toEnd = $this->getEndTransform(
            $after['frames'][count($after['frames']) - 1],
            $after['stars'],
            array_diff_key($walks, [$hole => true]),
            $outer,
            array_map($turnPoint, $plane),
            array_map($turnPoint, $starts),
        );

        if ($toEnd === null) {
            return null;
        }

        // На сфере переход идёт к уменьшенной итоговой укладке: во весь
        // круг она легла бы вокруг полюса, и полюс резал бы её до самого
        // конца поворота. Во весь круг её разворачивает приближение.
        $fullEnd = $toEnd;
        $toEnd = static fn (Point2D $point): Point2D => self::lerp(new Point2D(), $fullEnd($point), self::SPREAD / self::TARGET_LIMIT);

        $end = array_map($toEnd, $after['frames'][count($after['frames']) - 1]);
        $morphed = $this->morph->morph(
            $turnPoint,
            $plane,
            $walks,
            $hole,
            $starts,
            $outer,
            $end,
            array_map($toEnd, $after['stars']),
            array_values($edges),
            $this->morphFrames,
        );

        if ($morphed === null) {
            return null;
        }

        // Весь путь по сфере — отмотка доводки А, переход и доводка Б —
        // одной цепочкой состояний в координатах конца поворота.
        $keys = array_keys($morphed[0]['chains']);
        $states = [];

        // Доводка А отматывается уже на сфере, а не отдельным шагом до
        // поворота: иначе вершины дёргаются ещё до того, как сфера тронулась.
        // На сфере рёбра А кривые: прямой отрезок рисунка, перенесённый
        // поворотом.
        foreach ($this->thin(array_reverse($before['polish']), array_values($edges)) as $layout) {
            $flat = array_map($toPlane, $layout);
            $chains = [];

            foreach ($keys as $key) {
                [, $a, $b] = explode(':', $key);
                $chains[$key] = self::getTurnedChain(
                    static fn (float $share): Point2D => $turnPoint(self::lerp($flat[(int) $a], $flat[(int) $b], $share)),
                );
            }

            $states[] = ['vertexes' => array_map($turnPoint, $flat), 'chains' => $chains, 'plane' => $flat];
        }

        // Начало перехода — тот же Татт, перенесённый поворотом: промежуток
        // от доводки А до него идёт по листу, а не по точкам на сфере.
        foreach ($morphed as $index => $state) {
            $states[] = $index === 0 ? $state + ['plane' => $plane] : $state;
        }

        foreach ($this->thin($after['polish'], array_values($edges), $after['frames'][count($after['frames']) - 1]) as $layout) {
            $points = array_map($toEnd, $layout);
            $chains = [];

            foreach ($keys as $key) {
                [, $a, $b] = explode(':', $key);
                $chains[$key] = ['params' => [0.0, 1.0], 'points' => [$points[(int) $a], $points[(int) $b]]];
            }

            $states[] = ['vertexes' => $points, 'chains' => $chains];
        }

        $states = $this->shrink($states);
        $path = self::getPath($states);
        $crossings = $this->getMovingCrossings($states, $path, $edges, $axis);
        $samples = $this->getSamples($crossings, $edges, $this->getSampleCounts($edges, [$plane, $end]));
        $sphere = $this->getSphereFrames($edges, $samples, $crossings, $states, $path, $axis);

        return array_map(
            fn (InsideOutFrame $frame): InsideOutFrame => $this->scale($frame, $radius / 2),
            $this->schedule([[], $sphere]),
        );
    }

    /**
     * Прямой отрезок рисунка, перенесённый поворотом, ломаной. Точки ставятся
     * делением пополам, пока ломаная не ляжет на кривую: возле полюса
     * поворот растягивает крошечный кусок отрезка на полкруга, и ломаная
     * по равномерным долям срезала бы его хордой — ребро рисовалось
     * с петлями.
     *
     * @param callable(float): Point2D $at
     *
     * @return array{params: list<float>, points: list<Point2D>}
     */
    private static function getTurnedChain(callable $at): array
    {
        $params = [0.0];
        $points = [$at(0.0)];
        $stack = [[1.0, $at(1.0), 0]];
        $low = 0.0;

        while ($stack !== []) {
            [$high, $point, $depth] = $stack[count($stack) - 1];
            $previous = $points[count($points) - 1];
            $middle = ($low + $high) / 2;
            $middlePoint = $at($middle);
            $mid = self::lerp($previous, $point, 0.5);

            if ($depth < self::MAX_DEPTH && (
                $high - $low > 1 / self::UNWIND_SAMPLES
                || hypot($middlePoint->x - $mid->x, $middlePoint->y - $mid->y) > self::PIECE / 20
            )) {
                $stack[] = [$middle, $middlePoint, $depth + 1];

                continue;
            }

            array_pop($stack);
            $params[] = $high;
            $points[] = $point;
            $low = $high;
        }

        return ['params' => $params, 'points' => $points];
    }

    /**
     * Сколько точек нужно ребру. Два ребра, выходящие из вершины под малым
     * углом, на сфере идут длинными почти параллельными кривыми, и хорды
     * ломаных с обычным числом точек перехлёстываются, хотя сами кривые
     * не пересекаются. Точек ребру тем больше, чем уже угол у его концов
     * в начальном и итоговом рисунке.
     *
     * @param array<string, array{int, int}> $edges
     * @param list<array<int, Point2D>> $layouts
     *
     * @return array<string, int>
     */
    private function getSampleCounts(array $edges, array $layouts): array
    {
        $directions = [];

        foreach ($layouts as $index => $layout) {
            foreach ($edges as $key => [$a, $b]) {
                $directions[$index][$a][$key] = atan2($layout[$b]->y - $layout[$a]->y, $layout[$b]->x - $layout[$a]->x);
                $directions[$index][$b][$key] = atan2($layout[$a]->y - $layout[$b]->y, $layout[$a]->x - $layout[$b]->x);
            }
        }

        $result = [];

        foreach ($edges as $key => [$a, $b]) {
            $narrowest = M_PI;

            foreach ($directions as $around) {
                foreach ([$a, $b] as $vertex) {
                    foreach ($around[$vertex] as $other => $direction) {
                        if ($other !== $key) {
                            $narrowest = min($narrowest, abs(self::wrapAngle($direction - $around[$vertex][$key])));
                        }
                    }
                }
            }

            $result[$key] = (int) min(self::MAX_SAMPLES, max($this->edgeSamples, ceil($this->edgeSamples * self::WIDE_ANGLE / max($narrowest, 1e-6))));
        }

        return $result;
    }

    /**
     * Поворот сферы, и на нём же — превращение раскладки: пока сфера
     * поворачивается, раскладка А на ней превращается в раскладку Б. Кадр —
     * состояние превращения, перенесённое назад на остаток поворота; перенос —
     * поворот сферы, то есть гомеоморфизм, и плоское остаётся плоским.
     * Превращение идёт от первого кадра поворота до последнего: в начале на
     * сфере ровно А, в конце ровно Б.
     *
     * @param array<string, array{int, int}> $edges
     * @param array<string, list<list<float>>> $samples
     * @param array<string, list<array{float, float}>> $crossings
     * @param list<array{vertexes: array<int, Point2D>, chains: array<string, array{params: list<float>, points: list<Point2D>}>, plane?: array<int, Point2D>, factor?: float}> $states
     * @param list<float> $path
     * @param array{float, float, float} $axis
     *
     * @return list<InsideOutFrame>
     */
    private function getSphereFrames(array $edges, array $samples, array $crossings, array $states, array $path, array $axis): array
    {
        $moments = $this->getTurnMoments($crossings, M_PI);

        // Рисунок меняется всю дорогу, поэтому кадры нужны и вдали от
        // проходов полюса, а не только возле них.
        for ($k = 1; $k < self::MORPH_MOMENTS; $k++) {
            $moments[] = self::ease($k / self::MORPH_MOMENTS);
        }

        sort($moments);
        $moments = array_values(array_unique($moments, SORT_REGULAR));
        $frames = [];

        foreach ($moments as $moment) {
            $frames[] = $this->getSphereFrame($states, $path, $moment, $moment, $edges, $samples, $axis);
        }

        return $this->fade($frames, $moments, $crossings);
    }

    /**
     * Где и когда полюс проходит через рёбра движущегося рисунка. Полюс идёт
     * по большому кругу от середины круга к краю; ребро он проходит там, где
     * ребро пересекает этот круг, в тот момент, когда сам доходит до точки
     * пересечения. Рисунок при этом меняется, поэтому точки пересечения
     * ищутся на каждом шаге сетки по времени, а проход уточняется делением
     * пополам.
     *
     * @param list<array{vertexes: array<int, Point2D>, chains: array<string, array{params: list<float>, points: list<Point2D>}>, plane?: array<int, Point2D>, factor?: float}> $states
     * @param list<float> $path
     * @param array<string, array{int, int}> $edges
     * @param array{float, float, float} $axis
     *
     * @return array<string, list<array{float, float}>> доля ребра и момент прохода
     */
    private function getMovingCrossings(array $states, array $path, array $edges, array $axis): array
    {
        $side = [$axis[1], -$axis[0], 0.0];
        $probe = self::rotate([0.0, 0.0, 1.0], $axis, M_PI / 2);
        $sign = self::dot($probe, $side) >= 0 ? 1.0 : -1.0;
        $result = [];

        foreach ($edges as $key => [$a, $b]) {
            // Точки пересечения ребра с кругом полюса в момент m: доля ребра
            // и насколько полюс до неё не дошёл.
            $find = function (float $moment) use ($states, $path, $a, $b, $axis, $side, $sign): array {
                $share = self::getShare($path, $moment);
                $at = fn (float $along): array => self::up($this->getStatePoint($states, $share, $a, $b, $along, $axis));
                $found = [];
                $previous = self::dot($at(0.0), $axis);

                for ($k = 1; $k <= self::CROSS_SAMPLES; $k++) {
                    $current = self::dot($at($k / self::CROSS_SAMPLES), $axis);

                    if ($previous * $current < 0) {
                        [$low, $high] = [($k - 1) / self::CROSS_SAMPLES, $k / self::CROSS_SAMPLES];

                        for ($i = 0; $i < 30; $i++) {
                            $middle = ($low + $high) / 2;

                            if (self::dot($at($low), $axis) * self::dot($at($middle), $axis) <= 0) {
                                $high = $middle;
                            } else {
                                $low = $middle;
                            }
                        }

                        $along = ($low + $high) / 2;
                        // Точки на другой половине круга полюс не проходит:
                        // у них разность отрицательна всегда.
                        $found[] = [$along, self::getCircleAngle($at($along), $side, $sign) - (1 - $moment) * M_PI];
                    }

                    $previous = $current;
                }

                return $found;
            };

            $passes = [];
            $before = $find(0.0);

            for ($k = 1; $k <= self::CROSS_MOMENTS; $k++) {
                $moment = $k / self::CROSS_MOMENTS;
                $after = $find($moment);

                foreach ($before as [$along, $gap]) {
                    $match = self::nearest($after, $along);

                    if ($match === null || $gap * $match[1] > 0 || abs($gap) > 1.0 || abs($match[1]) > 1.0) {
                        continue;
                    }

                    [$low, $high, $lowGap, $share] = [$moment - 1 / self::CROSS_MOMENTS, $moment, $gap, $along];

                    for ($i = 0; $i < 30; $i++) {
                        $middle = ($low + $high) / 2;
                        $there = self::nearest($find($middle), $share);

                        if ($there === null) {
                            break;
                        }

                        $share = $there[0];

                        if ($lowGap * $there[1] <= 0) {
                            $high = $middle;
                        } else {
                            [$low, $lowGap] = [$middle, $there[1]];
                        }
                    }

                    $passes[] = [$share, ($low + $high) / 2];
                }

                $before = $after;
            }

            if ($passes !== []) {
                $result[$key] = $passes;
            }
        }

        return $result;
    }

    /**
     * Угол точки по кругу полюса: у полюса в момент m он равен (1 - m)π.
     *
     * @param array{float, float, float} $point
     * @param array{float, float, float} $side
     */
    private static function getCircleAngle(array $point, array $side, float $sign): float
    {
        return atan2($sign * self::dot($point, $side), $point[2]);
    }

    /**
     * Пересечение с ближайшей долей ребра.
     *
     * @param list<array{float, float}> $found
     *
     * @return array{float, float}|null
     */
    private static function nearest(array $found, float $along): ?array
    {
        $best = null;

        foreach ($found as $item) {
            if (abs($item[0] - $along) < self::CROSS_MATCH && ($best === null || abs($item[0] - $along) < abs($best[0] - $along))) {
                $best = $item;
            }
        }

        return $best;
    }

    /**
     * Ось поворота. Полюс идёт к звезде поля по прямой из бесконечности,
     * и чем раньше он войдёт в поле, тем раньше на сфере можно начать
     * переход: пока полюс режет рёбра, рисунок держится за исходный.
     * Направление выбирается то, при котором последний проход полюса через
     * ребро наступает раньше всего.
     *
     * @param array<int, Point2D> $plane
     * @param array<string, array{int, int}> $edges
     *
     * @return array{float, float, float}
     */
    private function getAxis(array $plane, array $edges): array
    {
        $best = [1.0, 0.0, 0.0];
        $earliest = INF;

        for ($k = 0; $k < self::AXES; $k++) {
            $angle = 2 * M_PI * $k / self::AXES;
            $axis = [cos($angle), sin($angle), 0.0];
            $last = 0.0;

            foreach ($this->getCrossings($plane, $edges, [$axis, M_PI]) as $passes) {
                foreach ($passes as [, $pass]) {
                    $last = max($last, $pass);
                }
            }

            if ($last < $earliest - 1e-9) {
                $earliest = $last;
                $best = $axis;
            }
        }

        return $best;
    }

    /**
     * Доля пройденного пути у каждого состояния: путь меряется сдвигом
     * вершин, а не числом состояний. Иначе доводка — много состояний
     * и почти никакого движения — забрала бы себе большую часть времени,
     * а выпрямление проскочило бы за миг.
     *
     * @param list<array{vertexes: array<int, Point2D>, chains: array<string, array{params: list<float>, points: list<Point2D>}>, plane?: array<int, Point2D>, factor?: float}> $states
     *
     * @return list<float>
     */
    private static function getPath(array $states): array
    {
        $lengths = [0.0];

        for ($k = 1, $count = count($states); $k < $count; $k++) {
            $step = 0.0;

            foreach ($states[$k]['vertexes'] as $vertex => $point) {
                $previous = $states[$k - 1]['vertexes'][$vertex];
                $step = max($step, hypot($point->x - $previous->x, $point->y - $previous->y));
            }

            // У каждого состояния хоть немного времени: иначе два соседних
            // слились бы в один момент.
            $lengths[] = $lengths[$k - 1] + $step + 1e-3;
        }

        $total = $lengths[count($lengths) - 1];

        return array_map(static fn (float $length): float => $total > 0 ? $length / $total : 0.0, $lengths);
    }

    /**
     * Номер состояния (дробный) по доле пройденного пути.
     *
     * @param list<float> $path
     */
    private static function getShare(array $path, float $progress): float
    {
        $count = count($path);

        for ($k = 1; $k < $count; $k++) {
            if ($path[$k] >= $progress) {
                $span = $path[$k] - $path[$k - 1];

                return $k - 1 + ($span > 0 ? ($progress - $path[$k - 1]) / $span : 1.0);
            }
        }

        return (float) ($count - 1);
    }

    /**
     * Путь перехода сжимается от размера начала к размеру конца ровно,
     * без раздувания посередине: выпрямление раздвигает рисунок к краю
     * круга, а там его режет полюс.
     * Состояние сжимается к середине — это гомеоморфизм, плоское остаётся
     * плоским.
     *
     * @param list<array{vertexes: array<int, Point2D>, chains: array<string, array{params: list<float>, points: list<Point2D>}>, plane?: array<int, Point2D>, factor?: float}> $states
     *
     * @return list<array{vertexes: array<int, Point2D>, chains: array<string, array{params: list<float>, points: list<Point2D>}>, plane?: array<int, Point2D>, factor?: float}>
     */
    private function shrink(array $states): array
    {
        $radii = [];

        foreach ($states as $index => $state) {
            $radius = 0.0;

            foreach ($state['chains'] as $chain) {
                foreach ($chain['points'] as $point) {
                    $radius = max($radius, hypot($point->x, $point->y));
                }
            }

            $radii[$index] = $radius;
        }

        $last = count($radii) - 1;
        $result = [];

        foreach ($states as $index => $state) {
            $limit = $radii[$last] + ($radii[0] - $radii[$last]) * (1 - min(1.0, $index / max(1, $last) / self::SHRINK_SHARE)) ** 2;
            $factor = min(1.0, $limit / max($radii[$index], 1e-9));
            $scale = static fn (Point2D $point): Point2D => new Point2D($point->x * $factor, $point->y * $factor);
            $result[] = [
                'vertexes' => array_map($scale, $state['vertexes']),
                'chains' => array_map(
                    static fn (array $chain): array => ['params' => $chain['params'], 'points' => array_map($scale, $chain['points'])],
                    $state['chains'],
                ),
                'factor' => $factor,
            ] + (isset($state['plane']) ? ['plane' => $state['plane']] : []);
        }

        return $result;
    }

    /**
     * Точка ребра a→b в промежуточном состоянии.
     *
     * @param list<array{vertexes: array<int, Point2D>, chains: array<string, array{params: list<float>, points: list<Point2D>}>, plane?: array<int, Point2D>, factor?: float}> $states
     * @param array{float, float, float} $axis
     */
    private function getStatePoint(array $states, float $share, int $a, int $b, float $along, array $axis): Point2D
    {
        $low = min((int) floor($share), count($states) - 1);
        $high = min($low + 1, count($states) - 1);
        $mix = $share - $low;

        // Пока доводка отматывается, рисунок движется по листу, и по прямой
        // между состояниями идут точки листа: так переход между ними
        // плоский. Точки на сфере, сдвинутые по прямой, этого не обещают.
        if (isset($states[$low]['plane'], $states[$high]['plane'])) {
            $from = self::lerp($states[$low]['plane'][$a], $states[$high]['plane'][$a], $mix);
            $to = self::lerp($states[$low]['plane'][$b], $states[$high]['plane'][$b], $mix);

            return self::turnPlane(self::lerp($from, $to, $along), $axis, self::getFactor($states, $low, $high, $mix));
        }

        $key = 'e:'.min($a, $b).':'.max($a, $b);
        $at = $a < $b ? $along : 1 - $along;

        return self::lerp(
            self::getChainPoint($states[$low]['chains'][$key], $at),
            self::getChainPoint($states[$high]['chains'][$key], $at),
            $mix,
        );
    }

    /**
     * Вершина в промежуточном состоянии.
     *
     * @param list<array{vertexes: array<int, Point2D>, chains: array<string, array{params: list<float>, points: list<Point2D>}>, plane?: array<int, Point2D>, factor?: float}> $states
     * @param array{float, float, float} $axis
     */
    private static function getStateVertex(array $states, int $low, int $high, float $mix, int $vertex, array $axis): Point2D
    {
        if (isset($states[$low]['plane'], $states[$high]['plane'])) {
            return self::turnPlane(
                self::lerp($states[$low]['plane'][$vertex], $states[$high]['plane'][$vertex], $mix),
                $axis,
                self::getFactor($states, $low, $high, $mix),
            );
        }

        return self::lerp($states[$low]['vertexes'][$vertex], $states[$high]['vertexes'][$vertex], $mix);
    }

    /**
     * @param list<array{vertexes: array<int, Point2D>, chains: array<string, array{params: list<float>, points: list<Point2D>}>, plane?: array<int, Point2D>, factor?: float}> $states
     */
    private static function getFactor(array $states, int $low, int $high, float $mix): float
    {
        return ($states[$low]['factor'] ?? 1.0) * (1 - $mix) + ($states[$high]['factor'] ?? 1.0) * $mix;
    }

    /**
     * Точка листа, перенесённая поворотом на пол-оборота и сжатая к середине.
     *
     * @param array{float, float, float} $axis
     */
    private static function turnPlane(Point2D $point, array $axis, float $factor): Point2D
    {
        $turned = self::down(self::rotate(self::up($point), $axis, M_PI));

        return new Point2D($turned->x * $factor, $turned->y * $factor);
    }

    /**
     * @param array{params: list<float>, points: list<Point2D>} $chain
     */
    private static function getChainPoint(array $chain, float $share): Point2D
    {
        ['params' => $params, 'points' => $points] = $chain;
        $low = 0;
        $high = count($params) - 1;

        while ($high - $low > 1) {
            $middle = intdiv($low + $high, 2);

            if ($params[$middle] <= $share) {
                $low = $middle;
            } else {
                $high = $middle;
            }
        }

        $span = $params[$high] - $params[$low];

        return self::lerp($points[$low], $points[$high], $span > 0 ? ($share - $params[$low]) / $span : 0.0);
    }

    /**
     * Состояние перехода, перенесённое на сферу в момент поворота.
     *
     * @param list<array{vertexes: array<int, Point2D>, chains: array<string, array{params: list<float>, points: list<Point2D>}>, plane?: array<int, Point2D>, factor?: float}> $states
     * @param array<string, array{int, int}> $edges
     * @param list<float> $path доля пути у каждого состояния
     * @param float $progress пройденная доля пути
     * @param array<string, list<list<float>>> $samples
     * @param array{float, float, float} $axis
     */
    private function getSphereFrame(array $states, array $path, float $progress, float $moment, array $edges, array $samples, array $axis): InsideOutFrame
    {
        $share = self::getShare($path, $progress);
        $back = static fn (Point2D $point): Point2D => self::down(self::rotate(self::up($point), $axis, ($moment - 1) * M_PI));
        $low = min((int) floor($share), count($states) - 1);
        $high = min($low + 1, count($states) - 1);
        $mix = $share - $low;
        $vertexes = [];

        foreach (array_keys($states[$low]['vertexes']) as $vertex) {
            $vertexes[$vertex] = $back(self::getStateVertex($states, $low, $high, $mix, $vertex, $axis));
        }

        $paths = [];

        foreach ($edges as $key => [$a, $b]) {
            $at = fn (float $along): Point2D => $back($this->getStatePoint($states, $share, $a, $b, $along, $axis));
            $parts = [];

            foreach ($samples[$key] as $part) {
                $parts[] = $this->getCurve($part, $at);
            }

            $lastPart = count($parts) - 1;
            $parts[0] = [$vertexes[$a], ...array_slice($parts[0], 1)];
            $parts[$lastPart] = [...array_slice($parts[$lastPart], 0, -1), $vertexes[$b]];
            $paths[$key] = $parts;
        }

        // Приближение: рисунок занимает круг, насколько позволяет его край,
        // и к концу дорастает до итоговой укладки во весь круг.
        $farthest = 0.0;

        foreach ($paths as $parts) {
            foreach ($parts as $part) {
                foreach ($part as $point) {
                    $farthest = max($farthest, hypot($point->x, $point->y));
                }
            }
        }

        $grown = 1 + (self::TARGET_LIMIT / self::SPREAD - 1) * $progress;
        $zoom = max(1.0, min($grown, self::TARGET_LIMIT / max($farthest, 1e-9)));
        $scale = static fn (Point2D $point): Point2D => new Point2D($point->x * $zoom, $point->y * $zoom);
        // Возле полюса проекция сплющивает углы: рёбра вершины выходят из неё
        // почти по одной касательной и идут вплотную, в десятитысячных друг
        // от друга. Различить их на рисунке нельзя, а ломаные из конечного
        // числа точек перехлёстываются. Такие рёбра бледнеют, как и те, что
        // полюс режет: это то же растяжение у полюса.
        $near = [];
        $leaving = [];

        foreach ($paths as $key => $parts) {
            [$a, $b] = $edges[$key];
            $head = $parts[0];
            $tail = array_reverse($parts[count($parts) - 1]);
            $leaving[$a][$key] = $head[min(self::LEAVING_POINT, count($head) - 1)];
            $leaving[$b][$key] = $tail[min(self::LEAVING_POINT, count($tail) - 1)];
        }

        foreach ($leaving as $vertex => $points) {
            // Вершина у самого полюса: все её рёбра обегают край круга.
            if (hypot($vertexes[$vertex]->x, $vertexes[$vertex]->y) > 2 * (1 - self::RIM_BAND)) {
                $near += array_fill_keys(array_keys($points), true);

                continue;
            }

            $directions = [];

            foreach ($points as $key => $point) {
                $directions[$key] = atan2($point->y - $vertexes[$vertex]->y, $point->x - $vertexes[$vertex]->x);
            }

            foreach ($directions as $key => $direction) {
                foreach ($directions as $other => $second) {
                    if ($key !== $other && abs(self::wrapAngle($direction - $second)) < self::MERGED_ANGLE) {
                        $near[$key] = true;
                    }
                }
            }
        }

        $vertexes = array_map($scale, $vertexes);
        $paths = array_map(
            static fn (array $parts): array => array_map(static fn (array $part): array => array_map($scale, $part), $parts),
            $paths,
        );

        // Время идёт с разгоном и торможением, как у поворота.
        $time = acos(max(-1.0, min(1.0, 1 - 2 * $moment))) / M_PI;

        return new InsideOutFrame($time, $vertexes, $paths, $near);
    }

    /**
     * Доводка — сотни мелких шагов, а смотреть нужно только на её путь:
     * кадр выбрасывается, если переход через него и так остаётся плоским.
     * Последний кадр остаётся всегда.
     *
     * @param list<array<int, Point2D>> $frames
     * @param list<array{int, int}> $edges
     * @param array<int, Point2D>|null $from откуда идёт первый переход; без него первый кадр остаётся
     *
     * @return list<array<int, Point2D>>
     */
    private function thin(array $frames, array $edges, ?array $from = null): array
    {
        if ($this->motion === null || $frames === []) {
            return $frames;
        }

        $result = [];
        $count = count($frames);
        $current = $from;
        $index = 0;

        if ($current === null) {
            $current = $frames[0];
            $result[] = $frames[0];
            $index = 1;
        }

        while ($index < $count) {
            $next = $index;

            while ($next + 1 < $count && $this->motion->isTransitionPlanar($current, $frames[$next + 1], $edges)) {
                $next++;
            }

            $result[] = $frames[$next];
            $current = $frames[$next];
            $index = $next + 1;
        }

        return $result;
    }

    /**
     * Куда в поле поставить полюс. Годится любая точка, из которой видно
     * всё поле, — звезда Татта такая, но бывает у самого края, и тогда
     * после поворота рёбра поля прижаты к краю круга. Берётся лучшая из
     * звезды, середины поля и точек между ними и вершинами: та, что дальше
     * всех от сторон.
     *
     * @param list<Point2D> $polygon обход поля
     */
    private function getPole(array $polygon, Point2D $star): Point2D
    {
        $count = count($polygon);
        $sign = 0.0;

        for ($i = 0; $i < $count; $i++) {
            $sign += self::orient($star, $polygon[$i], $polygon[($i + 1) % $count]);
        }

        $centroid = $this->geometry->averagePoint($polygon);
        $candidates = [$star, $centroid];

        foreach ($polygon as $vertex) {
            foreach ([$star, $centroid] as $base) {
                foreach ([0.25, 0.5] as $share) {
                    $candidates[] = self::lerp($base, $vertex, $share);
                }
            }

            $candidates[] = self::lerp($star, $centroid, 0.5);
        }

        $best = $star;
        $bestDistance = -INF;

        foreach ($candidates as $point) {
            $distance = INF;

            for ($i = 0; $i < $count; $i++) {
                $a = $polygon[$i];
                $b = $polygon[($i + 1) % $count];

                if (self::orient($point, $a, $b) * $sign <= 0) {
                    $distance = -INF;

                    break;
                }

                $distance = min($distance, $this->geometry->distanceToSegment($point, $a, $b));
            }

            if ($distance > $bestDistance) {
                [$best, $bestDistance] = [$point, $distance];
            }
        }

        return $best;
    }

    /**
     * Как положить итоговую укладку на конец поворота: внешнее поле —
     * на окружность радиуса `TARGET_LIMIT` вокруг середины круга, поворот
     * и, если надо, отражение — чтобы обход шёл в ту же сторону.
     *
     * @param array<int, Point2D> $layout
     * @param array<array-key, Point2D> $stars
     * @param array<array-key, list<int>> $walks грани, у которых звёзды есть в обоих рисунках
     * @param list<int> $outer
     * @param array<int, Point2D> $turned вершины в конце поворота
     * @param array<array-key, Point2D> $turnedStars
     *
     * @return (callable(Point2D): Point2D)|null
     */
    private function getEndTransform(array $layout, array $stars, array $walks, array $outer, array $turned, array $turnedStars): ?callable
    {
        [$a, $b, $c] = [$layout[$outer[0]], $layout[$outer[1]], $layout[$outer[2]]];
        $d = 2 * ($a->x * ($b->y - $c->y) + $b->x * ($c->y - $a->y) + $c->x * ($a->y - $b->y));

        if (abs($d) < GeometryService::EPSILON) {
            return null;
        }

        $sa = $a->x ** 2 + $a->y ** 2;
        $sb = $b->x ** 2 + $b->y ** 2;
        $sc = $c->x ** 2 + $c->y ** 2;
        $centre = new Point2D(
            ($sa * ($b->y - $c->y) + $sb * ($c->y - $a->y) + $sc * ($a->y - $b->y)) / $d,
            ($sa * ($c->x - $b->x) + $sb * ($a->x - $c->x) + $sc * ($b->x - $a->x)) / $d,
        );
        $factor = self::TARGET_LIMIT / $this->geometry->distance($centre, $a);
        // Сторону обхода сверяет само новое внешнее поле: в конце поворота
        // его вершины видны из середины круга по радиусам — образам рёбер
        // звезды, — и порядок их углов и есть порядок поля. Треугольники
        // «звезда, ребро» тут не годятся: у полюса рёбра — кривые.
        $turnSum = 0.0;
        $layoutSum = 0.0;
        $count = count($outer);

        for ($i = 0; $i < $count; $i++) {
            $p = $turned[$outer[$i]];
            $q = $turned[$outer[($i + 1) % $count]];
            $turnSum += self::wrapAngle(atan2($q->y, $q->x) - atan2($p->y, $p->x));
            $p = $layout[$outer[$i]];
            $q = $layout[$outer[($i + 1) % $count]];
            $layoutSum += self::wrapAngle(atan2($q->y - $centre->y, $q->x - $centre->x) - atan2($p->y - $centre->y, $p->x - $centre->x));
        }

        $mirror = ($turnSum > 0) === ($layoutSum > 0) ? 1.0 : -1.0;

        $dot = $cross = 0.0;

        foreach ($outer as $vertex) {
            $x = ($layout[$vertex]->x - $centre->x) * $factor * $mirror;
            $y = ($layout[$vertex]->y - $centre->y) * $factor;
            $dot += $x * $turned[$vertex]->x + $y * $turned[$vertex]->y;
            $cross += $x * $turned[$vertex]->y - $y * $turned[$vertex]->x;
        }

        $angle = atan2($cross, $dot);
        $cos = cos($angle);
        $sin = sin($angle);

        return static function (Point2D $point) use ($centre, $factor, $mirror, $cos, $sin): Point2D {
            $x = ($point->x - $centre->x) * $factor * $mirror;
            $y = ($point->y - $centre->y) * $factor;

            return new Point2D($x * $cos - $y * $sin, $x * $sin + $y * $cos);
        };
    }

    private static function wrapAngle(float $angle): float
    {
        return fmod(fmod($angle + M_PI, 2 * M_PI) + 2 * M_PI, 2 * M_PI) - M_PI;
    }

    private static function orient(Point2D $a, Point2D $b, Point2D $c): float
    {
        return ($b->x - $a->x) * ($c->y - $a->y) - ($b->y - $a->y) * ($c->x - $a->x);
    }

    /**
     * Время кадров: каждая часть получает свою долю, внутри части кадры
     * идут по её собственному времени.
     *
     * @param list<list<InsideOutFrame>> $phases
     *
     * @return list<InsideOutFrame>
     */
    private function schedule(array $phases): array
    {
        $weights = [];

        foreach ($phases as $index => $frames) {
            $weights[] = $frames === [] ? 0.0 : self::PHASES[$index];
        }

        $total = array_sum($weights);
        $result = [];
        $begin = 0.0;

        foreach ($phases as $index => $frames) {
            $length = $weights[$index] / $total;
            $count = count($frames);

            foreach ($frames as $number => $frame) {
                $local = match ($index) {
                    0 => $number / $count,
                    1 => $frame->moment,
                    default => ($number + 1) / $count,
                };
                $moment = $begin + $length * $local;

                if ($result !== [] && $moment <= $result[count($result) - 1]->moment) {
                    continue;
                }

                $vertexes = $frame->vertexes;
                ksort($vertexes);
                $result[] = new InsideOutFrame($moment, $vertexes, $frame->edges, $frame->faded);
            }

            $begin += $length;
        }

        $last = array_pop($result);

        if ($last !== null) {
            $result[] = new InsideOutFrame(1.0, $last->vertexes, $last->edges, $last->faded);
        }

        return $result;
    }

    /**
     * У каждого несвязного куска своя плоскость, и выворачивается она
     * отдельно. Сразу нескольких это пока не умеет.
     *
     * @param array<int, array<int, true>> $connections
     *
     * @throws IncompatibleConstraintException
     */
    private function checkConnected(array $connections, OuterFace $outerFace): void
    {
        $start = array_key_first($connections);

        if ($start === null) {
            return;
        }

        $seen = [$start => true];
        $queue = [$start];

        while ($queue !== []) {
            $vertex = array_shift($queue);

            foreach (array_keys($connections[$vertex] ?? []) as $neighbour) {
                if (! isset($seen[$neighbour])) {
                    $seen[$neighbour] = true;
                    $queue[] = $neighbour;
                }
            }
        }

        if (count($seen) !== count($connections)) {
            throw new IncompatibleConstraintException(sprintf(
                'Вывернуть через поле %s можно только связный граф: у каждого несвязного куска своя плоскость.',
                $outerFace->describe(),
            ));
        }
    }

    /**
     * @param array<int, array<int, true>> $connections
     *
     * @return array<string, array{int, int}>
     */
    private function getEdges(array $connections): array
    {
        $edges = [];

        foreach ($connections as $a => $neighbours) {
            foreach (array_keys($neighbours) as $b) {
                if ($a < $b) {
                    $edges[InsideOutFrame::edgeKey($a, $b)] = [$a, $b];
                }
            }
        }

        ksort($edges);

        return $edges;
    }

    /**
     * Рисунок в круге радиуса `SPREAD` с центром в середине вершин.
     *
     * @param array<int, Point2D> $points
     *
     * @return array<int, Point2D>
     */
    private function normalize(array $points): array
    {
        $centre = $this->geometry->averagePoint(array_values($points));
        $farthest = 0.0;

        foreach ($points as $point) {
            $farthest = max($farthest, $this->geometry->distance($point, $centre));
        }

        $factor = $farthest > 0 ? self::SPREAD / $farthest : 1.0;

        return array_map(
            static fn (Point2D $point): Point2D => new Point2D(($point->x - $centre->x) * $factor, ($point->y - $centre->y) * $factor),
            $points,
        );
    }

    /**
     * Ось и угол поворота, который приводит северный полюс внутрь поля.
     *
     * @param array<int, Point2D> $plane
     *
     * @return array{array{float, float, float}, float}
     */
    private function getTurn(array $plane, OuterFace $outerFace): array
    {
        $polygon = array_map(static fn (int $vertex): Point2D => $plane[$vertex], $outerFace->vertexes);
        $inside = $this->getInnerPoint($polygon, $plane, $outerFace);

        if ($inside === null) {
            // Поле и так внешнее: поворачивать нечего, остаётся выпрямить.
            return [[1.0, 0.0, 0.0], 0.0];
        }

        $target = self::up($inside);
        $north = [0.0, 0.0, 1.0];
        $axis = self::cross($target, $north);
        $length = sqrt(self::dot($axis, $axis));

        if ($length < 1e-12) {
            // Поле лежит точно против полюса: годится любая ось в экваторе.
            return [[1.0, 0.0, 0.0], M_PI];
        }

        return [
            [$axis[0] / $length, $axis[1] / $length, $axis[2] / $length],
            acos(max(-1.0, min(1.0, self::dot($target, $north)))),
        ];
    }

    /**
     * Точка внутри поля, подальше от его краёв: туда и придёт полюс. Если
     * поле охватывает все остальные вершины, оно уже внешнее — тогда null.
     *
     * @param list<Point2D> $polygon
     * @param array<int, Point2D> $plane
     */
    private function getInnerPoint(array $polygon, array $plane, OuterFace $outerFace): ?Point2D
    {
        $others = array_diff_key($plane, array_flip($outerFace->vertexes));

        if ($others !== [] && array_filter(
            $others,
            fn (Point2D $point): bool => ! $this->geometry->isPointInPolygon($point, $polygon),
        ) === []) {
            return null;
        }

        $centroid = $this->geometry->centroid($polygon);
        $best = $this->geometry->isPointInPolygon($centroid, $polygon) ? $centroid : null;
        $bestClearance = $best === null ? -1.0 : $this->getClearance($best, $polygon);
        [$minX, $minY, $maxX, $maxY] = [INF, INF, -INF, -INF];

        foreach ($polygon as $point) {
            [$minX, $minY] = [min($minX, $point->x), min($minY, $point->y)];
            [$maxX, $maxY] = [max($maxX, $point->x), max($maxY, $point->y)];
        }

        $steps = 24;

        for ($i = 1; $i < $steps; $i++) {
            for ($j = 1; $j < $steps; $j++) {
                $point = new Point2D(
                    $minX + ($maxX - $minX) * $i / $steps,
                    $minY + ($maxY - $minY) * $j / $steps,
                );

                if (! $this->geometry->isPointInPolygon($point, $polygon)) {
                    continue;
                }

                $clearance = $this->getClearance($point, $polygon);

                if ($clearance > $bestClearance) {
                    [$best, $bestClearance] = [$point, $clearance];
                }
            }
        }

        return $best ?? $centroid;
    }

    /**
     * @param list<Point2D> $polygon
     */
    private function getClearance(Point2D $point, array $polygon): float
    {
        $count = count($polygon);
        $result = INF;

        for ($i = 0; $i < $count; $i++) {
            $result = min($result, $this->geometry->distanceToSegment($point, $polygon[$i], $polygon[($i + 1) % $count]));
        }

        return $result;
    }

    /**
     * Где полюс проходит через рёбра: точка на ребре (доля от первого конца)
     * и момент поворота (доля всего угла).
     *
     * Полюс в системе рисунка идёт по дуге большого круга от северного
     * полюса к выбранной точке, то есть по плоскости, перпендикулярной оси
     * поворота. Ребро пересекает его там, где меняет сторону от этой
     * плоскости.
     *
     * @param array<int, Point2D> $plane
     * @param array<string, array{int, int}> $edges
     * @param array{array{float, float, float}, float} $turn
     *
     * @return array<string, list<array{float, float}>>
     */
    private function getCrossings(array $plane, array $edges, array $turn): array
    {
        [$axis, $angle] = $turn;

        if ($angle <= 0.0) {
            return [];
        }

        $result = [];
        $steps = 64;

        foreach ($edges as $key => [$a, $b]) {
            $side = fn (float $share): float => self::dot(self::up(self::lerp($plane[$a], $plane[$b], $share)), $axis);
            $previous = $side(0.0);

            for ($k = 1; $k <= $steps; $k++) {
                $current = $side($k / $steps);

                if ($previous * $current < 0) {
                    [$low, $high] = [($k - 1) / $steps, $k / $steps];

                    for ($i = 0; $i < 50; $i++) {
                        $middle = ($low + $high) / 2;

                        if ($side($low) * $side($middle) <= 0) {
                            $high = $middle;
                        } else {
                            $low = $middle;
                        }
                    }

                    $share = ($low + $high) / 2;
                    $pass = $this->getPassMoment(self::up(self::lerp($plane[$a], $plane[$b], $share)), $axis, $angle);

                    if ($pass !== null) {
                        $result[$key][] = [$share, $pass];
                    }
                }

                $previous = $current;
            }
        }

        return $result;
    }

    /**
     * Когда полюс окажется в этой точке большого круга, и окажется ли
     * вообще: дуга идёт только от северного полюса до выбранной точки.
     *
     * @param array{float, float, float} $point
     * @param array{float, float, float} $axis
     */
    private function getPassMoment(array $point, array $axis, float $angle): ?float
    {
        $north = [0.0, 0.0, 1.0];
        // Полюс в системе рисунка: северный, повёрнутый назад на долю угла.
        $phi = atan2(self::dot(self::cross($north, $point), $axis), self::dot($north, $point));

        foreach ([$phi, -$phi] as $candidate) {
            $moment = $candidate / $angle;
            $pole = self::rotate($north, $axis, -$angle * $moment);

            if ($moment > 0.0 && $moment < 1.0 && self::dot($pole, $point) > 1 - 1e-6) {
                return $moment;
            }
        }

        return null;
    }

    /**
     * Точки каждого ребра, доли от первого конца, по половинам. Возле
     * прохода полюса точек нет: они обегали бы край круга быстрее, чем
     * идут кадры.
     *
     * @param array<string, list<array{float, float}>> $crossings
     * @param array<string, array{int, int}> $edges
     *
     * @return array<string, list<list<float>>>
     * @param array<string, int> $counts сколько долей у ребра; у какого нет — `edgeSamples`
     */
    private function getSamples(array $crossings, array $edges, array $counts = []): array
    {
        $result = [];

        foreach (array_keys($edges) as $key) {
            $samples = $counts[$key] ?? $this->edgeSamples;
            $cuts = array_map(static fn (array $crossing): float => $crossing[0], $crossings[$key] ?? []);
            sort($cuts);
            $parts = [];
            $part = [0.0];
            $gap = 0.5 / $samples;

            for ($k = 1; $k < $samples; $k++) {
                $share = $k / $samples;
                $near = array_filter($cuts, static fn (float $cut): bool => abs($cut - $share) < $gap);

                if ($near === []) {
                    $part[] = $share;
                }
            }

            $part[] = 1.0;

            foreach ($cuts as $cut) {
                $head = array_values(array_filter($part, static fn (float $share): bool => $share < $cut));
                $tail = array_values(array_filter($part, static fn (float $share): bool => $share > $cut));
                $parts[] = [...$head, $cut - self::SPLIT];
                $part = [$cut + self::SPLIT, ...$tail];
            }

            $parts[] = $part;

            // Короткий обрывок у прохода полюса — всё равно кривая: после
            // прохода он обегает полкруга, и точек ему нужно столько же,
            // сколько целому ребру, иначе хорды заденут соседей.
            if (count($parts) > 1) {
                foreach ($parts as $number => $points) {
                    $first = $points[0];
                    $last = $points[count($points) - 1];
                    $parts[$number] = array_map(
                        fn (int $k): float => $first + ($last - $first) * $k / $samples,
                        range(0, $samples),
                    );
                }
            }

            $result[$key] = $parts;
        }

        return $result;
    }

    /**
     * Моменты кадров поворота, доли всего угла: с разгоном и торможением,
     * а возле прохода полюса через ребро — всё гуще к самому проходу.
     *
     * @param array<string, list<array{float, float}>> $crossings
     *
     * @return list<float>
     */
    private function getTurnMoments(array $crossings, float $angle): array
    {
        if ($angle <= 0.0) {
            return [0.0];
        }

        $passes = [];

        foreach ($crossings as $list) {
            foreach ($list as [, $pass]) {
                $passes[] = $pass;
            }
        }

        $moments = [];

        for ($i = 0; $i <= $this->turnFrames; $i++) {
            $moment = self::ease($i / $this->turnFrames);
            $close = array_filter($passes, static fn (float $pass): bool => abs($pass - $moment) < self::NEAR_WINDOW);

            if ($close === [] || $i === 0 || $i === $this->turnFrames) {
                $moments[] = $moment;
            }
        }

        foreach ($passes as $pass) {
            // Ровно в момент прохода кадра нет: точка прохода тогда
            // в самом полюсе, и направления у неё нет.
            for ($offset = self::NEAR_FIRST; $offset < self::NEAR_WINDOW; $offset *= self::NEAR_RATIO) {
                foreach ([$pass - $offset, $pass + $offset] as $moment) {
                    if ($moment > 0.0 && $moment < 1.0) {
                        $moments[] = $moment;
                    }
                }
            }
        }

        sort($moments);
        $result = [];

        foreach ($moments as $moment) {
            if ($result === [] || $moment - $result[count($result) - 1] > 1e-9) {
                $result[] = $moment;
            }
        }

        return $result;
    }

    /**
     * Итоговая укладка там, где кончится поворот: повёрнутая, отражённая
     * и отмасштабированная так, чтобы как можно ближе лечь на исходную,
     * провёрнутую сферой целиком. Тогда выпрямляться почти нечего.
     *
     * @param array<int, Point2D> $after
     * @param array<int, Point2D> $plane
     * @param array{array{float, float, float}, float} $turn
     *
     * @return array<int, Point2D>
     */
    private function getTarget(array $after, array $plane, array $turn): array
    {
        [$axis, $angle] = $turn;
        $turned = array_map(static fn (Point2D $point): Point2D => self::down(self::rotate(self::up($point), $axis, $angle)), $plane);
        $target = $this->align($after, $turned);
        $farthest = 0.0;

        foreach ($target as $point) {
            $farthest = max($farthest, hypot($point->x, $point->y));
        }

        // Круг проекции — радиуса 2: всё, что за ним, на сферу не ляжет.
        $factor = $farthest > self::TARGET_LIMIT ? self::TARGET_LIMIT / $farthest : 1.0;

        return array_map(static fn (Point2D $point): Point2D => new Point2D($point->x * $factor, $point->y * $factor), $target);
    }

    /**
     * С какой доли поворота рисунок начинает ложиться в итоговую укладку:
     * сразу после последнего прохода полюса через ребро. Раньше нельзя —
     * проход считается по исходному рисунку, и смешанный прошёл бы его
     * в другой момент, не там, где кадры гуще.
     *
     * @param array<string, list<array{float, float}>> $crossings
     */
    private function getSettleStart(array $crossings): float
    {
        $last = 0.0;

        foreach ($crossings as $passes) {
            foreach ($passes as [, $pass]) {
                $last = max($last, $pass + self::FADE_WINDOW);
            }
        }

        return min($last, self::SETTLE_LATEST);
    }

    /**
     * Кадр поворота. Рисунок на сфере — смесь двух: исходного, повёрнутого
     * на долю угла, и итогового, повёрнутого назад на остаток угла. В начале
     * весь вес у исходного, и кадр — ровно исходная укладка; к концу вес
     * переходит к итоговому, и последний кадр — ровно она. Так рисунок
     * выпрямляется на ходу, пока сфера доворачивается, а не отдельным шагом
     * после: и начинается, и кончается выворачивание прямыми рёбрами.
     *
     * @param array<int, Point2D> $plane
     * @param array<int, Point2D> $target
     * @param array<string, array{int, int}> $edges
     * @param array<string, list<list<float>>> $samples
     * @param array{array{float, float, float}, float} $turn
     */
    private function getTurnFrame(
        array $plane,
        array $target,
        array $edges,
        array $samples,
        array $turn,
        float $moment,
        float $settle,
    ): InsideOutFrame {
        [$axis, $angle] = $turn;
        $weight = $moment <= $settle ? 0.0 : self::ease(($moment - $settle) / (1 - $settle));
        $place = static function (Point2D $from, Point2D $to) use ($axis, $angle, $moment, $weight): Point2D {
            $start = self::rotate(self::up($from), $axis, $angle * $moment);

            if ($weight <= 0.0) {
                return self::down($start);
            }

            $end = self::rotate(self::up($to), $axis, $angle * ($moment - 1));
            $mixed = [
                $start[0] * (1 - $weight) + $end[0] * $weight,
                $start[1] * (1 - $weight) + $end[1] * $weight,
                $start[2] * (1 - $weight) + $end[2] * $weight,
            ];
            $length = sqrt(self::dot($mixed, $mixed));

            return self::down($length > 1e-12 ? [$mixed[0] / $length, $mixed[1] / $length, $mixed[2] / $length] : $end);
        };
        $vertexes = [];

        foreach ($plane as $vertex => $point) {
            $vertexes[$vertex] = $place($point, $target[$vertex]);
        }

        $paths = [];

        foreach ($edges as $key => [$a, $b]) {
            $at = static fn (float $share): Point2D => match (true) {
                // Концы — ровно в вершинах, без погрешности счёта.
                $share <= 0.0 => $vertexes[$a],
                $share >= 1.0 => $vertexes[$b],
                default => $place(self::lerp($plane[$a], $plane[$b], $share), self::lerp($target[$a], $target[$b], $share)),
            };

            foreach ($samples[$key] as $part) {
                $paths[$key][] = $this->getCurve($part, $at);
            }
        }

        // Время идёт с разгоном и торможением: доля угла — ease(доля времени).
        $time = acos(max(-1.0, min(1.0, 1 - 2 * $moment))) / M_PI;

        return new InsideOutFrame($time, $vertexes, $paths);
    }

    /**
     * Полупрозрачные рёбра. Ребро, через которое проходит полюс, бледнеет
     * на время прохода: в самый момент его половины перескакивают с края
     * на край, и даже доля миллисекунды скачка лучше читается бледной.
     * Бледнеет и ребро, точки которого между кадрами прыгают далеко: так
     * бывает, когда полюс проходит рядом с вершиной, и переход между
     * кадрами проводит точки хордой поперёк рисунка. Ребро при этом
     * остаётся на месте — ничего не пропадает.
     *
     * @param list<InsideOutFrame> $frames
     * @param list<float> $moments
     * @param array<string, list<array{float, float}>> $crossings
     *
     * @return list<InsideOutFrame>
     */
    private function fade(array $frames, array $moments, array $crossings): array
    {
        $result = [];
        $jumped = [];

        foreach ($frames as $index => $frame) {
            $faded = [];
            $next = $frames[$index + 1] ?? null;

            foreach ($crossings as $key => $passes) {
                foreach ($passes as [, $pass]) {
                    if (abs($moments[$index] - $pass) < self::FADE_WINDOW) {
                        $faded[$key] = true;
                    }
                }
            }

            foreach ($frame->edges as $key => $parts) {
                if ($next === null) {
                    break;
                }

                foreach ($parts as $part => $points) {
                    foreach ($points as $k => $point) {
                        if ($this->geometry->distance($point, $next->edges[$key][$part][$k]) > self::JUMP) {
                            // Бледнеет и в этом кадре, и в следующем: переход
                            // между ними и есть скачок.
                            $faded[$key] = true;
                            $jumped[$index + 1][$key] = true;

                            continue 3;
                        }
                    }
                }
            }

            $result[] = new InsideOutFrame($frame->moment, $frame->vertexes, $frame->edges, $faded + $frame->faded + ($jumped[$index] ?? []));
        }

        return $result;
    }

    /**
     * Половина ребра ломаной из стольких же точек, сколько долей в `$part`,
     * но расставленных равномерно по длине кривой, а не по долям ребра.
     *
     * На сфере прямое ребро — гладкая дуга, но у края круга проекция
     * растягивает её: малый кусок возле полюса обегает полкруга. Точки,
     * поставленные по долям ребра, срезали бы такой изгиб хордой — и хорда
     * задела бы соседние рёбра, хотя сами рёбра не пересекаются.
     *
     * @param list<float> $part
     * @param callable(float): Point2D $at точка кривой по доле ребра
     *
     * @return list<Point2D>
     */
    private function getCurve(array $part, callable $at): array
    {
        $count = count($part);
        $first = $part[0];
        $last = $part[$count - 1];
        // Кривая считается делением пополам, пока кусок не станет коротким:
        // возле полюса крошечный кусок ребра обегает полкруга, и никакой
        // равномерный шаг по ребру его не поймает.
        $dense = [$at($first)];
        $stack = [[$last, $at($last), 0]];
        $low = $first;

        while ($stack !== []) {
            [$high, $point, $depth] = $stack[count($stack) - 1];
            $previous = $dense[count($dense) - 1];
            $middle = ($low + $high) / 2;
            $middlePoint = $at($middle);

            if ($depth < self::MAX_DEPTH && (
                $this->geometry->distance($previous, $point) > self::PIECE
                || $this->geometry->distanceToSegment($middlePoint, $previous, $point) > self::CURVE_TOLERANCE
            )) {
                $stack[] = [$middle, $middlePoint, $depth + 1];

                continue;
            }

            array_pop($stack);
            $dense[] = $point;
            $low = $high;
        }

        $steps = count($dense) - 1;
        $lengths = [0.0];

        for ($k = 1; $k <= $steps; $k++) {
            $lengths[] = $lengths[$k - 1] + $this->geometry->distance($dense[$k - 1], $dense[$k]);
        }

        // К длине добавляется поворот: на крутом изгибе точек нужно больше,
        // чем на прямом участке той же длины.
        $extra = 0.0;
        $weighted = [0.0];

        for ($k = 1; $k <= $steps; $k++) {
            if ($k >= 2) {
                $extra += self::BEND * abs(self::angle($dense[$k - 2], $dense[$k - 1], $dense[$k]));
            }

            $weighted[] = $lengths[$k] + $extra;
        }

        $lengths = $weighted;

        $total = $lengths[$steps];
        $result = [$dense[0]];
        $k = 0;

        for ($i = 1; $i < $count - 1; $i++) {
            // Точки гуще у концов: рёбра вершины выходят из неё под малым углом
            // и расходятся пропорционально расстоянию от неё, а хорда
            // проседает пропорционально квадрату шага. При шаге, растущем
            // как корень из расстояния (косинусная расстановка), хорда не
            // доходит до соседнего ребра на любом расстоянии сразу.
            $goal = $total * (0.5 - 0.5 * cos(M_PI * $i / ($count - 1)));

            while ($k < $steps - 1 && $lengths[$k + 1] < $goal) {
                $k++;
            }

            $span = $lengths[$k + 1] - $lengths[$k];
            $result[] = self::lerp($dense[$k], $dense[$k + 1], $span > 0 ? ($goal - $lengths[$k]) / $span : 0.0);
        }

        $result[] = $dense[$steps];

        return $result;
    }

    /**
     * Итоговая укладка, повёрнутая, отражённая и отмасштабированная так,
     * чтобы как можно ближе лечь на вывернутый рисунок: выпрямлять тогда
     * почти нечего. Отражение позволено — зеркальная укладка так же верна.
     *
     * @param array<int, Point2D> $layout
     * @param array<int, Point2D> $model
     *
     * @return array<int, Point2D>
     */
    private function align(array $layout, array $model): array
    {
        $layoutCentre = $this->geometry->averagePoint(array_values($layout));
        $modelCentre = $this->geometry->averagePoint(array_values($model));
        $best = null;

        foreach ([1.0, -1.0] as $mirror) {
            $dot = $cross = $layoutSize = $modelSize = 0.0;

            foreach ($layout as $vertex => $point) {
                $x = ($point->x - $layoutCentre->x) * $mirror;
                $y = $point->y - $layoutCentre->y;
                $u = $model[$vertex]->x - $modelCentre->x;
                $v = $model[$vertex]->y - $modelCentre->y;
                $dot += $x * $u + $y * $v;
                $cross += $x * $v - $y * $u;
                $layoutSize += $x * $x + $y * $y;
                $modelSize += $u * $u + $v * $v;
            }

            $fit = hypot($dot, $cross);

            if ($best === null || $fit > $best[0]) {
                $best = [$fit, $mirror, atan2($cross, $dot), $layoutSize > 0 ? sqrt($modelSize / $layoutSize) : 1.0];
            }
        }

        [, $mirror, $angle, $factor] = $best;
        $cos = cos($angle) * $factor;
        $sin = sin($angle) * $factor;

        return array_map(static function (Point2D $point) use ($layoutCentre, $modelCentre, $mirror, $cos, $sin): Point2D {
            $x = ($point->x - $layoutCentre->x) * $mirror;
            $y = $point->y - $layoutCentre->y;

            return new Point2D($modelCentre->x + $x * $cos - $y * $sin, $modelCentre->y + $x * $sin + $y * $cos);
        }, $layout);
    }

    private function scale(InsideOutFrame $frame, float $factor): InsideOutFrame
    {
        $scale = static fn (Point2D $point): Point2D => new Point2D($point->x * $factor, $point->y * $factor);

        return new InsideOutFrame(
            $frame->moment,
            array_map($scale, $frame->vertexes),
            array_map(static fn (array $parts): array => array_map(static fn (array $part): array => array_map($scale, $part), $parts), $frame->edges),
            $frame->faded,
        );
    }

    /**
     * Угол поворота ломаной в точке b.
     */
    private static function angle(Point2D $a, Point2D $b, Point2D $c): float
    {
        $first = atan2($b->y - $a->y, $b->x - $a->x);
        $second = atan2($c->y - $b->y, $c->x - $b->x);
        $turn = $second - $first;

        return atan2(sin($turn), cos($turn));
    }

    private static function lerp(Point2D $a, Point2D $b, float $share): Point2D
    {
        return new Point2D($a->x + ($b->x - $a->x) * $share, $a->y + ($b->y - $a->y) * $share);
    }

    /**
     * Плоскость → сфера: обратная азимутальная равнопромежуточная проекция
     * с центром в южном полюсе. Расстояние от середины круга — угол от
     * южного полюса; круг радиуса 2 покрывает всю сферу.
     *
     * @return array{float, float, float}
     */
    private static function up(Point2D $point): array
    {
        $distance = hypot($point->x, $point->y);

        if ($distance < 1e-12) {
            return [0.0, 0.0, -1.0];
        }

        $angle = min($distance, 2.0) * M_PI / 2;
        $ratio = sin($angle) / $distance;

        return [$point->x * $ratio, $point->y * $ratio, -cos($angle)];
    }

    /**
     * Сфера → плоскость. Северный полюс ложится на край круга радиуса 2,
     * а не уходит в бесконечность, как у стереографической проекции.
     *
     * @param array{float, float, float} $point
     */
    private static function down(array $point): Point2D
    {
        [$x, $y, $z] = $point;
        $horizontal = hypot($x, $y);

        if ($horizontal < 1e-12) {
            return $z < 0 ? new Point2D() : new Point2D(2.0);
        }

        $ratio = acos(max(-1.0, min(1.0, -$z))) * 2 / M_PI / $horizontal;

        return new Point2D($x * $ratio, $y * $ratio);
    }

    /**
     * Поворот вокруг единичной оси (формула Родрига).
     *
     * @param array{float, float, float} $point
     * @param array{float, float, float} $axis
     *
     * @return array{float, float, float}
     */
    private static function rotate(array $point, array $axis, float $angle): array
    {
        $cos = cos($angle);
        $sin = sin($angle);
        $cross = self::cross($axis, $point);
        $projection = self::dot($axis, $point) * (1 - $cos);

        return [
            $point[0] * $cos + $cross[0] * $sin + $axis[0] * $projection,
            $point[1] * $cos + $cross[1] * $sin + $axis[1] * $projection,
            $point[2] * $cos + $cross[2] * $sin + $axis[2] * $projection,
        ];
    }

    /**
     * @param array{float, float, float} $a
     * @param array{float, float, float} $b
     *
     * @return array{float, float, float}
     */
    private static function cross(array $a, array $b): array
    {
        return [$a[1] * $b[2] - $a[2] * $b[1], $a[2] * $b[0] - $a[0] * $b[2], $a[0] * $b[1] - $a[1] * $b[0]];
    }

    /**
     * @param array{float, float, float} $a
     * @param array{float, float, float} $b
     */
    private static function dot(array $a, array $b): float
    {
        return $a[0] * $b[0] + $a[1] * $b[1] + $a[2] * $b[2];
    }

    /**
     * Плавный разгон и торможение: SMIL между кадрами двигает линейно,
     * поэтому кривая скорости закладывается в сами кадры.
     */
    private static function ease(float $share): float
    {
        return 0.5 - 0.5 * cos(M_PI * $share);
    }
}
