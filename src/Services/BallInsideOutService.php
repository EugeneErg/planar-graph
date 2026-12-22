<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\Aggregates\SliceAggregate;
use EugeneErg\Graphs\Exceptions\IncompatibleConstraintException;
use EugeneErg\Graphs\Exceptions\InvalidConnectionException;
use EugeneErg\Graphs\Exceptions\InvalidVertexValueException;
use EugeneErg\Graphs\Exceptions\NotPlanarGraphException;
use EugeneErg\Graphs\ValueObjects\BallFilm;
use EugeneErg\Graphs\ValueObjects\BallFrame;
use EugeneErg\Graphs\ValueObjects\ConstSlice;
use EugeneErg\Graphs\ValueObjects\Constraint\OuterFace;
use EugeneErg\Graphs\ValueObjects\Edge;
use EugeneErg\Graphs\ValueObjects\EyeFigure;
use EugeneErg\Graphs\ValueObjects\Matrix3D;
use EugeneErg\Graphs\ValueObjects\Point2D;
use EugeneErg\Graphs\ValueObjects\Point3D;
use EugeneErg\Graphs\ValueObjects\RecordingSlice;
use EugeneErg\Graphs\ValueObjects\SliceInterface;
use Exception;
use LogicException;

/**
 * Выворачивание через шар: рисунок с одним внешним полем обтягивает шар
 * и сходит с него рисунком с другим внешним полем.
 *
 * Шагов три. Рисунок А сворачивается на шар: шар сдувается, и рисунок
 * накрывает его всё больше, пока внешнее поле не станет таким же полем,
 * как остальные (`EyeFigureService`). Потом на шаре ровный рисунок А
 * переходит в ровный рисунок Б, а шар поворачивается (`BallMorphService`).
 * И рисунок Б разворачивается на плоскость — та же свёртка назад.
 *
 * Рёбра всё время — дуги больших кругов, и пересечений нет ни в одном
 * кадре. Начинается свёртка с рисунка до доводки: у Татта в каждом поле
 * есть точка, из которой оно видно целиком, а доводка может поле загнуть.
 * Разницу между этими рисунками вершины проходят прямо по дороге.
 *
 * @phpstan-type Drawing array{outer: Edge, faces: array<array-key, Edge>, layouts: non-empty-list<array<int, Point2D>>}
 * @phpstan-type State array{points: array<int, Point3D>, radius: float}
 * @phpstan-type Timed array{float, State}
 */
