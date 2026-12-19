<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\ValueObjects\Orthogonal;

use EugeneErg\Graphs\ValueObjects\Point2D;

/**
 * Сетка, по которой прокладываются дорожки верхних слоёв.
 *
 * Первый слой — ортогональный рисунок; его сетка растягивается в `$scale`
 * раз, чтобы между прежними линиями появились свободные, и каждая вершина
 * становится площадкой: точка — квадратом с полустороной `$radius`
 * клеток, прямоугольник — тем же прямоугольником с запасом в клетку.
 * Дорожка сходит с площадки с клетки её края и по площадкам не ходит.
 */
final readonly class RoutingGrid
{
    /** @var array<int, Point2D> */
    public array $vertexes;

    /** @var array<int, array{Point2D, Point2D}> */
    public array $pads;

    /** @var array<string, list<Point2D>> рёбра первого слоя */
    public array $first;

    /** @var array<string, int> клетка «x:y» => чья площадка */
    private array $owner;

    /** @var array{int, int, int, int} */
    private array $bounds;

    /**
     * @param array<int, int> $radius полусторона площадки-точки, по вершинам; по умолчанию 1
     * @param int $boxMargin запас площадки-прямоугольника вокруг вершины
     */
    public function __construct(OrthogonalDrawing $base, public int $scale, array $radius = [], int $boxMargin = 1)
    {
        $grow = static fn (Point2D $point): Point2D => new Point2D($point->x * $scale, $point->y * $scale);
        $this->vertexes = array_map($grow, $base->vertexes);
        $pads = [];
        $owner = [];

        foreach ($this->vertexes as $vertex => $point) {
            $half = isset($base->boxes[$vertex]) ? $boxMargin : ($radius[$vertex] ?? 1);
            [$low, $high] = isset($base->boxes[$vertex])
                ? array_map($grow, $base->boxes[$vertex])
                : [$point, $point];
            $pads[$vertex] = [
                new Point2D($low->x - $half, $low->y - $half),
                new Point2D($high->x + $half, $high->y + $half),
            ];

            for ($x = (int) $low->x - $half; $x <= (int) $high->x + $half; $x++) {
                for ($y = (int) $low->y - $half; $y <= (int) $high->y + $half; $y++) {
                    $owner[$x.':'.$y] = $vertex;
                }
            }
        }

        $this->pads = $pads;
        $this->owner = $owner;

        $this->first = array_map(static fn (array $polyline): array => array_map($grow, $polyline), $base->edges);

        $points = [...array_merge([], ...array_values($pads)), ...array_merge([], ...array_values($this->first))];
        $xs = array_map(static fn (Point2D $point): int => (int) $point->x, $points);
        $ys = array_map(static fn (Point2D $point): int => (int) $point->y, $points);
        $margin = 3 * $scale;
        $this->bounds = [
            min([0, ...$xs]) - $margin,
            min([0, ...$ys]) - $margin,
            max([0, ...$xs]) + $margin,
            max([0, ...$ys]) + $margin,
        ];
    }

    /**
     * @return array{int, int, int, int} minX, minY, maxX, maxY
     */
    public function bounds(): array
    {
        return $this->bounds;
    }

    public function owner(int $x, int $y): ?int
    {
        return $this->owner[$x.':'.$y] ?? null;
    }

    /**
     * Можно ли дорожке на эту клетку: внутри поля, не на его рамке.
     */
    public function contains(int $x, int $y): bool
    {
        [$minX, $minY, $maxX, $maxY] = $this->bounds;

        return $x > $minX && $x < $maxX && $y > $minY && $y < $maxY;
    }

    /**
     * Край площадки против часовой стрелки (ось y вверх): низ слева
     * направо, правый бок снизу вверх, верх справа налево, левый бок
     * сверху вниз.
     *
     * @return list<array{int, int}>
     */
    public function rim(int $vertex): array
    {
        [$low, $high] = $this->pads[$vertex];
        [$x0, $y0, $x1, $y1] = [(int) $low->x, (int) $low->y, (int) $high->x, (int) $high->y];
        $rim = [];

        for ($x = $x0; $x < $x1; $x++) {
            $rim[] = [$x, $y0];
        }

        for ($y = $y0; $y < $y1; $y++) {
            $rim[] = [$x1, $y];
        }

        for ($x = $x1; $x > $x0; $x--) {
            $rim[] = [$x, $y1];
        }

        for ($y = $y1; $y > $y0; $y--) {
            $rim[] = [$x0, $y];
        }

        return $rim;
    }

    /**
     * Клетки пути — в ломаную: только концы и изломы.
     *
     * @param list<array{int, int}> $path
     *
     * @return list<Point2D>
     */
    public static function polyline(array $path): array
    {
        $result = [];
        $count = count($path);

        foreach ($path as $index => [$x, $y]) {
            if ($index > 0 && $index < $count - 1) {
                [$px, $py] = $path[$index - 1];
                [$nx, $ny] = $path[$index + 1];

                if ($x - $px === $nx - $x && $y - $py === $ny - $y) {
                    continue;
                }
            }

            $result[] = new Point2D($x, $y);
        }

        return $result;
    }
}
