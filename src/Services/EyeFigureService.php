<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\Aggregates\BallPull;
use EugeneErg\Graphs\ValueObjects\EyeFigure;
use EugeneErg\Graphs\ValueObjects\Matrix3D;
use EugeneErg\Graphs\ValueObjects\Point2D;
use EugeneErg\Graphs\ValueObjects\Point3D;

/**
 * Подбирает фигуру, которая сверху видна как данный рисунок, а изнутри —
 * как ровный шар (`EyeFigure`).
 *
 * Рисунок задаёт места всех вершин на плоскости; свободны их высоты,
 * вершина шатра, место глаза и его хрусталик. В каждой грани есть точка,
 * из которой видна вся грань, и грань разрезана от неё на треугольники:
 * у треугольника высоты вершин ничем не связаны.
 *
 * Условие одно: со всего пути глаза каждый треугольник чаши видно изнутри,
 * а каждый треугольник шатра — снаружи, пока глаз снаружи, и изнутри
 * потом. Тогда пересечений не бывает нигде по дороге. Условие держит
 * логарифм: он уходит в бесконечность раньше, чем грань повернётся ребром.
 * Среди допустимых фигур ищется та, у которой на шаре вершины разошлись
 * ровно, а внешнему полю досталась своя доля, и ещё — чтобы рисунок не
 * сбивался в кучку по дороге.
 *
 * @phpstan-type Figure array{
 *     x: list<float>,
 *     y: list<float>,
 *     bowl: list<array{int, int, int}>,
 *     tent: list<array{int, int, int}>,
 *     edges: list<array{int, int}>,
 *     vertexes: int,
 *     share: float,
 * }
 */
