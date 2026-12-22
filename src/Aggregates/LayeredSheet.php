<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Aggregates;

use EugeneErg\Graphs\ValueObjects\Orthogonal\LayeredDrawing;
use EugeneErg\Graphs\ValueObjects\Point2D;

/**
 * Готовая плата, которую правят: площадки ставят и убирают, дорожки снимают
 * и кладут по одной, а где тесно — раздвигают всё полосой.
 *
 * Прямоугольник: minX, minY, maxX, maxY.
 *
 * @phpstan-type Box array{float, float, float, float}
 */
final class LayeredSheet
{
    /** @var array<int, Box> */
    private array $pads = [];

    /** @var non-empty-list<array<string, list<array{float, float}>>> слой => ребро «a-b» => точки */
    private array $layers;

    public function __construct(LayeredDrawing $drawing)
    {
        foreach ($drawing->pads as $vertex => [$low, $high]) {
            $this->pads[$vertex] = [$low->x, $low->y, $high->x, $high->y];
        }

        $layers = array_map(static fn (array $layer): array => array_map(
            static fn (array $trace): array => array_map(static fn (Point2D $point): array => [$point->x, $point->y], $trace),
            $layer,
        ), $drawing->layers);
        $this->layers = $layers === [] ? [[]] : $layers;
    }

    public function toDrawing(): LayeredDrawing
    {
        ksort($this->pads);

        return new LayeredDrawing(
            array_map(static fn (array $box): Point2D => new Point2D(($box[0] + $box[2]) / 2, ($box[1] + $box[3]) / 2), $this->pads),
            array_map(static fn (array $box): array => [new Point2D($box[0], $box[1]), new Point2D($box[2], $box[3])], $this->pads),
            array_map(static fn (array $layer): array => array_map(
                static fn (array $trace): array => array_map(static fn (array $point): Point2D => new Point2D(...$point), $trace),
                $layer,
            ), $this->layers),
        );
    }

    /**
     * @return array<int, Box>
     */
    public function pads(): array
    {
        return $this->pads;
    }

    /**
     * @param Box $box
     */
    public function putPad(int $vertex, array $box): void
    {
        $this->pads[$vertex] = $box;
    }

    public function removePad(int $vertex): void
    {
        unset($this->pads[$vertex]);
    }

    public function countLayers(): int
    {
        return count($this->layers);
    }

    public function addLayer(): int
    {
        $this->layers[] = [];

        return count($this->layers) - 1;
    }

    /**
     * Верхние слои, с которых ушли все дорожки.
     */
    public function dropEmptyLayers(): void
    {
        $layers = array_values(array_filter($this->layers, static fn (array $layer): bool => $layer !== []));
        $this->layers = $layers === [] ? [[]] : $layers;
    }

    /**
     * @return array<string, list<array{float, float}>>
     */
    public function traces(int $layer): array
    {
        return $this->layers[$layer];
    }

    /**
     * @param list<array{float, float}> $points
     */
    public function putTrace(int $layer, string $edge, array $points): void
    {
        $this->layers[$layer][$edge] = $points;
        ksort($this->layers[$layer]);
    }

    public function removeTrace(string $edge): void
    {
        foreach (array_keys($this->layers) as $layer) {
            unset($this->layers[$layer][$edge]);
        }
    }

    /**
     * Раздвинуть всё полосой: то, что лежит на линии, сдвигается на
     * `$before`, что дальше неё — ещё и на `$after`. Порядок и прямые углы
     * целы, а расстояния только растут.
     *
     * @param int<0, 1> $axis 0 — по x, 1 — по y
     */
    public function spread(int $axis, float $line, float $before, float $after): void
    {
        $shift = static fn (float $value): float => match (true) {
            $value > $line + 1e-9 => $value + $before + $after,
            $value > $line - 1e-9 => $value + $before,
            default => $value,
        };

        foreach ($this->pads as $vertex => $box) {
            $box[$axis] = $shift($box[$axis]);
            $box[$axis + 2] = $shift($box[$axis + 2]);
            $this->pads[$vertex] = $box;
        }

        foreach ($this->layers as $layer => $traces) {
            foreach ($traces as $edge => $points) {
                foreach ($points as $index => $point) {
                    $point[$axis] = $shift($point[$axis]);
                    $this->layers[$layer][$edge][$index] = $point;
                }
            }
        }
    }
}