final readonly class BallInsideOutService
{
    /** Радиус, при котором считаются плоские укладки: тот же, что у обычных, — от него зависит точность доводки. */
    private const float RADIUS = 100.0;

    /** Сколько точек пути глаза считается для начала. */
    private const int SAMPLES = 400;

    /** Между соседними точками пути вершина сдвигается не больше этого, в радиусах шара. */
    private const float SMOOTH = 0.03;

    /** Сколько раз самое большее путь делится там, где вершина движется быстрее. */
    private const int SPLITS = 30;

    /**
     * К какой доле движения свёртки вершины переходят от итогового рисунка
     * к Татту: сначала пробуется самое плавное.
     */
    private const array SETTLE_SHARES = [1.0, 0.6, 0.35, 0.2, 0.1];

    /** Через сколько точек пути он проверяется на пересечения. */
    private const int CHECK_STEP = 3;

    /** Сколько точек ставится между двумя плоскими рисунками доводки. */
    private const int FLAT_SAMPLES = 8;

    /** Сколько раз самое большее делится переход, который задевает ребро. */
    private const int INSERTIONS = 6;

    /** Какую долю шага движение разгоняется и столько же тормозит. */
    private const float EASE = 0.12;

    /** Поворот шара начинается ещё на свёртке и кончается уже на развёртке: такую её долю он захватывает. */
    private const float TURN_OVERLAP = 0.2;

    /**
     * @param int $wrapFrames кадров в свёртке и столько же в развёртке
     * @param int $morphFrames кадров в переходе на шаре
     */
    public function __construct(
        private PlanarService $planar,
        private RelaxationInterface $relaxation,
        private EyeFigureService $figure,
        private BallMorphService $morph,
        private BallCameraService $camera,
        private BallGeometryService $geometry,
        private int $wrapFrames = 72,
        private int $morphFrames = 40,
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
    public function connectionsToFilm(array $connections, SliceInterface $slice, OuterFace $outerFace): BallFilm
    {
        $recording = new RecordingSlice($slice);
        $first = $this->getDrawing($connections, new SliceAggregate($recording), null, $outerFace);
        // Развилки второй укладки проходятся так же, как первой: это та же
        // укладка, у которой другое поле снаружи.
        $second = $this->getDrawing($connections, new SliceAggregate(new ConstSlice($recording->getPath())), $outerFace, $outerFace);
        $edges = $this->getEdges($connections);
        $stars = $this->getStars($first);

        if ($outerFace->matches($first['outer'])) {
            // Поле и так снаружи: выворачивать нечего.
            $states = $this->wrap($this->getFigure($first, $stars, $edges), $first, $edges)[0];

            return new BallFilm([
                new BallFrame(.0, $states[0]['radius'], $states[0]['points']),
                new BallFrame(1.0, $states[0]['radius'], $states[0]['points']),
            ], $edges, $first['outer']->vertexes);
        }

        $before = $this->getFigure($first, $stars, $edges);
        $after = $this->getFigure($second, $stars, $edges);
        [$wrap, $turnBefore] = $this->wrap($before, $first, $edges);
        [$unwrap, $turnAfter] = $this->wrap($after, $second, $edges);
        $from = $this->getBall($before, $stars[self::getKey($first['outer'])]);
        $to = $this->getBall($after, $stars[self::getKey($second['outer'])]);
        $faces = [];

        foreach ([$first['outer'], ...$first['faces']] as $face) {
            $faces[$stars[self::getKey($face)]] = array_values($face->vertexes);
        }

        // Рисунок Б бывает зеркальным: одна и та же укладка на шаре видна
        // с двух сторон по-разному. Тогда отражается он весь.
        $mirror = Matrix3D::diagonal($this->isMirrored($from, $to, $faces) ? -1.0 : 1.0, 1.0, 1.0);
        $align = $this->getAlignment(self::turn($mirror, $to), $from, count($connections))->multiply($mirror);
        $path = $this->morph->morph($from, self::turn($align, $to), count($connections), $faces, $edges)
            ?? throw new LogicException('Рисунки на шаре разные: перехода между ними нет.');
        $ball = [];

        foreach ($path as $points) {
            $ball[] = ['points' => array_intersect_key(self::turn($turnBefore, $points), $connections), 'radius' => 1.0];
        }

        // Развёртка стоит в своей камере; место её шара задаёт переход.
        $place = $turnBefore->multiply($align)->multiply($turnAfter->transpose());
        $states = $this->pace($wrap, $this->wrapFrames, $edges);
        $start = $this->wrapFrames - 1;

        foreach (array_slice($this->pace($ball, $this->morphFrames, $edges), 1) as [$time, $state]) {
            $states[] = [$start + $time, $state];
        }

        $end = $start + $this->morphFrames - 1 + $this->wrapFrames - 1;

        foreach (array_slice(array_reverse($this->pace($unwrap, $this->wrapFrames, $edges)), 1) as [$time, $state]) {
            $states[] = [$end - $time, ['points' => self::turn($place, $state['points']), 'radius' => $state['radius']]];
        }

        return new BallFilm($this->getFrames($states, $end, $place->apply(new Point3D(z: -1.0))), $edges, $first['outer']->vertexes);
    }

    /**
     * Рисунок с этим внешним полем: от итогового назад к Татту, серединой
     * в нуле и размахом в единицу.
     *
     * @param array<int, array<int, true>> $connections
     *
     * @return Drawing
     *
     * @throws IncompatibleConstraintException
     * @throws NotPlanarGraphException
     * @throws InvalidConnectionException
     * @throws InvalidVertexValueException
     * @throws Exception
     */
    private function getDrawing(array $connections, SliceAggregate $slice, ?OuterFace $outer, OuterFace $wanted): array
    {
        $model = $this->planar->connectionsToModel($connections, $slice, self::RADIUS, $outer);

        if ($model === null) {
            throw new IncompatibleConstraintException(sprintf(
                'Вывернуть через поле %s можно только связный граф, в котором есть поля: у каждого несвязного куска своя плоскость.',
                $wanted->describe(),
            ));
        }

        $faces = array_filter($model['faces'], static fn (Edge $face): bool => $face->vertexes !== $model['outer']->vertexes);

        if ($this->relaxation instanceof TutteWeightsRelaxation) {
            $detailed = $this->relaxation->relaxDetailed($model['outer'], $model['faces'], $model['start']);
            $layouts = [$detailed['frames'][count($detailed['frames']) - 1] ?? $model['start'], ...$detailed['polish']];
        } else {
            $layouts = [$model['start'], ...$this->relaxation->relaxSteps($model['outer'], $model['faces'], $model['start'])];
        }

        $center = $this->getCenter($layouts[0]);
        $size = .0;

        foreach ($layouts[0] as $point) {
            $size = max($size, hypot($point->x - $center->x, $point->y - $center->y));
        }

        $normalize = static fn (Point2D $point): Point2D => new Point2D(($point->x - $center->x) / $size, ($point->y - $center->y) / $size);
        $result = [];

        foreach (array_reverse($layouts) as $layout) {
            $result[] = array_map($normalize, $layout);
        }

        return ['outer' => $model['outer'], 'faces' => $faces, 'layouts' => $result];
    }

    /**
     * @param array<int, Point2D> $layout
     */
    private function getCenter(array $layout): Point2D
    {
        $x = array_map(static fn (Point2D $point): float => $point->x, $layout);
        $y = array_map(static fn (Point2D $point): float => $point->y, $layout);

        return new Point2D(array_sum($x) / max(count($x), 1), array_sum($y) / max(count($y), 1));
    }

    /**
     * Номера точек полей: по одной на каждое поле, внешнее тоже.
     *
     * @param Drawing $drawing
     *
     * @return array<string, int> поле => номер, отрицательный
     */
    private function getStars(array $drawing): array
    {
        $result = [];

        foreach ([$drawing['outer'], ...$drawing['faces']] as $face) {
            $result[self::getKey($face)] = -1 - count($result);
        }

        return $result;
    }

    private static function getKey(Edge $face): string
    {
        return implode('-', $face->vertexes);
    }

    /**
     * @param Drawing $drawing
     * @param array<string, int> $stars
     * @param list<array{int, int}> $edges
     */
    private function getFigure(array $drawing, array $stars, array $edges): EyeFigure
    {
        $tutte = $drawing['layouts'][count($drawing['layouts']) - 1];
        $walks = $points = [];

        foreach ($drawing['faces'] as $face) {
            $star = $stars[self::getKey($face)] ?? throw new LogicException('В двух укладках одного графа разные поля.');
            $walks[$star] = array_values($face->vertexes);
            $points[$star] = $this->getViewpoint(array_map(static fn (int $vertex): Point2D => $tutte[$vertex], $walks[$star]));
        }

        return $this->figure->build($tutte, $walks, $points, array_values($drawing['outer']->vertexes), $edges);
    }

    /**
     * Точка, из которой видно всё поле: середина области, откуда видна
     * каждая его сторона. Область — само поле, обрезанное по прямым своих
     * сторон.
     *
     * @param list<Point2D> $polygon
     */
    private function getViewpoint(array $polygon): Point2D
    {
        if (self::getArea($polygon) < 0) {
            $polygon = array_reverse($polygon);
        }

        $region = $polygon;

        foreach ($polygon as $index => $a) {
            $b = $polygon[($index + 1) % count($polygon)];
            $side = static fn (Point2D $point): float => ($b->x - $a->x) * ($point->y - $a->y) - ($b->y - $a->y) * ($point->x - $a->x);
            $next = [];

            foreach ($region as $position => $from) {
                $to = $region[($position + 1) % count($region)];
                [$before, $after] = [$side($from), $side($to)];

                if ($before >= 0) {
                    $next[] = $from;
                }

                if ($before * $after < 0) {
                    $share = $before / ($before - $after);
                    $next[] = new Point2D($from->x + $share * ($to->x - $from->x), $from->y + $share * ($to->y - $from->y));
                }
            }

            $region = $next;
        }

        $area = self::getArea($region);

        if ($area <= 0) {
            throw new LogicException('Поле не видно целиком ни из одной точки.');
        }

        $x = $y = .0;

        foreach ($region as $index => $a) {
            $b = $region[($index + 1) % count($region)];
            $part = ($a->x * $b->y - $a->y * $b->x) / (6 * $area);
            $x += $part * ($a->x + $b->x);
            $y += $part * ($a->y + $b->y);
        }

        return new Point2D($x, $y);
    }

    /**
     * @param list<Point2D> $polygon
     */
    private static function getArea(array $polygon): float
    {
        $result = .0;

        foreach ($polygon as $index => $a) {
            $b = $polygon[($index + 1) % count($polygon)];
            $result += ($a->x * $b->y - $a->y * $b->x) / 2;
        }

        return $result;
    }

    /**
     * Свёртка от плоского рисунка до шара и поворот её камеры в конце.
     *
     * Фигура построена над Таттом, а начинается свёртка с итогового рисунка,
     * после доводки. Разницу между ними вершины проходят по дороге, каждая
     * одним плавным движением: отдельным шагом до свёртки это выглядело
     * дрожью. Чем раньше разница пройдена, тем вернее дорога: над Таттом
     * рёбра не пересекаются по построению. Поэтому, если что-то задето,
     * она проходится быстрее, а если и так — шагами самой доводки, до
     * свёртки.
     *
     * @param Drawing $drawing
     * @param list<array{int, int}> $edges
     *
     * @return array{non-empty-list<State>, Matrix3D}
     */
    private function wrap(EyeFigure $figure, array $drawing, array $edges): array
    {
        $final = $drawing['layouts'][0];
        $tutte = $drawing['layouts'][count($drawing['layouts']) - 1];
        $plain = $this->getViews(static fn (float $moment): array => $figure->viewLayout($tutte, $moment));
        [$states] = $this->hold(array_column($plain, 1));
        $path = $this->getPath($states);
        $total = $path[count($path) - 1];
        $progress = [];

        foreach ($plain as $index => [$moment]) {
            $progress[] = [$moment, $path[$index] / $total];
        }

        foreach (self::SETTLE_SHARES as $settled) {
            $views = array_column($this->getViews(static function (float $moment) use ($figure, $final, $tutte, $progress, $settled): array {
                $share = min(self::getProgress($progress, $moment) / $settled, 1.0);

                return $figure->viewLayout(self::mixLayouts($final, $tutte, $share * $share * (3 - 2 * $share)), $moment);
            }), 1);

            if ($this->isClear($views, $edges)) {
                return $this->hold($views);
            }
        }

        return $this->hold([...$this->getUnwinding($figure, $drawing['layouts']), ...array_column($plain, 1)]);
    }

    /**
     * Какая доля движения свёртки позади в этой точке пути глаза.
     *
     * @param non-empty-list<array{float, float}> $progress точка пути и доля, по возрастанию
     */
    private static function getProgress(array $progress, float $moment): float
    {
        [$low, $high] = [0, count($progress) - 1];

        while ($high - $low > 1) {
            $middle = intdiv($low + $high, 2);

            if ($progress[$middle][0] <= $moment) {
                $low = $middle;
            } else {
                $high = $middle;
            }
        }

        [[$start, $from], [$end, $to]] = [$progress[$low], $progress[$high]];

        return $end > $start ? $from + ($to - $from) * min(max(($moment - $start) / ($end - $start), .0), 1.0) : $to;
    }

    /**
     * @param array<int, Point2D> $from
     * @param array<int, Point2D> $to
     *
     * @return array<int, Point2D>
     */
    private static function mixLayouts(array $from, array $to, float $share): array
    {
        $result = [];

        foreach ($from as $vertex => $point) {
            $result[$vertex] = new Point2D($point->x + $share * ($to[$vertex]->x - $point->x), $point->y + $share * ($to[$vertex]->y - $point->y));
        }

        return $result;
    }

    /**
     * Доводка, отмотанная назад шагами, какими она шла: каждый плоский.
     *
     * @param non-empty-list<array<int, Point2D>> $layouts
     *
     * @return list<array<int, Point3D>>
     */
    private function getUnwinding(EyeFigure $figure, array $layouts): array
    {
        $result = [];

        foreach (array_slice($layouts, 1) as $index => $next) {
            for ($sample = 0; $sample < self::FLAT_SAMPLES; $sample++) {
                $result[] = $figure->viewLayout(self::mixLayouts($layouts[$index], $next, $sample / self::FLAT_SAMPLES), .0);
            }
        }

        return $result;
    }

    /**
     * @param list<array<int, Point3D>> $views
     * @param list<array{int, int}> $edges
     */
    private function isClear(array $views, array $edges): bool
    {
        foreach ($views as $index => $points) {
            if ($index % self::CHECK_STEP === 0 && $this->geometry->countCrossings($points, $edges) > 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * Весь путь глаза: точка пути и что из неё видно.
     *
     * @param callable(float): array<int, Point3D> $look
     *
     * @return non-empty-list<array{float, array<int, Point3D>}>
     */
    private function getViews(callable $look): array
    {
        $previous = $look(.0);
        $result = [[.0, $previous]];

        for ($sample = 1; $sample <= self::SAMPLES; $sample++) {
            [$start, $end] = [2 * ($sample - 1) / self::SAMPLES, 2 * $sample / self::SAMPLES];
            $next = $look($end);
            array_push($result, ...$this->refine($look, $start, $previous, $end, $next));
            $result[] = [$end, $next];
            $previous = $next;
        }

        return $result;
    }

    /**
     * Камера держит рисунок в середине картинки.
     *
     * @param non-empty-list<array<int, Point3D>> $views
     *
     * @return array{non-empty-list<State>, Matrix3D}
     */
    private function hold(array $views): array
    {
        $turns = $this->camera->getTurns($views);
        $result = [];

        foreach ($views as $index => $points) {
            $points = self::turn($turns[$index], $points);
            $result[] = ['points' => $points, 'radius' => $this->camera->getRadius($points)];
        }

        return [$result, $turns[count($turns) - 1]];
    }

    /**
     * Точки пути между двумя, если между ними вершина успевает уйти далеко.
     *
     * @param callable(float): array<int, Point3D> $look
     * @param array<int, Point3D> $before
     * @param array<int, Point3D> $after
     *
     * @return list<array{float, array<int, Point3D>}>
     */
    private function refine(callable $look, float $start, array $before, float $end, array $after, int $depth = 0): array
    {
        if ($depth >= self::SPLITS || self::getShift($before, $after) <= self::SMOOTH) {
            return [];
        }

        $middle = ($start + $end) / 2;
        $points = $look($middle);

        return [
            ...$this->refine($look, $start, $before, $middle, $points, $depth + 1),
            [$middle, $points],
            ...$this->refine($look, $middle, $points, $end, $after, $depth + 1),
        ];
    }

    /**
     * Самый большой сдвиг вершины.
     *
     * @param array<int, Point3D> $before
     * @param array<int, Point3D> $after
     */
    private static function getShift(array $before, array $after): float
    {
        $result = .0;

        foreach ($before as $vertex => $point) {
            $result = max($result, $point->distance($after[$vertex]));
        }

        return $result;
    }

    /**
     * Шар в конце свёртки, с точками всех полей: у внешнего это вершина шатра.
     *
     * @return array<int, Point3D>
     */
    private function getBall(EyeFigure $figure, int $outerStar): array
    {
        $result = $figure->view(2.0);
        $result[$outerStar] = $figure->getHole();
        // Сначала вершины, потом точки полей, у обоих шаров одинаково.
        uksort($result, static fn (int $a, int $b): int => $a >= 0 && $b >= 0 ? $a <=> $b : $b <=> $a);

        return $result;
    }

    /**
     * @param array<int, Point3D> $from
     * @param array<int, Point3D> $to
     * @param array<int, list<int>> $faces
     */
    private function isMirrored(array $from, array $to, array $faces): bool
    {
        $star = array_key_first($faces) ?? throw new LogicException('На шаре нет полей.');
        [$a, $b] = $faces[$star];

        return $from[$star]->dot($from[$a]->cross($from[$b])) * $to[$star]->dot($to[$a]->cross($to[$b])) < 0;
    }

    /**
     * Поворот, после которого вершины второго шара ближе всего к вершинам
     * первого (Хорн): кватернион — старший собственный вектор матрицы 4×4,
     * его находят степени матрицы.
     *
     * @param array<int, Point3D> $from
     * @param array<int, Point3D> $to
     */
    private function getAlignment(array $from, array $to, int $count): Matrix3D
    {
        $sums = array_fill(0, 3, [.0, .0, .0]);

        foreach (array_slice($from, 0, $count, true) as $vertex => $point) {
            $target = [$to[$vertex]->x, $to[$vertex]->y, $to[$vertex]->z];

            foreach ([$point->x, $point->y, $point->z] as $row => $value) {
                foreach ($target as $column => $other) {
                    $sums[$row][$column] += $value * $other;
                }
            }
        }

        [[$xx, $xy, $xz], [$yx, $yy, $yz], [$zx, $zy, $zz]] = $sums;
        // Сдвиг делает все собственные числа положительными.
        $shift = 2.0 * $count;
        $matrix = [
            [$shift + $xx + $yy + $zz, $yz - $zy, $zx - $xz, $xy - $yx],
            [$yz - $zy, $shift + $xx - $yy - $zz, $xy + $yx, $zx + $xz],
            [$zx - $xz, $xy + $yx, $shift - $xx + $yy - $zz, $yz + $zy],
            [$xy - $yx, $zx + $xz, $yz + $zy, $shift - $xx - $yy + $zz],
        ];
        $quaternion = [1.0, 0.01, 0.02, 0.03];

        for ($step = 0; $step < 500; $step++) {
            $next = array_map(
                static fn (array $row): float => $row[0] * $quaternion[0] + $row[1] * $quaternion[1] + $row[2] * $quaternion[2] + $row[3] * $quaternion[3],
                $matrix,
            );
            $length = sqrt($next[0] ** 2 + $next[1] ** 2 + $next[2] ** 2 + $next[3] ** 2);
            $quaternion = [$next[0] / $length, $next[1] / $length, $next[2] / $length, $next[3] / $length];
        }

        $axis = new Point3D($quaternion[1], $quaternion[2], $quaternion[3]);
        $sine = $axis->length();

        return $sine < 1e-12 ? Matrix3D::identity() : Matrix3D::rotation($axis->scale(1 / $sine), 2 * atan2($sine, $quaternion[0]));
    }

    /**
     * @param array<int, Point3D> $points
     *
     * @return array<int, Point3D>
     */
    private static function turn(Matrix3D $turn, array $points): array
    {
        return array_map(static fn (Point3D $point): Point3D => $turn->apply($point), $points);
    }

    /**
     * Кадры, расставленные ровно по движению картинки, с разгоном в начале
     * и торможением в конце: где вершины движутся быстрее, кадров больше.
     *
     * Между кадрами картинка ведёт вершины по прямой, и на этой прямой они
     * могут задеть ребро, даже если оба кадра чистые. Там ставится ещё один
     * кадр с того же пути.
     *
     * @param non-empty-list<State> $states
     * @param list<array{int, int}> $edges
     *
     * @return non-empty-list<Timed>
     */
    private function pace(array $states, int $count, array $edges): array
    {
        $path = $this->getPath($states);
        $total = $path[count($path) - 1];
        $look = static fn (float $time): array => self::getState($states, $path, self::ease($time / ($count - 1)) * $total);
        $result = [[.0, $states[0]]];
        $previous = $states[0];

        for ($frame = 1; $frame < $count; $frame++) {
            $next = $frame === $count - 1 ? $states[count($states) - 1] : $look($frame);
            array_push($result, ...$this->insert($look, $edges, $frame - 1, $previous, $frame, $next));
            $result[] = [(float) $frame, $next];
            $previous = $next;
        }

        return $result;
    }

    /**
     * Длина пути картинки до каждого состояния: самый большой сдвиг вершины.
     *
     * @param non-empty-list<State> $states
     *
     * @return non-empty-list<float>
     */
    private function getPath(array $states): array
    {
        $down = new Point3D(z: -1.0);
        $result = [.0];

        foreach (array_slice($states, 1) as $index => $state) {
            $previous = $states[$index];
            $shift = .0;

            foreach ($state['points'] as $vertex => $point) {
                $here = $point->add($down, -1.0)->scale($state['radius']);
                $there = $previous['points'][$vertex]->add($down, -1.0)->scale($previous['radius']);
                $shift = max($shift, $here->distance($there));
            }

            $result[] = $result[$index] + $shift;
        }

        return $result;
    }

    /**
     * Состояние на этой длине пути.
     *
     * @param non-empty-list<State> $states
     * @param non-empty-list<float> $path
     *
     * @return State
     */
    private static function getState(array $states, array $path, float $goal): array
    {
        [$low, $high] = [0, count($path) - 1];

        while ($high - $low > 1) {
            $middle = intdiv($low + $high, 2);

            if ($path[$middle] <= $goal) {
                $low = $middle;
            } else {
                $high = $middle;
            }
        }

        $share = $path[$high] > $path[$low] ? min(max(($goal - $path[$low]) / ($path[$high] - $path[$low]), .0), 1.0) : .0;

        return self::mix($states[$low], $states[$high], $share);
    }

    /**
     * @param State $from
     * @param State $to
     *
     * @return State
     */
    private static function mix(array $from, array $to, float $share): array
    {
        $points = [];

        foreach ($from['points'] as $vertex => $point) {
            $points[$vertex] = $point->scale(1 - $share)->add($to['points'][$vertex], $share)->unit();
        }

        return ['points' => $points, 'radius' => $from['radius'] ** (1 - $share) * $to['radius'] ** $share];
    }

    /**
     * Кадры между двумя, если переход между ними задевает ребро.
     *
     * @param callable(float): State $look
     * @param list<array{int, int}> $edges
     * @param State $before
     * @param State $after
     *
     * @return list<Timed>
     */
    private function insert(callable $look, array $edges, float $start, array $before, float $end, array $after, int $depth = 0): array
    {
        if ($depth >= self::INSERTIONS || $this->geometry->countCrossings(self::mix($before, $after, 0.5)['points'], $edges) === 0) {
            return [];
        }

        $middle = ($start + $end) / 2;
        $state = $look($middle);

        return [
            ...$this->insert($look, $edges, $start, $before, $middle, $state, $depth + 1),
            [$middle, $state],
            ...$this->insert($look, $edges, $middle, $state, $end, $after, $depth + 1),
        ];
    }

    private static function ease(float $share): float
    {
        $path = match (true) {
            $share < self::EASE => $share ** 2 / (2 * self::EASE),
            $share > 1 - self::EASE => 1 - self::EASE - (1 - $share) ** 2 / (2 * self::EASE),
            default => $share - self::EASE / 2,
        };

        return $path / (1 - self::EASE);
    }

    /**
     * Кадры с поворотом шара: к концу вниз смотрит середина рисунка Б.
     *
     * @param non-empty-list<Timed> $states
     *
     * @return non-empty-list<BallFrame>
     */
    private function getFrames(array $states, int $duration, Point3D $end): array
    {
        [$axis, $angle] = Matrix3D::shortestTurn($end, new Point3D(z: -1.0));
        $start = $this->wrapFrames * (1 - self::TURN_OVERLAP);
        $length = $this->morphFrames + 2 * $this->wrapFrames * self::TURN_OVERLAP;
        $result = [];

        foreach ($states as [$time, $state]) {
            $share = min(max(($time - $start) / $length, .0), 1.0);
            $turn = Matrix3D::rotation($axis, $angle * $share ** 3 * (10 - 15 * $share + 6 * $share ** 2));
            $result[] = new BallFrame($time / $duration, $state['radius'], self::turn($turn, $state['points']));
        }

        return $result;
    }

    /**
     * @param array<int, array<int, true>> $connections
     *
     * @return list<array{int, int}>
     */
    private function getEdges(array $connections): array
    {
        $result = [];

        foreach ($connections as $a => $neighbours) {
            foreach (array_keys($neighbours) as $b) {
                if ($a < $b) {
                    $result[] = [$a, $b];
                }
            }
        }

        return $result;
    }
}