final readonly class EyeFigureService
{
    /** Насколько выше чаши вначале стоят вершина шатра и глаз, в размерах рисунка. */
    private const float APEX = 30.0;

    private const float EYE = 0.5;

    /**
     * Глубина начальной чаши и как высоко над нею самое большее стоит глаз:
     * по одной попытке на высоту. Хороших фигур у рисунка несколько, и из
     * одного начала подбор иногда попадает в ту, что похуже.
     */
    private const float DEPTH = 0.5;

    private const array REACHES = [0.3, 1.0, 3.0];

    /** Вес условия «видно со всего пути»: от сильного к слабому. */
    private const array BARRIERS = [1.0, 1e-1, 1e-2];

    private const float LAST_BARRIER = 1e-3;

    /** Во сколько раз грубее идут попытки, пока не выбрана лучшая. */
    private const float DRAFT = 100.0;

    /** Вес доли внешнего поля. */
    private const float SHARE_WEIGHT = 100.0;

    /**
     * Вес ровности по дороге и места, откуда она меряется: доли пути от
     * глаза до вершины шатра, отложенные над нею.
     */
    private const float PATH_WEIGHT = 0.3;

    private const array PATH_PLACES = [1.0, 0.3, 0.0];

    /** Вес хрусталика: круглый не стоит ничего, сплющенный в щель — бесконечность. */
    private const float LENS_WEIGHT = 0.003;

    private const int ITERATIONS = 4000;

    /**
     * @param float $accuracy точность подбора: 1e-7 — ровнее всего, 1e-5 — в несколько раз быстрее
     */
    public function __construct(private MinimizerService $minimizer, private float $accuracy = 1e-7)
    {
    }

    /**
     * @param array<int, Point2D> $vertexes рисунок серединой в нуле и размахом в единицу
     * @param array<int, list<int>> $faces номер точки грани => обход; без внешней
     * @param array<int, Point2D> $stars номер точки грани => откуда видна вся грань
     * @param list<int> $outer обход внешней грани
     * @param list<array{int, int}> $edges рёбра, которые видны на рисунке
     */
    public function build(array $vertexes, array $faces, array $stars, array $outer, array $edges): EyeFigure
    {
        $points = $vertexes + $stars;
        $ids = array_keys($points);
        $index = array_flip($ids);
        $x = array_values(array_map(static fn (Point2D $point): float => $point->x, $points));
        $y = array_values(array_map(static fn (Point2D $point): float => $point->y, $points));
        $walks = array_map(static fn (array $walk): array => array_map(static fn (int $vertex): int => $index[$vertex], $walk), $faces);
        $bowl = [];

        foreach ($walks as $star => $walk) {
            foreach (self::getFan($index[$star], $walk) as $triangle) {
                $bowl[] = self::orient($triangle, $x, $y, false);
            }
        }

        $rim = array_map(static fn (int $vertex): int => $index[$vertex], $outer);
        $apex = count($ids);
        $x[] = array_sum(array_map(static fn (int $vertex): float => $x[$vertex], $rim)) / count($rim);
        $y[] = array_sum(array_map(static fn (int $vertex): float => $y[$vertex], $rim)) / count($rim);
        $corners = array_sum(array_map(static fn (array $walk): int => count($walk) - 2, $faces));
        $figure = [
            'x' => $x,
            'y' => $y,
            'bowl' => $bowl,
            'tent' => array_map(static fn (array $triangle): array => self::orient($triangle, $x, $y, true), self::getFan($apex, $rim)),
            'edges' => array_map(static fn (array $edge): array => [$index[$edge[0]], $index[$edge[1]]], $edges),
            'vertexes' => count($vertexes),
            // Поле с k вершинами берёт долю шара как k − 2: тогда углы у
            // разных полей похожи (Гаусс — Бонне).
            'share' => $corners / ($corners + count($outer) - 2),
        ];
        $state = $this->refine($figure, $this->getBestDraft($figure), self::LAST_BARRIER, $this->accuracy);
        $result = [];

        foreach ($ids as $position => $id) {
            $result[$id] = new Point3D($x[$position], $y[$position], $state[$position]);
        }

        [$height, $apexX, $apexY, $eyeX, $eyeY, $eyeZ, $xx, $xy, $xz, $yy, $yz, $zz] = array_slice($state, $apex);

        return new EyeFigure(
            $result,
            new Point3D($apexX, $apexY, $height),
            new Point3D($eyeX, $eyeY, $eyeZ),
            new Matrix3D(new Point3D($xx, $xy, $xz), new Point3D(.0, $yy, $yz), new Point3D(.0, .0, $zz)),
        );
    }

    /**
     * Лучшая из черновых фигур.
     *
     * @param Figure $figure
     *
     * @return list<float>
     */
    private function getBestDraft(array $figure): array
    {
        $best = [];
        $lowest = INF;

        foreach (self::REACHES as $reach) {
            $state = $this->getStart($figure, $reach);

            foreach (self::BARRIERS as $barrier) {
                $state = $this->refine($figure, $state, $barrier, $this->accuracy * self::DRAFT);
            }

            $energy = $this->evaluate($figure, $state, self::LAST_BARRIER)[0];

            if ($energy < $lowest) {
                [$best, $lowest] = [$state, $energy];
            }
        }

        return $best;
    }

    /**
     * @param Figure $figure
     * @param list<float> $state
     *
     * @return list<float>
     */
    private function refine(array $figure, array $state, float $barrier, float $accuracy): array
    {
        return $this->minimizer->minimize(
            fn (array $state): array => $this->evaluate($figure, $state, $barrier),
            $state,
            $accuracy,
            self::ITERATIONS,
        );
    }

    /**
     * Треугольники от точки к каждой стороне обхода.
     *
     * @param array<array-key, int> $walk
     *
     * @return list<array{int, int, int}>
     */
    private static function getFan(int $center, array $walk): array
    {
        $walk = array_values($walk);
        $result = [];

        foreach ($walk as $position => $vertex) {
            $result[] = [$center, $vertex, $walk[($position + 1) % count($walk)]];
        }

        return $result;
    }

    /**
     * Обход треугольника, при котором его нормаль смотрит наружу фигуры:
     * у чаши — вниз, у шатра — вверх.
     *
     * @param array{int, int, int} $triangle
     * @param list<float> $x
     * @param list<float> $y
     *
     * @return array{int, int, int}
     */
    private static function orient(array $triangle, array $x, array $y, bool $up): array
    {
        [$a, $b, $c] = $triangle;
        $area = ($x[$b] - $x[$a]) * ($y[$c] - $y[$a]) - ($y[$b] - $y[$a]) * ($x[$c] - $x[$a]);

        return $area > 0 === $up ? [$a, $b, $c] : [$a, $c, $b];
    }

    /**
     * Начальная фигура: чаша-параболоид, глаз над всеми её гранями, вершина
     * шатра высоко над ним. Она допустима всегда: сверху плоский рисунок
     * виден с нужной стороны, а глаз поднят выше плоскостей всех граней.
     *
     * @param Figure $figure
     *
     * @return list<float> высоты точек, высота и место вершины шатра, глаз, хрусталик построчно
     */
    private function getStart(array $figure, float $reach): array
    {
        ['x' => $x, 'y' => $y] = $figure;
        $apex = count($x) - 1;
        $heights = [];

        for ($point = 0; $point < $apex; $point++) {
            $heights[] = self::DEPTH * ($x[$point] ** 2 + $y[$point] ** 2);
        }

        $top = .0;

        foreach ($figure['bowl'] as [$a, $b, $c]) {
            [$ux, $uy, $vx, $vy] = [$x[$b] - $x[$a], $y[$b] - $y[$a], $x[$c] - $x[$a], $y[$c] - $y[$a]];
            [$px, $py] = [$x[$apex] - $x[$a], $y[$apex] - $y[$a]];
            $area = $ux * $vy - $uy * $vx;
            $top = max($top, $heights[$a]
                + ($px * $vy - $py * $vx) / $area * ($heights[$b] - $heights[$a])
                + ($ux * $py - $uy * $px) / $area * ($heights[$c] - $heights[$a]));
        }

        // У узкого треугольника плоскость почти отвесна, и глаз пришлось бы
        // поднять на сотни размеров рисунка: оттуда подбор уже не
        // выбирается. Чаша мельчает, пока глаз не окажется рядом.
        $scale = min(1.0, $reach / max($top, 1e-300));
        $heights = array_map(static fn (float $height): float => $height * $scale, $heights);
        $top = max([$top * $scale, ...$heights]);

        return [...$heights, $top + self::APEX, $x[$apex], $y[$apex], $x[$apex], $y[$apex], $top + self::EYE, 1.0, .0, .0, 1.0, .0, 1.0];
    }

    /**
     * Энергия фигуры и её градиент; null вместо градиента — какую-то грань
     * с пути глаза видно не с той стороны.
     *
     * @param Figure $figure
     * @param list<float> $state
     *
     * @return array{float, list<float>|null}
     */
    private function evaluate(array $figure, array $state, float $barrier): array
    {
        $apex = count($figure['x']) - 1;
        [$height, $apexX, $apexY, $eyeX, $eyeY, $eyeZ, $xx, $xy, $xz, $yy, $yz, $zz] = array_slice($state, $apex);

        if ($xx <= 0 || $yy <= 0 || $zz <= 0) {
            return [INF, null];
        }

        $visibility = $this->getVisibility($figure, $state, $barrier);

        if ($visibility === null) {
            return [INF, null];
        }

        [$energy, $forceX, $forceY, $forceZ, $eyeForce] = $visibility;
        [$x, $y, $lengths, $seenX, $seenY, $seenZ] = [$figure['x'], $figure['y'], [], [], [], []];

        for ($point = 0; $point < $apex; $point++) {
            [$px, $py, $pz] = [$x[$point] - $eyeX, $y[$point] - $eyeY, $state[$point] - $eyeZ];
            $a = $xx * $px + $xy * $py + $xz * $pz;
            $b = $yy * $py + $yz * $pz;
            $c = $zz * $pz;
            $length = 1 / sqrt($a * $a + $b * $b + $c * $c);
            $lengths[] = $length;
            $seenX[] = $a * $length;
            $seenY[] = $b * $length;
            $seenZ[] = $c * $length;
        }

        $ball = new BallPull($seenX, $seenY, $seenZ);
        $ball->spread($figure['vertexes'], $figure['edges'], 1.0);
        $this->holdShare($ball, $figure['bowl'], $figure['share']);
        $lens = array_fill(0, 6, .0);

        // Силы с шара — обратно на высоты, глаз и хрусталик.
        for ($point = 0; $point < $apex; $point++) {
            [$a, $b, $c] = [$ball->forceX[$point], $ball->forceY[$point], $ball->forceZ[$point]];
            $along = $a * $seenX[$point] + $b * $seenY[$point] + $c * $seenZ[$point];
            $a = ($a - $along * $seenX[$point]) * $lengths[$point];
            $b = ($b - $along * $seenY[$point]) * $lengths[$point];
            $c = ($c - $along * $seenZ[$point]) * $lengths[$point];
            [$px, $py, $pz] = [$x[$point] - $eyeX, $y[$point] - $eyeY, $state[$point] - $eyeZ];
            $lens[0] += $a * $px;
            $lens[1] += $a * $py;
            $lens[2] += $a * $pz;
            $lens[3] += $b * $py;
            $lens[4] += $b * $pz;
            $lens[5] += $c * $pz;
            $up = $xz * $a + $yz * $b + $zz * $c;
            $eyeForce[0] -= $xx * $a;
            $eyeForce[1] -= $xy * $a + $yy * $b;
            $eyeForce[2] -= $up;
            $forceZ[$point] += $up;
        }

        foreach (self::PATH_PLACES as $place) {
            [$cost, $pullX, $pullY, $pullZ] = $this->getPathCost($figure, $state, $height + $place * ($height - $eyeZ));
            $energy += $cost;

            foreach ($pullX as $point => $pull) {
                $forceZ[$point] += $pullZ[$point];
                $forceX[$apex] -= $pull;
                $forceY[$apex] -= $pullY[$point];
                $forceZ[$apex] -= (1 + $place) * $pullZ[$point];
                $eyeForce[2] += $place * $pullZ[$point];
            }
        }

        $square = $xx * $xx + $xy * $xy + $xz * $xz + $yy * $yy + $yz * $yz + $zz * $zz;
        $energy += $ball->energy + self::LENS_WEIGHT * (1.5 * log($square / 3) - log($xx * $yy * $zz));

        foreach ([$xx, $xy, $xz, $yy, $yz, $zz] as $number => $value) {
            $lens[$number] += 3 * self::LENS_WEIGHT * $value / $square;
        }

        $lens[0] -= self::LENS_WEIGHT / $xx;
        $lens[3] -= self::LENS_WEIGHT / $yy;
        $lens[5] -= self::LENS_WEIGHT / $zz;

        return [$energy, [...array_slice($forceZ, 0, $apex), $forceZ[$apex], $forceX[$apex], $forceY[$apex], ...$eyeForce, ...$lens]];
    }

    /**
     * Запас, с которым каждую грань видно с нужной стороны из каждой точки
     * пути, — под логарифмом. Точек три: издалека сверху, из вершины шатра
     * и с конечного места; между ними запас меняется линейно. И ещё все
     * вершины лежат ниже вершины шатра: иначе глаз пролетит мимо вершины
     * вплотную, и на шаре она мгновенно обежит полкруга.
     *
     * Запасы делятся на свою середину: у фигуры важна форма, а не размер.
     *
     * @param Figure $figure
     * @param list<float> $state
     *
     * @return array{float, array<int, float>, array<int, float>, array<int, float>, array{float, float, float}}|null энергия, силы на точки и на глаз
     */
    private function getVisibility(array $figure, array $state, float $barrier): ?array
    {
        $apex = count($figure['x']) - 1;
        [$x, $y] = [$figure['x'], $figure['y']];
        [$x[$apex], $y[$apex]] = [$state[$apex + 1], $state[$apex + 2]];
        [$eyeX, $eyeY, $eyeZ] = [$state[$apex + 3], $state[$apex + 4], $state[$apex + 5]];
        $bowl = count($figure['bowl']);
        $triangles = [...$figure['bowl'], ...$figure['tent']];
        $normals = $eyeMargins = $apexMargins = [];
        $pathSum = .0;

        foreach ($triangles as $number => [$a, $b, $c]) {
            [$ux, $uy, $uz] = [$x[$b] - $x[$a], $y[$b] - $y[$a], $state[$b] - $state[$a]];
            [$vx, $vy, $vz] = [$x[$c] - $x[$a], $y[$c] - $y[$a], $state[$c] - $state[$a]];
            $nx = $uy * $vz - $uz * $vy;
            $ny = $uz * $vx - $ux * $vz;
            $nz = $ux * $vy - $uy * $vx;
            $margin = ($x[$a] - $eyeX) * $nx + ($y[$a] - $eyeY) * $ny + ($state[$a] - $eyeZ) * $nz;
            $fromApex = $number < $bowl
                ? ($x[$a] - $x[$apex]) * $nx + ($y[$a] - $y[$apex]) * $ny + ($state[$a] - $state[$apex]) * $nz
                : .0;
            $fromAbove = $number < $bowl ? -$nz : $nz;

            if ($margin <= 0 || $fromAbove <= 0 || ($number < $bowl && $fromApex <= 0)) {
                return null;
            }

            $normals[] = [$nx, $ny, $nz, $ux, $uy, $uz, $vx, $vy, $vz];
            $eyeMargins[] = $margin;
            $apexMargins[] = $fromApex;
            $pathSum += $fromApex + $fromAbove;
        }

        for ($point = 0; $point < $apex; $point++) {
            if ($state[$apex] <= $state[$point]) {
                return null;
            }

            $pathSum += $state[$apex] - $state[$point];
        }

        $pathCount = $bowl + count($triangles) + $apex;
        $pathMean = $pathSum / $pathCount;
        $eyeMean = array_sum($eyeMargins) / count($triangles);
        $pathWeight = $barrier / $pathCount;
        $eyeWeight = $barrier / count($triangles);
        $energy = .0;
        $forceX = $forceY = $forceZ = array_fill(0, $apex + 1, .0);
        $eye = [.0, .0, .0];

        foreach ($triangles as $number => [$a, $b, $c]) {
            [$nx, $ny, $nz, $ux, $uy, $uz, $vx, $vy, $vz] = $normals[$number];
            $energy -= $eyeWeight * log($eyeMargins[$number] / $eyeMean);
            $pull = $eyeWeight * (1 / $eyeMean - 1 / $eyeMargins[$number]);
            // Сила на нормаль: запас линеен по ней.
            $gx = $pull * ($x[$a] - $eyeX);
            $gy = $pull * ($y[$a] - $eyeY);
            $gz = $pull * ($state[$a] - $eyeZ);
            $eye[0] -= $pull * $nx;
            $eye[1] -= $pull * $ny;
            $eye[2] -= $pull * $nz;

            if ($number < $bowl) {
                $energy -= $pathWeight * (log($apexMargins[$number] / $pathMean) + log(-$nz / $pathMean));
                $side = $pathWeight * (1 / $pathMean - 1 / $apexMargins[$number]);
                $gx += $side * ($x[$a] - $x[$apex]);
                $gy += $side * ($y[$a] - $y[$apex]);
                $gz += $side * ($state[$a] - $state[$apex]) - $pathWeight * (1 / $pathMean + 1 / $nz);
                $forceX[$apex] -= $side * $nx;
                $forceY[$apex] -= $side * $ny;
                $forceZ[$apex] -= $side * $nz;
                $pull += $side;
            } else {
                $energy -= $pathWeight * log($nz / $pathMean);
                $gz += $pathWeight * (1 / $pathMean - 1 / $nz);
            }

            // Нормаль — произведение двух сторон треугольника.
            [$bx, $by, $bz] = [$vy * $gz - $vz * $gy, $vz * $gx - $vx * $gz, $vx * $gy - $vy * $gx];
            [$cx, $cy, $cz] = [$gy * $uz - $gz * $uy, $gz * $ux - $gx * $uz, $gx * $uy - $gy * $ux];
            $forceX[$b] += $bx;
            $forceY[$b] += $by;
            $forceZ[$b] += $bz;
            $forceX[$c] += $cx;
            $forceY[$c] += $cy;
            $forceZ[$c] += $cz;
            $forceX[$a] += $pull * $nx - $bx - $cx;
            $forceY[$a] += $pull * $ny - $by - $cy;
            $forceZ[$a] += $pull * $nz - $bz - $cz;
        }

        for ($point = 0; $point < $apex; $point++) {
            $margin = $state[$apex] - $state[$point];
            $energy -= $pathWeight * log($margin / $pathMean);
            $pull = $pathWeight * (1 / $pathMean - 1 / $margin);
            $forceZ[$apex] += $pull;
            $forceZ[$point] -= $pull;
        }

        return [$energy, $forceX, $forceY, $forceZ, $eye];
    }

    /**
     * Насколько неровно рисунок виден с этой высоты над вершиной шатра,
     * в сравнении с его собственным размером, и силы на вершины.
     *
     * Без этого ровным бывает только конец: вершина, поднятая почти к самой
     * вершине шатра, на полпути улетает далеко в сторону, и весь остальной
     * рисунок сбивается в кучку.
     *
     * @param Figure $figure
     * @param list<float> $state
     *
     * @return array{float, list<float>, list<float>, list<float>}
     */
    private function getPathCost(array $figure, array $state, float $eyeHeight): array
    {
        $apex = count($figure['x']) - 1;
        $count = $figure['vertexes'];
        $x = $y = $z = $lengths = [];

        for ($vertex = 0; $vertex < $count; $vertex++) {
            $px = $figure['x'][$vertex] - $state[$apex + 1];
            $py = $figure['y'][$vertex] - $state[$apex + 2];
            $pz = $state[$vertex] - $eyeHeight;
            $length = 1 / sqrt($px * $px + $py * $py + $pz * $pz);
            $lengths[] = $length;
            $x[] = $px * $length;
            $y[] = $py * $length;
            $z[] = $pz * $length;
        }

        [$middleX, $middleY, $middleZ] = [array_sum($x) / $count, array_sum($y) / $count, array_sum($z) / $count];
        $size = .0;

        foreach ($x as $vertex => $value) {
            $size += (($value - $middleX) ** 2 + ($y[$vertex] - $middleY) ** 2 + ($z[$vertex] - $middleZ) ** 2) / $count;
        }

        $ball = new BallPull($x, $y, $z);
        $ball->spread($count, [], self::PATH_WEIGHT);
        $grow = 2 * $ball->energy / $count;
        $pullX = $pullY = $pullZ = [];

        foreach ($x as $vertex => $value) {
            $a = $size * $ball->forceX[$vertex] + $grow * ($value - $middleX);
            $b = $size * $ball->forceY[$vertex] + $grow * ($y[$vertex] - $middleY);
            $c = $size * $ball->forceZ[$vertex] + $grow * ($z[$vertex] - $middleZ);
            $along = $a * $value + $b * $y[$vertex] + $c * $z[$vertex];
            $pullX[] = ($a - $along * $value) * $lengths[$vertex];
            $pullY[] = ($b - $along * $y[$vertex]) * $lengths[$vertex];
            $pullZ[] = ($c - $along * $z[$vertex]) * $lengths[$vertex];
        }

        return [$size * $ball->energy, $pullX, $pullY, $pullZ];
    }

    /**
     * Чаша закрывает свою долю шара, остальное — внешнее поле. Телесный
     * угол треугольника — по ван Остерому и Штраке.
     *
     * @param list<array{int, int, int}> $triangles
     */
    private function holdShare(BallPull $ball, array $triangles, float $share): void
    {
        [$x, $y, $z] = [$ball->x, $ball->y, $ball->z];
        $sum = .0;
        $parts = [];

        foreach ($triangles as [$a, $b, $c]) {
            $nx = $y[$b] * $z[$c] - $z[$b] * $y[$c];
            $ny = $z[$b] * $x[$c] - $x[$b] * $z[$c];
            $nz = $x[$b] * $y[$c] - $y[$b] * $x[$c];
            $volume = $x[$a] * $nx + $y[$a] * $ny + $z[$a] * $nz;
            $base = 1 + $x[$a] * $x[$b] + $y[$a] * $y[$b] + $z[$a] * $z[$b]
                + $x[$b] * $x[$c] + $y[$b] * $y[$c] + $z[$b] * $z[$c]
                + $x[$c] * $x[$a] + $y[$c] * $y[$a] + $z[$c] * $z[$a];
            $sum += 2 * atan2($volume, $base);
            $parts[] = [$volume, $base, $nx, $ny, $nz];
        }

        $excess = abs($sum) / (4 * M_PI) - $share;
        $ball->energy += self::SHARE_WEIGHT * $excess * $excess;
        $factor = self::SHARE_WEIGHT * $excess * ($sum < 0 ? -1 : 1) / M_PI;

        foreach ($triangles as $number => [$a, $b, $c]) {
            [$volume, $base, $nx, $ny, $nz] = $parts[$number];
            $scale = $factor / ($volume * $volume + $base * $base);
            [$up, $side] = [$scale * $base, -$scale * $volume];
            $ball->forceX[$a] += $up * $nx + $side * ($x[$b] + $x[$c]);
            $ball->forceY[$a] += $up * $ny + $side * ($y[$b] + $y[$c]);
            $ball->forceZ[$a] += $up * $nz + $side * ($z[$b] + $z[$c]);
            $ball->forceX[$b] += $up * ($y[$c] * $z[$a] - $z[$c] * $y[$a]) + $side * ($x[$a] + $x[$c]);
            $ball->forceY[$b] += $up * ($z[$c] * $x[$a] - $x[$c] * $z[$a]) + $side * ($y[$a] + $y[$c]);
            $ball->forceZ[$b] += $up * ($x[$c] * $y[$a] - $y[$c] * $x[$a]) + $side * ($z[$a] + $z[$c]);
            $ball->forceX[$c] += $up * ($y[$a] * $z[$b] - $z[$a] * $y[$b]) + $side * ($x[$a] + $x[$b]);
            $ball->forceY[$c] += $up * ($z[$a] * $x[$b] - $x[$a] * $z[$b]) + $side * ($y[$a] + $y[$b]);
            $ball->forceZ[$c] += $up * ($x[$a] * $y[$b] - $y[$a] * $x[$b]) + $side * ($z[$a] + $z[$b]);
        }
    }
}
