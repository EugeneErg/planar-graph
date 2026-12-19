<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\ValueObjects\Orthogonal\OrthogonalDrawing;
use EugeneErg\Graphs\ValueObjects\Point2D;

/**
 * Рисует ортогональный рисунок: сетка, вершины в её узлах, рёбра —
 * ломаные вдоль линий сетки. Анимации нет: здесь важен сам рисунок.
 */
final readonly class OrthogonalSvgService
{
    public function __construct(
        private float $cell = 56.0,
        private float $vertexRadius = 11.0,
        private float $margin = 24.0,
    ) {
    }

    public function render(OrthogonalDrawing $drawing): string
    {
        $points = [
            ...array_values($drawing->vertexes),
            ...array_merge([], ...array_values($drawing->edges)),
            ...array_merge([], ...array_values($drawing->boxes)),
        ];
        $minX = min([INF, ...array_map(static fn (Point2D $point): float => $point->x, $points)]);
        $minY = min([INF, ...array_map(static fn (Point2D $point): float => $point->y, $points)]);
        $width = $drawing->width();
        $height = $drawing->height();
        // Ось y на сетке смотрит вверх, в SVG — вниз.
        $place = fn (Point2D $point): string => self::number(($point->x - $minX) * $this->cell)
            .' '.self::number(($height - ($point->y - $minY)) * $this->cell);
        $body = '';

        for ($x = 0; $x <= $width; $x++) {
            $body .= sprintf('<line class="grid" x1="%1$s" y1="0" x2="%1$s" y2="%2$s"/>', self::number($x * $this->cell), self::number($height * $this->cell));
        }

        for ($y = 0; $y <= $height; $y++) {
            $body .= sprintf('<line class="grid" x1="0" y1="%1$s" x2="%2$s" y2="%1$s"/>', self::number($y * $this->cell), self::number($width * $this->cell));
        }

        foreach ($drawing->edges as $polyline) {
            $body .= sprintf('<path class="edge" d="M%s"/>', implode('L', array_map($place, $polyline)));
        }

        foreach ($drawing->vertexes as $vertex => $point) {
            if (isset($drawing->boxes[$vertex])) {
                // Вершина-прямоугольник: рёбра подходят к его краю, номер — посередине.
                [$low, $high] = $drawing->boxes[$vertex];
                $padding = $this->vertexRadius * 0.6;
                $body .= sprintf(
                    '<g class="vertex"><rect x="%s" y="%s" width="%s" height="%s" rx="%s"/>'
                    .'<text x="%s" y="%s" dominant-baseline="central" text-anchor="middle">%d</text></g>',
                    self::number(($low->x - $minX) * $this->cell - $padding),
                    self::number(($height - ($high->y - $minY)) * $this->cell - $padding),
                    self::number(($high->x - $low->x) * $this->cell + 2 * $padding),
                    self::number(($high->y - $low->y) * $this->cell + 2 * $padding),
                    self::number($padding),
                    self::number(($point->x - $minX) * $this->cell),
                    self::number(($height - ($point->y - $minY)) * $this->cell),
                    $vertex,
                );

                continue;
            }

            $body .= sprintf(
                '<g class="vertex" transform="translate(%s)"><circle r="%s"/>'
                .'<text dominant-baseline="central" text-anchor="middle">%d</text></g>',
                str_replace(' ', ',', $place($point)),
                self::number($this->vertexRadius),
                $vertex,
            );
        }

        $padding = $this->vertexRadius + $this->margin;
        $viewWidth = $width * $this->cell + 2 * $padding;
        $viewHeight = $height * $this->cell + 2 * $padding;

        return sprintf(
            '<?xml version="1.0" encoding="UTF-8"?>'
            .'<svg xmlns="http://www.w3.org/2000/svg" viewBox="%s %s %s %s" width="%s" height="%s">'
            .'<style>'
            .':root{color-scheme:light dark}'
            .'svg{--paper:#fdfdfc;--line:#3d3929;--edge:#8a8781;--grid:#ebe9e4;background:var(--paper)}'
            .'.grid{stroke:var(--grid);stroke-width:1}'
            .'.edge{fill:none;stroke:var(--edge);stroke-width:2.4;stroke-linejoin:round;stroke-linecap:round}'
            .'.vertex circle,.vertex rect{fill:var(--paper);stroke:var(--line);stroke-width:1.8}'
            .'.vertex text{fill:var(--line);font:600 11px/1 ui-monospace,SFMono-Regular,Menlo,monospace}'
            .'@media (prefers-color-scheme:dark){svg{--paper:#1f1e1d;--line:#e8e6dc;--edge:#6b6862;--grid:#2c2b29}}'
            .'</style>%s</svg>',
            self::number(-$padding),
            self::number(-$padding),
            self::number($viewWidth),
            self::number($viewHeight),
            self::number($viewWidth),
            self::number($viewHeight),
            $body,
        );
    }

    private static function number(float $value): string
    {
        $text = rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.');

        return $text === '' || $text === '-0' ? '0' : $text;
    }
}
