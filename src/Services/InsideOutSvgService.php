<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\ValueObjects\Constraint\OuterFace;
use EugeneErg\Graphs\ValueObjects\InsideOutFrame;
use EugeneErg\Graphs\ValueObjects\Point2D;

/**
 * Рисует выворачивание анимированным SVG.
 *
 * Рёбра тут кривые, поэтому они не отрезки, а пути: у каждого ребра одно
 * и то же число точек во всех кадрах, и SMIL перетекает путь из кадра
 * в кадр. Поле, через которое выворачивают, обведено тем же цветом, что
 * и внешняя грань в основном рассказе: кольцо означает внешнюю грань, а
 * это поле ею и становится.
 */
final readonly class InsideOutSvgService
{
    private const string MARK = '#c96442';

    public function __construct(
        private GeometryService $geometry,
        private float $vertexRadius = 11.0,
        private float $margin = 24.0,
        private float $minVertexGap = 3.2,
        private float $duration = 8.0,
    ) {
    }

    /**
     * @param list<InsideOutFrame> $frames
     */
    public function animate(array $frames, OuterFace $outerFace): string
    {
        $frames = $this->scale($frames);
        $keyTimes = implode(';', array_map(self::moment(...), array_map(
            static fn (InsideOutFrame $frame): float => $frame->moment,
            $frames,
        )));
        $face = [];
        $count = count($outerFace->vertexes);

        for ($i = 0; $i < $count; $i++) {
            $face[InsideOutFrame::edgeKey($outerFace->vertexes[$i], $outerFace->vertexes[($i + 1) % $count])] = true;
        }

        $body = '';

        foreach (array_keys($frames[0]->edges) as $key) {
            $body .= $this->renderEdge($key, $frames, $keyTimes, isset($face[$key]));
        }

        foreach (array_keys($frames[0]->vertexes) as $vertex) {
            $body .= $this->renderVertex($vertex, $frames, $keyTimes, in_array($vertex, $outerFace->vertexes, true));
        }

        return $this->renderDocument($this->getViewBox($frames), $body);
    }

    /**
     * Растянуть так, чтобы в итоговом кадре шары не слипались.
     *
     * @param list<InsideOutFrame> $frames
     *
     * @return list<InsideOutFrame>
     */
    private function scale(array $frames): array
    {
        $last = array_values($frames[count($frames) - 1]->vertexes);
        $closest = INF;
        $count = count($last);

        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                $closest = min($closest, $this->geometry->distance($last[$i], $last[$j]));
            }
        }

        $factor = $closest > 0 && is_finite($closest)
            ? (2 * $this->vertexRadius + $this->minVertexGap * $this->vertexRadius) / $closest
            : 1.0;
        $move = static fn (Point2D $point): Point2D => new Point2D($point->x * $factor, $point->y * $factor);

        return array_map(static fn (InsideOutFrame $frame): InsideOutFrame => new InsideOutFrame(
            $frame->moment,
            array_map($move, $frame->vertexes),
            array_map(static fn (array $parts): array => array_map(static fn (array $part): array => array_map($move, $part), $parts), $frame->edges),
            $frame->hidden,
        ), $frames);
    }

    /**
     * @param list<InsideOutFrame> $frames
     */
    private function renderEdge(string $key, array $frames, string $keyTimes, bool $marked): string
    {
        $paths = array_map(static fn (InsideOutFrame $frame): string => self::path($frame->edges[$key]), $frames);
        $shown = array_map(static fn (InsideOutFrame $frame): string => isset($frame->hidden[$key]) ? '0' : '1', $frames);

        return sprintf(
            '<path class="edge%s" d="%s">%s%s</path>',
            $marked ? ' mark' : '',
            $paths[0],
            $this->renderAnimate('d', $paths, $keyTimes),
            // Ребро, через которое проходит полюс, на миг уходит за горизонт:
            // без этого внешнее поле не сменить никаким движением по плоскости.
            in_array('0', $shown, true) ? $this->renderAnimate('opacity', $shown, $keyTimes, true) : '',
        );
    }

    /**
     * @param list<InsideOutFrame> $frames
     */
    private function renderVertex(int $vertex, array $frames, string $keyTimes, bool $marked): string
    {
        $positions = array_map(
            static fn (InsideOutFrame $frame): string => self::coord($frame->vertexes[$vertex]->x).','.self::coord($frame->vertexes[$vertex]->y),
            $frames,
        );
        $radius = self::number($this->vertexRadius);

        return sprintf(
            '<g class="vertex" transform="translate(%s)">%s<circle class="base" r="%s"/>%s'
                .'<text dominant-baseline="central" text-anchor="middle">%d</text></g>',
            $positions[0],
            $this->renderAnimate('transform', $positions, $keyTimes, tag: 'animateTransform'),
            $radius,
            $marked ? sprintf('<circle class="ring" r="%s"/>', self::number($this->vertexRadius + 3)) : '',
            $vertex,
        );
    }

    /**
     * @param list<string> $values
     */
    private function renderAnimate(string $attribute, array $values, string $keyTimes, bool $discrete = false, string $tag = 'animate'): string
    {
        if (count(array_unique($values)) < 2) {
            return '';
        }

        return sprintf(
            '<%s attributeName="%s"%s dur="%ss" values="%s" keyTimes="%s"%s fill="freeze"/>',
            $tag,
            $attribute,
            $tag === 'animateTransform' ? ' type="translate"' : '',
            self::number($this->duration),
            implode(';', $values),
            $keyTimes,
            $discrete ? ' calcMode="discrete"' : '',
        );
    }

    /**
     * @param list<InsideOutFrame> $frames
     *
     * @return array{float, float, float, float}
     */
    private function getViewBox(array $frames): array
    {
        $minX = $minY = INF;
        $maxX = $maxY = -INF;

        foreach ($frames as $frame) {
            foreach ($frame->edges as $key => $parts) {
                if (isset($frame->hidden[$key])) {
                    continue;
                }

                foreach ($parts as $part) {
                    foreach ($part as $point) {
                        $minX = min($minX, $point->x);
                        $minY = min($minY, $point->y);
                        $maxX = max($maxX, $point->x);
                        $maxY = max($maxY, $point->y);
                    }
                }
            }

            foreach ($frame->vertexes as $point) {
                $minX = min($minX, $point->x);
                $minY = min($minY, $point->y);
                $maxX = max($maxX, $point->x);
                $maxY = max($maxY, $point->y);
            }
        }

        $padding = $this->vertexRadius + $this->margin;

        return [$minX - $padding, $minY - $padding, $maxX - $minX + $padding * 2, $maxY - $minY + $padding * 2];
    }

    /**
     * @param array{float, float, float, float} $viewBox
     */
    private function renderDocument(array $viewBox, string $body): string
    {
        [$x, $y, $width, $height] = array_map(self::number(...), $viewBox);

        return sprintf(
            '<?xml version="1.0" encoding="UTF-8"?>'
            .'<svg xmlns="http://www.w3.org/2000/svg" viewBox="%s %s %s %s" width="%s" height="%s">'
            .'<style>'
            .':root{color-scheme:light dark}'
            .'svg{--paper:#fdfdfc;--line:#3d3929;--edge:#8a8781;background:var(--paper)}'
            .'.edge{fill:none;stroke:var(--edge);stroke-width:2.4;stroke-linecap:round;stroke-linejoin:round}'
            .'.edge.mark{stroke:%s;stroke-width:3.2}'
            .'.vertex .base{fill:var(--paper);stroke:var(--line);stroke-width:1.8}'
            .'.vertex .ring{fill:none;stroke:%s;stroke-width:2.4}'
            .'.vertex text{fill:var(--line);font:600 11px/1 ui-monospace,SFMono-Regular,Menlo,monospace}'
            .'@media (prefers-color-scheme:dark){svg{--paper:#1f1e1d;--line:#e8e6dc;--edge:#6b6862}}'
            .'</style>%s</svg>',
            $x,
            $y,
            $width,
            $height,
            $width,
            $height,
            self::MARK,
            self::MARK,
            $body,
        );
    }

    /**
     * Ребро — одна или две половины. Половины пишутся отдельными «M»:
     * в момент прохода полюса они уходят на разные края круга.
     *
     * @param list<list<Point2D>> $parts
     */
    private static function path(array $parts): string
    {
        $result = '';

        foreach ($parts as $part) {
            $commands = array_map(static fn (Point2D $point): string => self::coord($point->x).' '.self::coord($point->y), $part);
            $result .= 'M'.implode('L', $commands);
        }

        return $result;
    }

    /**
     * Координата — целым пикселем: шары разнесены на десятки пикселей,
     * полпикселя глазу не видно, а точек в путях — десятки тысяч.
     */
    private static function coord(float $value): string
    {
        return (string) (int) round($value);
    }

    private static function number(float $value): string
    {
        $text = rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.');

        return $text === '' || $text === '-0' ? '0' : $text;
    }

    private static function moment(float $value): string
    {
        return rtrim(rtrim(number_format($value, 5, '.', ''), '0'), '.') ?: '0';
    }
}
