<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Aggregates;

/**
 * Точки на единичном шаре и силы на них: энергия, сложенная из нескольких
 * слагаемых, и её производная по каждой точке. Координаты лежат отдельными
 * списками, а не объектами: энергия считается тысячи раз.
 */
final class BallPull
{
    public float $energy = .0;

    /** @var array<int, float> */
    public array $forceX;

    /** @var array<int, float> */
    public array $forceY;

    /** @var array<int, float> */
    public array $forceZ;

    /**
     * @param list<float> $x
     * @param list<float> $y
     * @param list<float> $z
     */
    public function __construct(public readonly array $x, public readonly array $y, public readonly array $z)
    {
        $this->forceX = $this->forceY = $this->forceZ = array_fill(0, count($x), .0);
    }

    /**
     * Точки расходятся ровно и не ложатся на чужие рёбра: каждая пара
     * вершин и каждая пара «вершина — чужое ребро» отталкивается как единица
     * на квадрат расстояния.
     *
     * Ребро — дуга, и ближайшая её точка бывает концом. Если считать только
     * расстояние до середины дуги, сила пропадает рывком, когда вершина
     * проходит мимо конца, и подбор на этом рывке застревает.
     *
     * @param int $count вершины — первые столько точек
     * @param list<array{int, int}> $edges
     */
    public function spread(int $count, array $edges, float $weight): void
    {
        $weight /= $count * $count;
        $energy = $this->energy;
        [$x, $y, $z] = [$this->x, $this->y, $this->z];
        [$forceX, $forceY, $forceZ] = [$this->forceX, $this->forceY, $this->forceZ];

        for ($a = 1; $a < $count; $a++) {
            [$ax, $ay, $az] = [$x[$a], $y[$a], $z[$a]];
            $gx = $gy = $gz = .0;

            for ($b = 0; $b < $a; $b++) {
                $dx = $ax - $x[$b];
                $dy = $ay - $y[$b];
                $dz = $az - $z[$b];
                $inverse = 1 / ($dx * $dx + $dy * $dy + $dz * $dz);
                $energy += $weight * $inverse;
                $pull = 2 * $weight * $inverse * $inverse;
                $gx -= $pull * $dx;
                $gy -= $pull * $dy;
                $gz -= $pull * $dz;
                $forceX[$b] += $pull * $dx;
                $forceY[$b] += $pull * $dy;
                $forceZ[$b] += $pull * $dz;
            }

            $forceX[$a] += $gx;
            $forceY[$a] += $gy;
            $forceZ[$a] += $gz;
        }

        $weight /= 4;

        foreach ($edges as [$a, $b]) {
            [$ax, $ay, $az, $bx, $by, $bz] = [$x[$a], $y[$a], $z[$a], $x[$b], $y[$b], $z[$b]];
            // Нормаль плоскости дуги и два края: за ними ближе всего конец.
            $nx = $ay * $bz - $az * $by;
            $ny = $az * $bx - $ax * $bz;
            $nz = $ax * $by - $ay * $bx;
            $square = $nx * $nx + $ny * $ny + $nz * $nz;
            $lx = $ny * $az - $nz * $ay;
            $ly = $nz * $ax - $nx * $az;
            $lz = $nx * $ay - $ny * $ax;
            $rx = $by * $nz - $bz * $ny;
            $ry = $bz * $nx - $bx * $nz;
            $rz = $bx * $ny - $by * $nx;
            $gx = $gy = $gz = .0;

            for ($vertex = 0; $vertex < $count; $vertex++) {
                if ($vertex === $a || $vertex === $b) {
                    continue;
                }

                $px = $x[$vertex];
                $py = $y[$vertex];
                $pz = $z[$vertex];

                if ($px * $lx + $py * $ly + $pz * $lz <= 0 || $px * $rx + $py * $ry + $pz * $rz <= 0) {
                    $end = $px * $ax + $py * $ay + $pz * $az > $px * $bx + $py * $by + $pz * $bz ? $a : $b;
                    $dx = $px - $x[$end];
                    $dy = $py - $y[$end];
                    $dz = $pz - $z[$end];
                    $inverse = 1 / ($dx * $dx + $dy * $dy + $dz * $dz);
                    $energy += $weight * $inverse;
                    $pull = 2 * $weight * $inverse * $inverse;
                    $forceX[$vertex] -= $pull * $dx;
                    $forceY[$vertex] -= $pull * $dy;
                    $forceZ[$vertex] -= $pull * $dz;
                    $forceX[$end] += $pull * $dx;
                    $forceY[$end] += $pull * $dy;
                    $forceZ[$end] += $pull * $dz;

                    continue;
                }

                $height = $px * $nx + $py * $ny + $pz * $nz;
                $sine = $height * $height / $square;

                // Вершина легла на ребро: так нельзя ни при какой цене.
                if ($sine < 1e-20) {
                    $energy = INF;

                    continue;
                }

                $cosine = sqrt(max(1 - $sine, 1e-9));
                $inverse = (1 + $cosine) / (2 * $sine);
                $energy += $weight * $inverse;
                $pull = -2 * $weight * $inverse * $inverse * $height / ($square * $cosine);
                $forceX[$vertex] += $pull * $nx;
                $forceY[$vertex] += $pull * $ny;
                $forceZ[$vertex] += $pull * $nz;
                $back = -$pull * $height / $square;
                $gx += $pull * $px + $back * $nx;
                $gy += $pull * $py + $back * $ny;
                $gz += $pull * $pz + $back * $nz;
            }

            $forceX[$a] += $by * $gz - $bz * $gy;
            $forceY[$a] += $bz * $gx - $bx * $gz;
            $forceZ[$a] += $bx * $gy - $by * $gx;
            $forceX[$b] += $gy * $az - $gz * $ay;
            $forceY[$b] += $gz * $ax - $gx * $az;
            $forceZ[$b] += $gx * $ay - $gy * $ax;
        }

        $this->energy = $energy;
        [$this->forceX, $this->forceY, $this->forceZ] = [$forceX, $forceY, $forceZ];
    }

