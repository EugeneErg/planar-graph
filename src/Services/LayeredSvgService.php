<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\ValueObjects\Orthogonal\LayeredDrawing;
use EugeneErg\Graphs\ValueObjects\Point2D;

/**
 * Рисует слои, как плату: каждый слой своим цветом, верхние поверх
 * нижних, площадки — поверх всего, с номером вершины.
 */
final readonly class LayeredSvgService
{
    private const int LAYER_COLORS = 6;

    public function __construct(
        private float $cell = 14.0,
        private float $margin = 24.0,
    ) {
    }

    public function render(LayeredDrawing $drawing): string
    {
        [$low, $high] = $drawing->bounds();
        $width = ($high->x - $low->x) * $this->cell;
        $height = ($high->y - $low->y) * $this->cell;
        // Ось y на сетке смотрит вверх, в SVG — вниз.
        $place = fn (Point2D $point): string => self::number(($point->x - $low->x) * $this->cell)
            .' '.self::number(($high->y - $point->y) * $this->cell);
        $body = '';

        foreach ($drawing->layers as $number => $layer) {
            $body .= sprintf('<g class="layer layer%d">', $number % self::LAYER_COLORS);

            foreach ($layer as $trace) {
                $body .= sprintf('<path d="M%s"/>', implode('L', array_map($place, $trace)));
            }

            $body .= '</g>';
        }

        foreach ($drawing->pads as $vertex => [$padLow, $padHigh]) {
            $center = $drawing->vertexes[$vertex];
            $body .= sprintf(
                '<g class="pad"><rect x="%s" y="%s" width="%s" height="%s" rx="%s"/>'
                .'<text x="%s" y="%s" dominant-baseline="central" text-anchor="middle">%d</text></g>',
                self::number(($padLow->x - $low->x) * $this->cell),
                self::number(($high->y - $padHigh->y) * $this->cell),
                self::number(($padHigh->x - $padLow->x) * $this->cell),
                self::number(($padHigh->y - $padLow->y) * $this->cell),
                self::number($this->cell * 0.4),
                self::number(($center->x - $low->x) * $this->cell),
                self::number(($high->y - $center->y) * $this->cell),
                $vertex,
            );
        }

        $viewWidth = $width + 2 * $this->margin;
        $viewHeight = $height + 2 * $this->margin;
        $trace = self::number($this->cell * 0.36);

        return sprintf(
            '<?xml version="1.0" encoding="UTF-8"?>'
            .'<svg xmlns="http://www.w3.org/2000/svg" viewBox="%s %s %s %s" width="%s" height="%s">'
            .'<style>'
            .':root{color-scheme:light dark}'
            .'svg{--paper:#fdfdfc;--line:#3d3929;--pad:#f1efe8;'
            .'--l0:#c2410c;--l1:#2563eb;--l2:#15803d;--l3:#9333ea;--l4:#b45309;--l5:#0e7490;background:var(--paper)}'
            .'.layer path{fill:none;stroke-width:%s;stroke-linejoin:round;stroke-linecap:round;opacity:.88}'
            .'.layer0 path{stroke:var(--l0)}.layer1 path{stroke:var(--l1)}.layer2 path{stroke:var(--l2)}'
            .'.layer3 path{stroke:var(--l3)}.layer4 path{stroke:var(--l4)}.layer5 path{stroke:var(--l5)}'
            .'.pad rect{fill:var(--pad);stroke:var(--line);stroke-width:1.6}'
            .'.pad text{fill:var(--line);font:600 11px/1 ui-monospace,SFMono-Regular,Menlo,monospace}'
            .'@media (prefers-color-scheme:dark){svg{--paper:#1f1e1d;--line:#e8e6dc;--pad:#2c2b29;'
            .'--l0:#fb923c;--l1:#60a5fa;--l2:#4ade80;--l3:#c084fc;--l4:#fbbf24;--l5:#22d3ee}}'
            .'</style>%s</svg>',
            self::number(-$this->margin),
            self::number(-$this->margin),
            self::number($viewWidth),
            self::number($viewHeight),
            self::number($viewWidth),
            self::number($viewHeight),
            $trace,
            $body,
        );
    }

    private static function number(float $value): string
    {
        $text = rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.');

        return $text === '' || $text === '-0' ? '0' : $text;
    }
}
