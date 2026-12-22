<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\Aggregates\RoutingSketch;
use LogicException;

/**
 * Дорожки без закреплённого порядка: каждая снимается и кладётся заново —
 * в тот слой и той стороной, где путь сейчас короче всего.
 *
 * Укладка слоя выбирается до того, как известны места площадок, и порядок
 * дорожек вокруг площадки в ней — один из возможных. Часть, которая держится
 * на двух вершинах, могла бы лечь и по другую сторону от ребра между ними,
 * а дорожка, обвивающая полрисунка, — уйти на соседний слой. Перечислять
 * такие свободы незачем: когда площадки стоят, порядок вообще ничем
 * не закреплён, лишь бы дорожки не пересекались, а это проверяет сам поиск
 * пути по эскизу.
 *
 * Снятая дорожка всегда может лечь туда, где лежала, поэтому каждый шаг
 * только укорачивает рисунок, и слоёв больше, чем было, не становится.
 */
final readonly class FreeRoutingService
{
    /** Проход, который убавил меньше этой доли длины, — последний. */
    private const float TOLERANCE = 0.005;

    private const int PASSES = 12;

    public function __construct(private SketchPathService $paths)
    {
    }

    /**
     * Слои с дорожками покороче. Если лишний слой окупается, он добавляется.
     *
     * @param non-empty-list<RoutingSketch> $sketches слои, где уже лежат все дорожки
     * @param float $layerPrice сколько длины должен сберечь лишний слой,
     *     в долях суммы расстояний между соединёнными площадками
     *
     * @return non-empty-list<RoutingSketch>
     */
    public function shorten(array $sketches, RoutingSketch $empty, float $layerPrice = INF): array
    {
        [$best, $cost] = $this->settle($sketches);
        $direct = 0.0;

        foreach ($best as $sketch) {
            foreach (array_keys($sketch->traces()) as $trace) {
                $direct += $sketch->padDistance(...self::ends($trace));
            }
        }

        while (is_finite($layerPrice)) {
            [$next, $nextCost] = $this->settle([...$best, clone $empty]);

            if ($cost - $nextCost <= $layerPrice * $direct) {
                break;
            }

            [$best, $cost] = [$next, $nextCost];
        }

        // Слой, с которого ушли все дорожки, не нужен.
        return array_values(array_filter($best, static fn (RoutingSketch $sketch): bool => $sketch->traces() !== [])) ?: $best;
    }

    /**
     * @param non-empty-list<RoutingSketch> $sketches
     *
     * @return array{non-empty-list<RoutingSketch>, float} слои и цена всех дорожек
     */
    private function settle(array $sketches): array
    {
        $sketches = array_map(static fn (RoutingSketch $sketch): RoutingSketch => clone $sketch, $sketches);
        $layers = [];

        foreach ($sketches as $layer => $sketch) {
            $layers += array_fill_keys(array_keys($sketch->traces()), $layer);
        }

        // Цена пути известна, только когда его ищут, поэтому сначала —
        // от самых длинных: от них и остальным теснее всего.
        $costs = [];

        foreach ($layers as $trace => $layer) {
            $costs[$trace] = $sketches[$layer]->length($trace);
        }

        $before = INF;

        for ($pass = 0; $pass < self::PASSES; $pass++) {
            arsort($costs);

            foreach (array_keys($costs) as $trace) {
                $own = $layers[$trace];
                $sketches[$own]->removeTrace($trace);
                $best = null;

                foreach ([$own => $sketches[$own]] + $sketches as $layer => $sketch) {
                    $found = $this->find($sketch, $trace, $best['cost'] ?? INF);

                    if ($found !== null) {
                        $best = [...$found, 'layer' => $layer];
                    }
                }

                if ($best === null) {
                    // Там, где она лежала, место осталось.
                    throw new LogicException(sprintf('Эскиз: дорожка %s не легла даже на прежнее место.', $trace));
                }

                $sketches[$best['layer']]->addTrace($trace, $best['path']);
                $layers[$trace] = $best['layer'];
                $costs[$trace] = $best['cost'];
            }

            $after = array_sum($costs);

            if ($before - $after <= self::TOLERANCE * $after) {
                break;
            }

            $before = $after;
        }

        return [$sketches, array_sum($costs)];
    }

    /**
     * @return array{cost: float, path: list<array{string, array{int, int}|null}>}|null
     */
    private function find(RoutingSketch $sketch, string $trace, float $limit): ?array
    {
        [$a, $b] = self::ends($trace);

        return $this->paths->find($sketch, $a, $b, $this->getGaps($sketch, $a), $this->getGaps($sketch, $b), $limit);
    }

    /**
     * Все щели края площадки: порядок выходов ничем не закреплён.
     *
     * @return array<string, true>
     */
    private function getGaps(RoutingSketch $sketch, int $pad): array
    {
        $gaps = [];

        foreach ($sketch->padRim($pad) as [$side]) {
            for ($index = count($sketch->crossingsOf($side)); $index >= 0; $index--) {
                $gaps[$side.':'.$index] = true;
            }
        }

        return $gaps;
    }

    /**
     * @return array{int, int}
     */
    private static function ends(string $trace): array
    {
        [$a, $b] = array_map(intval(...), explode(':', $trace));

        return [$a, $b];
    }
}