    /**
     * Треугольники остаются повёрнутыми, как были: логарифм объёма
     * с серединой шара уходит в бесконечность, когда объём падает до нуля.
     *
     * @param list<array{int, int, int}> $triangles
     *
     * @return bool ложь, если какой-то уже вывернут
     */
    public function holdTriangles(array $triangles, float $weight): bool
    {
        [$x, $y, $z] = [$this->x, $this->y, $this->z];

        foreach ($triangles as [$a, $b, $c]) {
            $nx = $y[$b] * $z[$c] - $z[$b] * $y[$c];
            $ny = $z[$b] * $x[$c] - $x[$b] * $z[$c];
            $nz = $x[$b] * $y[$c] - $y[$b] * $x[$c];
            $volume = $x[$a] * $nx + $y[$a] * $ny + $z[$a] * $nz;

            if ($volume <= 0) {
                return false;
            }

            $this->energy -= $weight * log($volume);
            $pull = -$weight / $volume;
            $this->forceX[$a] += $pull * $nx;
            $this->forceY[$a] += $pull * $ny;
            $this->forceZ[$a] += $pull * $nz;
            $this->forceX[$b] += $pull * ($y[$c] * $z[$a] - $z[$c] * $y[$a]);
            $this->forceY[$b] += $pull * ($z[$c] * $x[$a] - $x[$c] * $z[$a]);
            $this->forceZ[$b] += $pull * ($x[$c] * $y[$a] - $y[$c] * $x[$a]);
            $this->forceX[$c] += $pull * ($y[$a] * $z[$b] - $z[$a] * $y[$b]);
            $this->forceY[$c] += $pull * ($z[$a] * $x[$b] - $x[$a] * $z[$b]);
            $this->forceZ[$c] += $pull * ($x[$a] * $y[$b] - $y[$a] * $x[$b]);
        }

        return true;
    }
}
