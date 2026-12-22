<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\ValueObjects\Matrix3D;
use EugeneErg\Graphs\ValueObjects\Point3D;

/**
 * Камера свёртки: рисунок остаётся в середине картинки и занимает её целиком.
 *
 * Вершин она не двигает, только поворачивает шар и меняет его размер.
 */
final readonly class BallCameraService
{
    /**
     * Повороты, которые держат рисунок снизу шара, по одному на кадр. Пока
     * рисунок меньше полушара, вниз смотрит середина наименьшей шапки, в
     * которую он помещается; дальше камера стоит.
     *
     * @param list<array<int, Point3D>> $frames
     *
     * @return list<Matrix3D>
     */
    public function getTurns(array $frames): array
    {
        $down = new Point3D(z: -1.0);
        $center = $down;
        $result = [];

        foreach ($frames as $points) {
            $next = $this->getCapCenter($points);

            if ($this->isWithinHalf($points, $next)) {
                $center = $next;
            }

            [$axis, $angle] = Matrix3D::shortestTurn($center, $down);
            $result[] = Matrix3D::rotation($axis, $angle);
        }

        return $result;
    }

    /**
     * Радиус шара, при котором рисунок доходит ровно до края картинки. Когда
     * рисунок накрыл полшара, до края доходит сам шар.
     *
     * @param array<int, Point3D> $points
     */
    public function getRadius(array $points): float
    {
        $reach = .0;

        foreach ($points as $point) {
            if ($point->z >= 0) {
                return 1.0;
            }

            $reach = max($reach, hypot($point->x, $point->y));
        }

        return $reach > 0 ? 1 / $reach : 1.0;
    }

    /**
     * @param array<int, Point3D> $points
     */
    private function isWithinHalf(array $points, Point3D $center): bool
    {
        foreach ($points as $point) {
            if ($point->dot($center) <= 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * Середина наименьшей шапки, в которой лежат все точки. Шапку держат
     * одна, две или три точки на её краю: к ним по одной добавляется самая
     * дальняя, пока за край никто не выходит.
     *
     * @param array<int, Point3D> $points
     */
    private function getCapCenter(array $points): Point3D
    {
        $points = array_values($points);

        if ($points === []) {
            return new Point3D(z: -1.0);
        }

        $center = array_reduce($points, static fn (Point3D $sum, Point3D $point): Point3D => $sum->add($point), new Point3D())->unit();
        $border = [$points[$this->getFarthest($points, $center)]];

        for ($step = count($points) * 4; $step > 0; $step--) {
            [$center, $border] = $this->getBestCap($border);
            $farthest = $points[$this->getFarthest($points, $center)];

            // Ничтожно далёкая точка — уже на краю: дальше только погрешность.
            if (in_array($farthest, $border, true) || $farthest->distance($center) <= $border[0]->distance($center) * (1 + 1e-9)) {
                break;
            }

            $border[] = $farthest;
        }

        return $center;
    }

    /**
     * @param non-empty-list<Point3D> $points
     */
    private function getFarthest(array $points, Point3D $center): int
    {
        $result = 0;
        $distance = -1.0;

        foreach ($points as $index => $point) {
            $next = $point->distance($center);

            if ($next > $distance) {
                [$result, $distance] = [$index, $next];
            }
        }

        return $result;
    }

    /**
     * Наименьшая шапка для нескольких точек: середина и точки на краю.
     *
     * @param non-empty-list<Point3D> $points
     *
     * @return array{Point3D, non-empty-list<Point3D>}
     */
    private function getBestCap(array $points): array
    {
        $best = null;
        $bestSize = INF;

        foreach ($this->getCandidates($points) as [$center, $border]) {
            $size = $points[$this->getFarthest($points, $center)]->distance($center);

            if ($size < $bestSize) {
                [$best, $bestSize] = [[$center, $border], $size];
            }
        }

        return $best ?? [$points[0], [$points[0]]];
    }

    /**
     * @param non-empty-list<Point3D> $points
     *
     * @return iterable<array{Point3D, non-empty-list<Point3D>}>
     */
    private function getCandidates(array $points): iterable
    {
        foreach ($points as $i => $a) {
            yield [$a, [$a]];

            foreach (array_slice($points, $i + 1) as $j => $b) {
                $middle = $a->add($b);

                if ($middle->length() > 1e-9) {
                    yield [$middle->unit(), [$a, $b]];
                }

                foreach (array_slice($points, $i + $j + 2) as $c) {
                    $normal = $b->add($a, -1.0)->cross($c->add($a, -1.0));

                    if ($normal->length() > 1e-20) {
                        yield [$normal->scale($normal->dot($a) < 0 ? -1.0 : 1.0)->unit(), [$a, $b, $c]];
                    }
                }
            }
        }
    }
}
