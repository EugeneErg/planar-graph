<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\Aggregates\BallPull;
use EugeneErg\Graphs\ValueObjects\Point3D;

/**
 * Переход рисунка на шаре в другой рисунок того же графа.
 *
 * Вершины тянутся к своим новым местам, а рисунок держат точки полей:
 * из каждой видно всё своё поле, и треугольники от неё к его сторонам
 * повёрнуты в одну сторону. Пока это так у всех полей, рёбра не
 * пересекаются. Держит условие логарифм объёма треугольника с серединой
 * шара: он уходит в бесконечность раньше, чем треугольник вывернется, —
 * и заодно не даёт полю занять больше полушара.
 *
 * @phpstan-type Problem array{
 *     from: list<float>,
 *     to: list<float>,
 *     count: int,
 *     triangles: list<array{int, int, int}>,
 *     edges: list<array{int, int}>,
 * }
 */
final readonly class BallMorphService
{
    /** Сколько шагов цель проходит от начала до конца. */
    private const int STEPS = 40;

    /** Веса условия, пока цель идёт и когда она уже дошла. */
    private const float BARRIER = 1e-3;

    private const array LAST_BARRIERS = [3e-4, 1e-4, 3e-5, 1e-5, 1e-6];

    /** Во сколько раз просветы весомее условия. */
    private const float SPREAD = 10.0;

    /** Точки полей тянутся к своим местам во столько раз слабее вершин. */
    private const float STAR_PULL = 0.02;

    private const int ITERATIONS = 400;

    /** Сколько раз самое большее делится шаг, на котором треугольник вывернулся бы. */
    private const int SPLITS = 6;

    /** В скольких местах шага это проверяется. */
    private const int CHECKS = 4;

    public function __construct(private MinimizerService $minimizer, private float $accuracy = 1e-9)
    {
    }

    /**
     * @param array<int, Point3D> $from вершины, потом точки полей
     * @param array<int, Point3D> $to
     * @param int $count вершины — первые столько точек
     * @param array<int, list<int>> $faces точка поля => обход, все поля шара
     * @param list<array{int, int}> $edges рёбра, которые видны на рисунке
     *
     * @return non-empty-list<array<int, Point3D>>|null null, если начало или конец сами не плоские
     */
    public function morph(array $from, array $to, int $count, array $faces, array $edges): ?array
    {
        $ids = array_keys($from);
        $index = array_flip($ids);
        $edges = array_map(static fn (array $edge): array => [$index[$edge[0]], $index[$edge[1]]], $edges);
        $triangles = $this->getTriangles($from, $to, $faces, $index);

        if ($triangles === null) {
            return null;
        }

        $problem = [
            'from' => $this->toState($from),
            'to' => $this->toState($to),
            'count' => $count,
            'triangles' => $triangles,
            'edges' => $edges,
        ];
        $states = [$problem['from']];

        for ($step = 0; $step < self::STEPS; $step++) {
            array_push($states, ...$this->advance($problem, $states[count($states) - 1], $step / self::STEPS, ($step + 1) / self::STEPS));
        }

        foreach (self::LAST_BARRIERS as $barrier) {
            $states[] = $this->pull($problem, $states[count($states) - 1], 1.0, $barrier);
        }

        $result = array_map(fn (array $state): array => $this->toPoints($state, $ids), $states);
        $result[] = $to;

        return $result;
    }

    /**
     * Следующее состояние, а если по прямой к нему какой-то треугольник
     * вывернется — то и промежуточные.
     *
     * @param Problem $problem
     * @param list<float> $state
     *
     * @return non-empty-list<list<float>>
     */
    private function advance(array $problem, array $state, float $from, float $to, int $depth = 0): array
    {
        $next = $this->pull($problem, $state, $to, self::BARRIER);

        if ($depth >= self::SPLITS || $this->isStraightWayClear($state, $next, $problem['triangles'])) {
            return [$next];
        }

        $middle = ($from + $to) / 2;
        $first = $this->advance($problem, $state, $from, $middle, $depth + 1);

        return [...$first, ...$this->advance($problem, $first[count($first) - 1], $middle, $to, $depth + 1)];
    }

    /**
     * @param list<float> $from
     * @param list<float> $to
     * @param list<array{int, int, int}> $triangles
     */
    private function isStraightWayClear(array $from, array $to, array $triangles): bool
    {
        for ($check = 1; $check < self::CHECKS; $check++) {
            [$x, $y, $z] = $this->split($this->mix($from, $to, $check / self::CHECKS));

            if (! (new BallPull($x, $y, $z))->holdTriangles($triangles, .0)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Точки по дороге от одного состояния к другому.
     *
     * @param list<float> $from
     * @param list<float> $to
     *
     * @return list<float>
     */
    private function mix(array $from, array $to, float $share): array
    {
        $mixed = [];

        foreach ($from as $index => $value) {
            $mixed[] = (1 - $share) * $value + $share * $to[$index];
        }

        [$x, $y, $z] = $this->split($mixed);
        $result = [];

        foreach ($x as $point => $value) {
            array_push($result, $value, $y[$point], $z[$point]);
        }

        return $result;
    }

    /**
     * Точки состояния на единичном шаре и во сколько раз их пришлось сжать.
     *
     * @param list<float> $state
     *
     * @return array{list<float>, list<float>, list<float>, list<float>}
     */
    private function split(array $state): array
    {
        $x = $y = $z = $lengths = [];

        for ($at = 0, $total = count($state); $at < $total; $at += 3) {
            $length = 1 / sqrt($state[$at] ** 2 + $state[$at + 1] ** 2 + $state[$at + 2] ** 2);
            $lengths[] = $length;
            $x[] = $state[$at] * $length;
            $y[] = $state[$at + 1] * $length;
            $z[] = $state[$at + 2] * $length;
        }

        return [$x, $y, $z, $lengths];
    }

    /**
     * Треугольники полей, повёрнутые так, чтобы объём с серединой шара был
     * положителен. Если в конце какой-то повёрнут иначе, чем в начале, это
     * разные рисунки, и перехода между ними нет.
     *
     * @param array<int, Point3D> $from
     * @param array<int, Point3D> $to
     * @param array<int, list<int>> $faces
     * @param array<int, int> $index
     *
     * @return list<array{int, int, int}>|null
     */
    private function getTriangles(array $from, array $to, array $faces, array $index): ?array
    {
        $result = [];

        foreach ($faces as $star => $walk) {
            foreach ($walk as $position => $a) {
                $b = $walk[($position + 1) % count($walk)];
                $before = $from[$star]->dot($from[$a]->cross($from[$b]));
                $after = $to[$star]->dot($to[$a]->cross($to[$b]));

                if ($before * $after <= 0) {
                    return null;
                }

                $result[] = $before > 0
                    ? [$index[$star], $index[$a], $index[$b]]
                    : [$index[$star], $index[$b], $index[$a]];
            }
        }

        return $result;
    }

    /**
     * @param array<int, Point3D> $points
     *
     * @return list<float>
     */
    private function toState(array $points): array
    {
        $result = [];

        foreach ($points as $point) {
            array_push($result, $point->x, $point->y, $point->z);
        }

        return $result;
    }

    /**
     * @param list<float> $state
     * @param list<int> $ids
     *
     * @return array<int, Point3D>
     */
    private function toPoints(array $state, array $ids): array
    {
        $result = [];

        foreach ($ids as $position => $id) {
            $result[$id] = (new Point3D($state[3 * $position], $state[3 * $position + 1], $state[3 * $position + 2]))->unit();
        }

        return $result;
    }

    /**
     * Равновесие, когда цель прошла такую долю дороги.
     *
     * @param Problem $problem
     * @param list<float> $state откуда искать
     *
     * @return list<float>
     */
    private function pull(array $problem, array $state, float $share, float $barrier): array
    {
        $target = $this->mix($problem['from'], $problem['to'], $share);

        return $this->minimizer->minimize(
            fn (array $state): array => $this->evaluate($problem, $target, $state, $barrier),
            $state,
            $this->accuracy,
            self::ITERATIONS,
        );
    }

    /**
     * @param Problem $problem
     * @param list<float> $target
     * @param list<float> $state
     *
     * @return array{float, list<float>|null}
     */
    private function evaluate(array $problem, array $target, array $state, float $barrier): array
    {
        ['count' => $count, 'triangles' => $triangles, 'edges' => $edges] = $problem;
        [$x, $y, $z, $lengths] = $this->split($state);
        $ball = new BallPull($x, $y, $z);

        if (! $ball->holdTriangles($triangles, $barrier / count($triangles))) {
            return [INF, null];
        }

        $ball->spread($count, $edges, self::SPREAD * $barrier);
        $gradient = [];
        $energy = $ball->energy;

        foreach ($x as $point => $px) {
            [$py, $pz] = [$y[$point], $z[$point]];
            [$dx, $dy, $dz] = [$px - $target[3 * $point], $py - $target[3 * $point + 1], $pz - $target[3 * $point + 2]];
            $weight = ($point < $count ? 1.0 : self::STAR_PULL) / $count;
            $energy += $weight * ($dx * $dx + $dy * $dy + $dz * $dz);
            $gx = $ball->forceX[$point] + 2 * $weight * $dx;
            $gy = $ball->forceY[$point] + 2 * $weight * $dy;
            $gz = $ball->forceZ[$point] + 2 * $weight * $dz;
            // Вдоль радиуса силы нет: точка живёт на шаре.
            $along = $gx * $px + $gy * $py + $gz * $pz;
            $gradient[] = ($gx - $along * $px) * $lengths[$point];
            $gradient[] = ($gy - $along * $py) * $lengths[$point];
            $gradient[] = ($gz - $along * $pz) * $lengths[$point];
        }

        return [$energy, $gradient];
    }
}
