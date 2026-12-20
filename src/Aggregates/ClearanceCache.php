<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Aggregates;

use EugeneErg\Graphs\Services\GeometryService;
use EugeneErg\Graphs\ValueObjects\Point2D;

/**
 * Просветы рисунка, которые не пересчитываются заново на каждый шаг.
 *
 * Просвет вершины — самое малое из расстояний до других вершин и до чужих
 * рёбер. Расслабление спрашивает просветы всех вершин без участия одной,
 * той, что сейчас шагает, — и раньше считало их с нуля для каждой вершины
 * на каждом круге: на графе в 30 вершин это больше 99% всего времени.
 * Здесь все расстояния хранятся, а когда вершина сдвигается, пересчитываются
 * только те, что её касаются: до неё самой и до её рёбер.
 *
 * Для каждой вершины помнится самое малое расстояние и кто в нём виноват
 * (вершина или концы ребра). Просвет без участия вершины v почти всегда
 * равен ему же; заново строку перебирают, только если виновата сама v.
 * Значения те же, что и при подсчёте с нуля: минимум одних и тех же чисел.
 */
final class ClearanceCache
{
    /** @var array<int, array<int, float>> вершина => другая вершина => расстояние */
    private array $points = [];

    /** @var array<int, array<int, float>> вершина => номер ребра => расстояние до него */
    private array $segments = [];

    /** @var array<int, array{float, int, int}> вершина => [просвет, виновник, второй виновник или -1] */
    private array $best = [];

    /** @var array<int, list<int>> вершина => номера её рёбер */
    private array $incident = [];

    /**
     * @param array<int, Point2D> $coordinates
     * @param array<int, array{int, int}> $lines все рёбра, с внешней гранью
     */
    public function __construct(
        private readonly GeometryService $geometry,
        private array $coordinates,
        private readonly array $lines,
    ) {
        foreach ($lines as $number => [$vertexA, $vertexB]) {
            $this->incident[$vertexA][] = $number;
            $this->incident[$vertexB][] = $number;
        }

        foreach ($coordinates as $vertex => $point) {
            foreach ($coordinates as $other => $otherPoint) {
                if ($other !== $vertex) {
                    $this->points[$vertex][$other] = $this->geometry->distance($point, $otherPoint);
                }
            }

            $this->segments[$vertex] = [];

            foreach ($lines as $number => [$vertexA, $vertexB]) {
                if ($vertexA !== $vertex && $vertexB !== $vertex) {
                    $this->segments[$vertex][$number] = $this->geometry->distanceToSegment($point, $coordinates[$vertexA], $coordinates[$vertexB]);
                }
            }
        }

        foreach (array_keys($coordinates) as $vertex) {
            $this->best[$vertex] = $this->scan($vertex, null);
        }
    }

    /**
     * Просвет каждой вершины, кроме `$excluded`, без участия `$excluded`:
     * ни расстояния до неё, ни расстояний до её рёбер.
     *
     * @return array<int, float>
     */
    public function without(int $excluded): array
    {
        $result = [];

        foreach ($this->best as $vertex => [$value, $culprit, $second]) {
            if ($vertex === $excluded) {
                continue;
            }

            $result[$vertex] = $culprit === $excluded || $second === $excluded
                ? $this->scan($vertex, $excluded)[0]
                : $value;
        }

        return $result;
    }

    public function move(int $vertex, Point2D $point): void
    {
        $this->coordinates[$vertex] = $point;

        foreach ($this->coordinates as $other => $otherPoint) {
            if ($other !== $vertex) {
                $distance = $this->geometry->distance($otherPoint, $point);
                $this->points[$vertex][$other] = $this->geometry->distance($point, $otherPoint);
                $this->points[$other][$vertex] = $distance;
            }
        }

        foreach ($this->lines as $number => [$vertexA, $vertexB]) {
            if ($vertexA !== $vertex && $vertexB !== $vertex) {
                $this->segments[$vertex][$number] = $this->geometry->distanceToSegment($point, $this->coordinates[$vertexA], $this->coordinates[$vertexB]);
            }
        }

        foreach ($this->incident[$vertex] ?? [] as $number) {
            [$vertexA, $vertexB] = $this->lines[$number];

            foreach ($this->coordinates as $other => $otherPoint) {
                if ($other !== $vertexA && $other !== $vertexB) {
                    $this->segments[$other][$number] = $this->geometry->distanceToSegment($otherPoint, $this->coordinates[$vertexA], $this->coordinates[$vertexB]);
                }
            }
        }

        $touched = array_fill_keys($this->incident[$vertex] ?? [], true);

        foreach (array_keys($this->coordinates) as $other) {
            [, $culprit, $second] = $this->best[$other];

            // Самое малое расстояние могло вырасти, только если оно касалось
            // сдвинутой вершины или её рёбер: тогда строку перебрать заново.
            if ($other === $vertex || $culprit === $vertex || $second === $vertex) {
                $this->best[$other] = $this->scan($other, null);

                continue;
            }

            $candidate = $this->points[$other][$vertex];

            if ($candidate < $this->best[$other][0]) {
                $this->best[$other] = [$candidate, $vertex, -1];
            }

            foreach (array_keys($touched) as $number) {
                if (! isset($this->segments[$other][$number])) {
                    continue;
                }

                $candidate = $this->segments[$other][$number];

                if ($candidate < $this->best[$other][0]) {
                    [$vertexA, $vertexB] = $this->lines[$number];
                    $this->best[$other] = [$candidate, $vertexA, $vertexB];
                }
            }
        }
    }

    /**
     * Самое малое расстояние строки, не касающееся `$excluded`, и его виновники.
     *
     * @return array{float, int, int}
     */
    private function scan(int $vertex, ?int $excluded): array
    {
        $best = [INF, -1, -1];

        foreach ($this->points[$vertex] ?? [] as $other => $distance) {
            if ($other !== $excluded && $distance < $best[0]) {
                $best = [$distance, $other, -1];
            }
        }

        foreach ($this->segments[$vertex] as $number => $distance) {
            [$vertexA, $vertexB] = $this->lines[$number];

            if ($vertexA !== $excluded && $vertexB !== $excluded && $distance < $best[0]) {
                $best = [$distance, $vertexA, $vertexB];
            }
        }

        return $best;
    }
}
