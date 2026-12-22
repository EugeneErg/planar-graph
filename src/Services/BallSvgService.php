<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\ValueObjects\BallFrame;
use EugeneErg\Graphs\ValueObjects\Point2D;
use EugeneErg\Graphs\ValueObjects\Point3D;

/**
 * Рисует выворачивание через шар анимированным SVG.
 *
 * Ребро — дуга большого круга, и рисуется оно кривой Безье, а не ломаной.
 * Проекция кривой Безье — кривая Безье проекций её точек, поэтому дуга
 * строится прямо в пространстве: четверти оборота хватает одной кривой,
 * глаз отличия от круга не увидит.
 *
 * Шар прозрачный. То, что на ближней к зрителю стороне, бледнее: сквозь
 * неё смотрят на рисунок. Ребро, которое переходит с одной стороны на
 * другую, разрезано на горизонте на две части — у каждой своя бледность.
 *
 * Поле, через которое выворачивают, обведено цветом внешней грани, а поле,
 * которое было внешним, — вторым цветом: они меняются местами.
 */
final readonly class BallSvgService
{
    private const string MARK = '#c96442';

    private const string WAS = '#4f8a5b';

    /** Бледность ближней стороны шара. */
    private const string NEAR = '0.35';

    /** Кривых на часть ребра: каждая — не больше четверти оборота. */
    private const int CURVES = 2;

    public function __construct(
        private float $vertexRadius = 11.0,
        private float $margin = 24.0,
        private float $minVertexGap = 1.2,
        private float $minSize = 260.0,
        private float $duration = 14.0,
    ) {
    }

    /**
     * @param non-empty-list<BallFrame> $frames
     * @param list<array{int, int}> $edges
     * @param int[] $next поле, которое станет внешним
     * @param int[] $was поле, которое было внешним
     */
    public function animate(array $frames, array $edges, array $next, array $was): string
    {
        $size = $this->getSize($frames);
        $keyTimes = implode(';', array_map(static fn (BallFrame $frame): string => self::number($frame->moment, 5), $frames));
        $marks = [...$this->getSides($was, 'was'), ...$this->getSides($next, 'mark')];
        $body = '';

        foreach ($edges as [$a, $b]) {
            $class = $marks[self::getKey($a, $b)] ?? '';
            [$first, $second] = $this->getPaths($frames, $a, $b, $size);
            $body .= $this->renderEdge($first, $this->getShades($frames, $a), $class, $keyTimes);
            $body .= $this->renderEdge($second, $this->getShades($frames, $b), $class, $keyTimes);
        }

        foreach (array_keys($frames[0]->vertexes) as $vertex) {
            $class = match (true) {
                in_array($vertex, $next, true) => 'mark',
                in_array($vertex, $was, true) => 'was',
                default => '',
            };
            $body .= $this->renderVertex($vertex, $frames, $size, $class, $keyTimes);
        }

        $radii = array_map(static fn (BallFrame $frame): string => self::number($frame->radius * $size, 1), $frames);
        $ball = sprintf('<circle class="ball" r="%s">%s</circle>', $radii[0], $this->renderAnimate('r', $radii, $keyTimes));

        return $this->renderDocument($size + $this->vertexRadius + $this->margin, $ball.$body);
    }

    /**
     * Радиус картинки: такой, чтобы шары-вершины не слипались ни в первом
     * кадре, ни в последнем.
     *
     * @param non-empty-list<BallFrame> $frames
     */
    private function getSize(array $frames): float
    {
        $closest = INF;

        foreach ([$frames[0], $frames[count($frames) - 1]] as $frame) {
            $points = array_values(array_map(fn (Point3D $point): Point2D => $this->project($point, $frame->radius), $frame->vertexes));

            foreach ($points as $index => $point) {
                foreach (array_slice($points, $index + 1) as $other) {
                    $closest = min($closest, hypot($point->x - $other->x, $point->y - $other->y));
                }
            }
        }

        $wanted = (2 + $this->minVertexGap) * $this->vertexRadius;

        return is_finite($closest) && $closest > 0 ? max($this->minSize, $wanted / $closest) : $this->minSize;
    }

    /**
     * @param int[] $face
     *
     * @return array<string, string>
     */
    private function getSides(array $face, string $class): array
    {
        $face = array_values($face);
        $result = [];

        foreach ($face as $index => $vertex) {
            $result[self::getKey($vertex, $face[($index + 1) % count($face)])] = $class;
        }

        return $result;
    }

    private static function getKey(int $a, int $b): string
    {
        return min($a, $b).'-'.max($a, $b);
    }

    /**
     * Две части ребра, по пути на кадр: от первого конца до разреза и от
     * разреза до второго.
     *
     * Разрез стоит на горизонте, а если всё ребро на одной стороне — там,
     * где стоял бы, будь второй конец на другой: ближе к тому концу, что
     * ближе к горизонту. Поэтому он нигде не прыгает, а когда вершина
     * переходит горизонт, её часть ребра как раз сжата в точку.
     *
     * @param non-empty-list<BallFrame> $frames
     *
     * @return array{non-empty-list<string>, non-empty-list<string>}
     */
    private function getPaths(array $frames, int $a, int $b, float $size): array
    {
        $first = $second = [];

        foreach ($frames as $frame) {
            [$from, $to] = [$frame->vertexes[$a], $frame->vertexes[$b]];
            [$before, $after] = [abs($from->z), abs($to->z)];
            $cut = $before + $after > 1e-12
                ? $from->scale($after)->add($to, $before)->unit()
                : $from->add($to)->unit();
            $first[] = $this->getPath($from, $cut, $frame->radius * $size);
            $second[] = $this->getPath($cut, $to, $frame->radius * $size);
        }

        return [$first, $second];
    }

    private function getPath(Point3D $from, Point3D $to, float $radius): string
    {
        $angle = 2 * asin(min(1.0, $from->distance($to) / 2));
        $handle = 4 / 3 * tan($angle / self::CURVES / 4);
        $result = 'M'.$this->write($from, $radius);
        $point = $from;

        for ($curve = 1; $curve <= self::CURVES; $curve++) {
            $next = $curve === self::CURVES ? $to : $this->slide($from, $to, $angle, $curve / self::CURVES);
            $result .= 'C'.$this->write($point->add($this->getHeading($point, $next), $handle), $radius)
                .' '.$this->write($next->add($this->getHeading($next, $point), $handle), $radius)
                .' '.$this->write($next, $radius);
            $point = $next;
        }

        return $result;
    }

    /**
     * Точка дуги в этой доле от начала.
     */
    private function slide(Point3D $from, Point3D $to, float $angle, float $share): Point3D
    {
        return $angle < 1e-6
            ? $from->scale(1 - $share)->add($to, $share)
            : $from->scale(sin((1 - $share) * $angle) / sin($angle))->add($to, sin($share * $angle) / sin($angle));
    }

    /**
     * Направление из точки вдоль дуги к другой точке.
     */
    private function getHeading(Point3D $from, Point3D $to): Point3D
    {
        $heading = $to->add($from, -$from->dot($to));
        $length = $heading->length();

        return $length > 1e-12 ? $heading->scale(1 / $length) : new Point3D();
    }

    private function project(Point3D $point, float $radius): Point2D
    {
        // Ось y на картинке смотрит вниз — как и у плоских укладок.
        return new Point2D($point->x * $radius, $point->y * $radius);
    }

    private function write(Point3D $point, float $radius): string
    {
        $place = $this->project($point, $radius);

        return self::number($place->x, 1).' '.self::number($place->y, 1);
    }

    /**
     * @param non-empty-list<string> $paths
     * @param non-empty-list<string> $shades
     */
    private function renderEdge(array $paths, array $shades, string $class, string $keyTimes): string
    {
        return sprintf(
            '<path class="edge%s" d="%s" opacity="%s">%s%s</path>',
            $class === '' ? '' : ' '.$class,
            $paths[0],
            $shades[0],
            $this->renderAnimate('d', $paths, $keyTimes),
            $this->renderAnimate('opacity', $shades, $keyTimes),
        );
    }

    /**
     * Бледность вершины и её частей рёбер: на какой она стороне шара.
     *
     * @param non-empty-list<BallFrame> $frames
     *
     * @return non-empty-list<string>
     */
    private function getShades(array $frames, int $vertex): array
    {
        return array_map(static fn (BallFrame $frame): string => $frame->vertexes[$vertex]->z > 0 ? self::NEAR : '1', $frames);
    }

    /**
     * @param non-empty-list<BallFrame> $frames
     */
    private function renderVertex(int $vertex, array $frames, float $size, string $class, string $keyTimes): string
    {
        $places = array_map(
            function (BallFrame $frame) use ($vertex, $size): string {
                $point = $this->project($frame->vertexes[$vertex], $frame->radius * $size);

                return self::number($point->x, 1).','.self::number($point->y, 1);
            },
            $frames,
        );
        $shades = $this->getShades($frames, $vertex);

        return sprintf(
            '<g class="vertex%s" transform="translate(%s)" opacity="%s">%s%s<circle r="%s"/>'
                .'<text dominant-baseline="central" text-anchor="middle">%d</text></g>',
            $class === '' ? '' : ' '.$class,
            $places[0],
            $shades[0],
            $this->renderAnimate('transform', $places, $keyTimes, 'animateTransform'),
            $this->renderAnimate('opacity', $shades, $keyTimes),
            self::number($this->vertexRadius, 1),
            $vertex,
        );
    }

    /**
     * @param non-empty-list<string> $values
     */
    private function renderAnimate(string $attribute, array $values, string $keyTimes, string $tag = 'animate'): string
    {
        if (count(array_unique($values)) < 2) {
            return '';
        }

        return sprintf(
            '<%s attributeName="%s"%s dur="%ss" values="%s" keyTimes="%s" fill="freeze"/>',
            $tag,
            $attribute,
            $tag === 'animateTransform' ? ' type="translate"' : '',
            self::number($this->duration, 1),
            implode(';', $values),
            $keyTimes,
        );
    }

    private function renderDocument(float $half, string $body): string
    {
        [$start, $side] = [self::number(-$half, 1), self::number(2 * $half, 1)];

        return sprintf(
            '<?xml version="1.0" encoding="UTF-8"?>'
            .'<svg xmlns="http://www.w3.org/2000/svg" viewBox="%s %s %s %s" width="%s" height="%s">'
            .'<style>'
            .':root{color-scheme:light dark}'
            .'svg{--paper:#fdfdfc;--line:#3d3929;--edge:#8a8781;--ball:#eef1f6;--rim:#c3cbd9;background:var(--paper)}'
            .'.ball{fill:var(--ball);stroke:var(--rim);stroke-width:1.5}'
            .'.edge{fill:none;stroke:var(--edge);stroke-width:2.4;stroke-linecap:round;stroke-linejoin:round}'
            .'.edge.mark{stroke:%s;stroke-width:3.2}'
            .'.edge.was{stroke:%s;stroke-width:3.2}'
            .'.vertex circle{fill:var(--paper);stroke:var(--line);stroke-width:1.8}'
            .'.vertex.mark circle{stroke:%s;stroke-width:2.4}'
            .'.vertex.was circle{stroke:%s;stroke-width:2.4}'
            .'.vertex text{fill:var(--line);font:600 11px/1 ui-monospace,SFMono-Regular,Menlo,monospace}'
            .'@media (prefers-color-scheme:dark){svg{--paper:#1f1e1d;--line:#e8e6dc;--edge:#8f8b83;--ball:#2a2c31;--rim:#4a5060}}'
            .'</style>%s</svg>',
            $start,
            $start,
            $side,
            $side,
            $side,
            $side,
            self::MARK,
            self::WAS,
            self::MARK,
            self::WAS,
            $body,
        );
    }

    private static function number(float $value, int $digits): string
    {
        $text = number_format($value, $digits, '.', '');
        $text = str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;

        return $text === '' || $text === '-0' ? '0' : $text;
    }
}
