<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\ValueObjects\Harness\HarnessDrawing;
use EugeneErg\Graphs\ValueObjects\Harness\WirePiece;
use EugeneErg\Graphs\ValueObjects\Point2D;

/**
 * Рисует жгут: провода цветные, как жилы кабеля, поперёк трасс стяжки,
 * вершины поверх всего. Где провод лежит поверх чужого, у нижнего разрыв.
 */
final readonly class HarnessSvgService
{
    private const int COLORS = 10;

    /** На сколько соседей в трассе провод не должен быть похож. */
    private const int NEAR = 2;

    public function __construct(
        private float $vertexRadius = 13.0,
        private float $wireWidth = 2.1,
        private float $margin = 32.0,
    ) {
    }

    public function render(HarnessDrawing $drawing): string
    {
        [$low, $high] = $drawing->bounds();
        $colors = $this->getColors($drawing);
        $body = '<g class="wires">';

        foreach ($drawing->wires as $edge => $pieces) {
            if (isset($drawing->bridges[$edge])) {
                $body .= sprintf('<path class="gap" d="%s"/>', implode('', array_map(
                    static fn (array $bridge): string => 'M'.self::point($bridge[0]).'L'.self::point($bridge[1]),
                    $drawing->bridges[$edge],
                )));
            }

            $body .= sprintf(
                '<path class="wire w%d" d="M%s%s"/>',
                $colors[$edge],
                self::point($drawing->vertexes[(int) explode('-', $edge)[0]]),
                implode('', array_map($this->getPath(...), $pieces)),
            );
        }

        $body .= '</g><g class="ties">';

        foreach ($drawing->ties as [$from, $to]) {
            $body .= sprintf('<path d="M%sL%s"/>', self::point($from), self::point($to));
        }

        $body .= '</g>';

        foreach ($drawing->vertexes as $vertex => $place) {
            $body .= sprintf(
                '<g class="vertex"><circle cx="%1$s" cy="%2$s" r="%3$s"/>'
                .'<text x="%1$s" y="%2$s" dominant-baseline="central" text-anchor="middle">%4$d</text></g>',
                self::number($place->x),
                self::number($place->y),
                self::number($this->vertexRadius),
                $vertex,
            );
        }

        $width = self::number($high->x - $low->x + 2 * $this->margin);
        $height = self::number($high->y - $low->y + 2 * $this->margin);

        return sprintf(
            '<?xml version="1.0" encoding="UTF-8"?>'
            .'<svg xmlns="http://www.w3.org/2000/svg" viewBox="%s %s %s %s" width="%s" height="%s">'
            .'<style>'
            .':root{color-scheme:light dark}'
            .'svg{--paper:#fdfdfc;--node:#2f3640;--label:#fdfdfc;--tie:#2b2b2b;--w0:#e5484d;--w1:#3e8ef7;--w2:#eab308;'
            .'--w3:#30a46c;--w4:#a35bd6;--w5:#f07c1f;--w6:#12a5b8;--w7:#d6409f;--w8:#8d6e4f;--w9:#7a8794;background:var(--paper)}'
            .'.wire{fill:none;stroke-width:%s;stroke-linejoin:round}%s%s'
            .'.ties path{stroke:var(--tie);stroke-width:3.2;stroke-linecap:round}'
            .'.vertex circle{fill:var(--node)}'
            .'.vertex text{fill:var(--label);font:600 11px/1 ui-monospace,SFMono-Regular,Menlo,monospace}'
            .'@media (prefers-color-scheme:dark){svg{--paper:#1f1e1d;--node:#e8e6dc;--label:#1f1e1d;--tie:#c9c6ba}}'
            .'</style>%s</svg>',
            self::number($low->x - $this->margin),
            self::number($low->y - $this->margin),
            $width,
            $height,
            $width,
            $height,
            self::number($this->wireWidth),
            implode('', array_map(static fn (int $color): string => sprintf('.w%1$d{stroke:var(--w%1$d)}', $color), range(0, self::COLORS - 1))),
            // Соседнего провода в трассе разрыв не касается.
            $drawing->bridges === [] ? '' : sprintf('.gap{fill:none;stroke:var(--paper);stroke-width:%s}', self::number($this->wireWidth * 2.1)),
            $body,
        );
    }

    /**
     * Соседи по трассе разного цвета, а в остальном цвета расходуются
     * поровну. Сначала те, у кого соседей больше.
     *
     * @return array<string, int>
     */
    private function getColors(HarnessDrawing $drawing): array
    {
        $near = array_fill_keys(array_keys($drawing->wires), []);

        foreach ($drawing->bundles as $edges) {
            foreach ($edges as $index => $edge) {
                foreach (array_slice($edges, $index + 1, self::NEAR) as $other) {
                    $near[$edge][$other] = true;
                    $near[$other][$edge] = true;
                }
            }
        }

        uasort($near, static fn (array $a, array $b): int => count($b) <=> count($a));
        $result = [];
        $used = array_fill(0, self::COLORS, 0);

        foreach ($near as $edge => $others) {
            $taken = array_count_values(array_intersect_key($result, $others));
            $best = 0;

            for ($color = 1; $color < self::COLORS; $color++) {
                if ([$taken[$color] ?? 0, $used[$color]] < [$taken[$best] ?? 0, $used[$best]]) {
                    $best = $color;
                }
            }

            $result[$edge] = $best;
            $used[$best]++;
        }

        return $result;
    }

    private function getPath(WirePiece $piece): string
    {
        return $piece->radius === null
            ? 'L'.self::point($piece->to)
            : sprintf('A%1$s %1$s 0 0 %2$d %3$s', self::number($piece->radius), $piece->clockwise ? 1 : 0, self::point($piece->to));
    }

    private static function point(Point2D $point): string
    {
        return self::number($point->x).' '.self::number($point->y);
    }

    private static function number(float $value): string
    {
        $text = rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');

        return $text === '' || $text === '-0' ? '0' : $text;
    }
}
