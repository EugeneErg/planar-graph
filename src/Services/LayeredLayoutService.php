<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\Aggregates\RoutingSketch;
use EugeneErg\Graphs\Aggregates\SliceAggregate;
use EugeneErg\Graphs\ValueObjects\Orthogonal\LayeredDrawing;
use EugeneErg\Graphs\ValueObjects\Orthogonal\LayerRouting;
use EugeneErg\Graphs\ValueObjects\Orthogonal\OrthogonalDrawing;
use EugeneErg\Graphs\ValueObjects\Orthogonal\RoutingGrid;
use EugeneErg\Graphs\ValueObjects\Point2D;
use EugeneErg\Graphs\ValueObjects\SeededSlice;
use EugeneErg\Graphs\ValueObjects\ZeroSlice;
use Exception;

/**
 * Рисунок графа по слоям, как плата: непланарный граф раскладывается по
 * плоским слоям (`LayerService`), первый рисуется ортогонально
 * (`OrthogonalLayoutService`), остальные прокладываются дорожками по той же
 * сетке между теми же площадками — способом, который выбрал пользователь
 * (`LayerRouting`).
 *
 * Плоский граф выходит одним слоем — тем же ортогональным рисунком, только
 * с площадками.
 */
final readonly class LayeredLayoutService
{
    /**
     * Во сколько раз растягивать сетку первого слоя: между соседними
     * площадками нужна хотя бы одна свободная линия.
     */
    private const int SCALE = 4;

    /** Сколько укладок слоя перебирать (каждую — со своим зеркалом). */
    private const int CANDIDATES = 4;

    /** Сколько рисунков первого слоя перебирать, если не сказано иначе. */
    private const int BASES = 8;

    public function __construct(
        private LayerService $layers,
        private OrthogonalLayoutService $orthogonal,
        private PlanarService $planar,
        private ShortestRoutingService $shortest,
        private TopologicalRoutingService $topology,
        private SketchGeometryService $sketchGeometry,
        private TraceStraighteningService $straightening,
        private LayeredSvgService $svg,
    ) {
    }

    /**
     * @param array<int, array<int, true>> $connections
     * @param int $reroutePasses для `Exact`: сколько раз переразводить
     *     дорожки слоя (`TopologicalRoutingService::route`). Каждый проход
     *     примерно удваивает время, а на полных графах сокращает дорожки
     *     на несколько процентов; где-то разница может быть заметнее
     * @param int $bases сколько рисунков первого слоя перебрать. Площадки
     *     стоят там, где их поставил первый слой, и одинаково хороших
     *     рисунков у него много, а дорожки верхних слоёв от него
     *     отличаются в разы. Первый рисунок — по срезу `$slice`, остальные —
     *     по случайным; время растёт пропорционально, 1 — только свой срез
     *
     * @throws Exception
     */
    public function connectionsToDrawing(
        array $connections,
        SliceAggregate $slice,
        LayerRouting $routing = LayerRouting::Exact,
        int $reroutePasses = 0,
        int $bases = self::BASES,
    ): LayeredDrawing {
        $layers = $this->layers->split($connections);
        $upper = array_slice($layers, 1);
        $best = $this->drawOnBase($layers[0], $upper, $slice, $routing, $reroutePasses);

        // Плоскому графу перебирать нечего: дорожек сверху нет.
        for ($seed = 1; $seed < $bases && $upper !== []; $seed++) {
            $candidate = $this->drawOnBase($layers[0], $upper, new SliceAggregate(new SeededSlice($seed)), $routing, $reroutePasses);

            if ([count($candidate->layers), $candidate->length()] < [count($best->layers), $best->length()]) {
                $best = $candidate;
            }
        }

        return $best;
    }

    /**
     * Рисунок при одном выборе первого слоя.
     *
     * @param array<int, array<int, true>> $first
     * @param list<array<int, array<int, true>>> $upper
     *
     * @throws Exception
     */
    private function drawOnBase(
        array $first,
        array $upper,
        SliceAggregate $slice,
        LayerRouting $routing,
        int $reroutePasses,
    ): LayeredDrawing {
        $base = $this->orthogonal->connectionsToDrawing($first, $slice);

        if ($routing === LayerRouting::Short) {
            $grid = new RoutingGrid($base, self::SCALE);

            return $this->straightening->straighten($this->toDrawing($grid, $this->shortest->route($grid, $upper)));
        }

        return $this->straightening->straighten($this->routeExact($base, $upper, $reroutePasses));
    }

    /**
     * @param array<int, array<int, true>> $connections
     *
     * @throws Exception
     */
    public function connectionsToSvg(
        array $connections,
        SliceAggregate $slice,
        LayerRouting $routing = LayerRouting::Exact,
        int $reroutePasses = 0,
        int $bases = self::BASES,
    ): string {
        return $this->svg->render($this->connectionsToDrawing($connections, $slice, $routing, $reroutePasses, $bases));
    }

    /**
     * Каждый верхний слой — по своей укладке: сначала топологический
     * эскиз (`TopologicalRoutingService`) — с какой стороны каких площадок
     * идёт каждая дорожка, — потом геометрия по нему
     * (`SketchGeometryService`). Каждый слой раздвигает линии сетки
     * по-своему; общие линии стоят так, чтобы хватило всем, и каждый слой
     * растягивается до них — равномерно внутри промежутков, поэтому порядок
     * и прямые углы не меняются ни у одного слоя.
     *
     * @param list<array<int, array<int, true>>> $upper
     *
     * @throws Exception
     */
    private function routeExact(OrthogonalDrawing $base, array $upper, int $reroutePasses): LayeredDrawing
    {
        $grid = new RoutingGrid($base, self::SCALE);
        $frame = array_map(floatval(...), $grid->bounds());
        $layouts = [];
        $sketchXs = [];
        $sketchYs = [];

        foreach ($upper as $layer) {
            [$rotations, $order, $extra] = $this->getPlan($layer, $base->vertexes);
            $sketch = null;

            // Из укладок-кандидатов — та, при которой дорожки короче.
            foreach ($rotations as $rotation) {
                $candidate = new RoutingSketch($grid->pads, $frame);
                $this->topology->route($candidate, $rotation, $order, $reroutePasses);

                if ($sketch === null || $candidate->length() < $sketch->length()) {
                    $sketch = $candidate;
                }
            }

            if ($sketch === null) {
                continue;
            }

            [$xs, $ys, $traces] = $this->sketchGeometry->layout($sketch);
            $layouts[] = [$xs, $ys, $traces, $extra];
            $sketchXs = $sketch->xs;
            $sketchYs = $sketch->ys;
        }

        if ($layouts === []) {
            return $this->toDrawing($grid, []);
        }

        // Линии сетки у всех слоёв общие; промежуток между соседними — самый
        // широкий из нужных слоям, и первому слою тоже.
        $globalXs = $this->getGlobalLines($sketchXs, array_column($layouts, 0));
        $globalYs = $this->getGlobalLines($sketchYs, array_column($layouts, 1));
        $first = fn (Point2D $point): Point2D => new Point2D(
            $this->map($point->x, $sketchXs, $globalXs),
            $this->map($point->y, $sketchYs, $globalYs),
        );
        $routed = [];

        foreach ($layouts as [$xs, $ys, $traces, $extra]) {
            $layer = [];

            foreach ($traces as $key => $points) {
                [$a, $b] = array_map(intval(...), explode(':', $key));

                // Связки между кусками слоя нужны были только как стены.
                if (isset($extra[min($a, $b).'-'.max($a, $b)])) {
                    continue;
                }

                $mapped = array_map(fn (Point2D $point): Point2D => new Point2D(
                    $this->map($point->x, $xs, $globalXs),
                    $this->map($point->y, $ys, $globalYs),
                ), $points);
                $layer[min($a, $b).'-'.max($a, $b)] = $a < $b ? $mapped : array_reverse($mapped);
            }

            ksort($layer);
            $routed[] = $layer;
        }

        return new LayeredDrawing(
            array_map($first, $grid->vertexes),
            array_map(static fn (array $pad): array => [$first($pad[0]), $first($pad[1])], $grid->pads),
            [array_map(static fn (array $polyline): array => array_map($first, $polyline), $grid->first), ...$routed],
        );
    }

    /**
     * @param list<float> $own линии первого слоя
     * @param list<list<float>> $layers где встали те же линии в каждом верхнем слое
     *
     * @return list<float>
     */
    private function getGlobalLines(array $own, array $layers): array
    {
        $result = [0.0];

        for ($k = 1; $k < count($own); $k++) {
            $gap = $own[$k] - $own[$k - 1];

            foreach ($layers as $lines) {
                $gap = max($gap, $lines[$k] - $lines[$k - 1]);
            }

            $result[] = $result[$k - 1] + $gap;
        }

        return $result;
    }

    /**
     * Координату из линий одного слоя — в общие: внутри промежутка между
     * линиями растяжение равномерное, поэтому ничего не меняет порядка.
     *
     * @param list<float> $from
     * @param list<float> $to
     */
    private function map(float $value, array $from, array $to): float
    {
        $last = count($from) - 1;

        for ($k = 0; $k < $last; $k++) {
            if ($value <= $from[$k + 1] || $k === $last - 1) {
                $span = $from[$k + 1] - $from[$k];

                return $to[$k] + ($span == 0 ? 0 : ($value - $from[$k]) * ($to[$k + 1] - $to[$k]) / $span);
            }
        }

        return $to[0];
    }

    /**
     * Укладка слоя и порядок его рёбер.
     *
     * Несвязный слой сначала связывается вспомогательными рёбрами между
     * ближайшими вершинами кусков — мосты плоскости не нарушают, — иначе
     * один кусок мог бы запереть вершину другого.
     *
     * Остов —
     * кратчайший по расстоянию между площадками, и короткие рёбра идут
     * раньше: короткая дорожка задаёт обход площадок так, как они стоят.
     *
     * @param array<int, array<int, true>> $layer
     * @param array<int, Point2D> $positions где стоят площадки
     *
     * @return array{list<array<int, list<int>>>, list<array{int, int}>, array<string, true>} укладки-кандидаты, порядок, вспомогательные рёбра
     *
     * @throws Exception
     */
    private function getPlan(array $layer, array $positions): array
    {
        $graph = array_filter($layer, static fn (array $neighbours): bool => $neighbours !== []);
        $length = static fn (int $a, int $b): float => hypot(
            $positions[$a]->x - $positions[$b]->x,
            $positions[$a]->y - $positions[$b]->y,
        );
        $extra = [];
        $components = $this->getComponents($graph);
        $joined = array_shift($components) ?? [];

        foreach ($components as $component) {
            $best = null;

            foreach ($joined as $a) {
                foreach ($component as $b) {
                    if ($best === null || $length($a, $b) < $length(...$best)) {
                        $best = [$a, $b];
                    }
                }
            }

            [$a, $b] = $best ?? [$joined[0], $component[0]];
            $graph[$a][$b] = true;
            $graph[$b][$a] = true;
            $extra[min($a, $b).'-'.max($a, $b)] = true;
            array_push($joined, ...$component);
        }

        ksort($graph);
        $rotations = [];

        // Укладок у слоя бывает много, и неудобная для площадок заставляет
        // дорожки огибать чужие площадки. Перебираются несколько — разные
        // выборы среза и каждая со своим зеркалом; повторы отбрасываются.
        for ($seed = 0; $seed < self::CANDIDATES; $seed++) {
            $slice = new SliceAggregate($seed === 0 ? new ZeroSlice() : new SeededSlice($seed));
            // Кусок один: вспомогательные рёбра уже всё связали.
            $rotation = $this->planar->connectionsToEmbeddings($graph, $slice)[0]->rotation;

            foreach ([$rotation, array_map(array_reverse(...), $rotation)] as $candidate) {
                $rotations[serialize($candidate)] = $candidate;
            }
        }

        $edges = [];

        foreach ($graph as $a => $neighbours) {
            foreach (array_keys($neighbours) as $b) {
                if ($a < $b) {
                    $edges[] = [$a, $b];
                }
            }
        }

        usort($edges, static fn (array $x, array $y): int => [$length(...$x), $x] <=> [$length(...$y), $y]);

        // Остов по Краскалу: сначала он, потом остальные, короткие раньше.
        $parent = [];
        $tree = [];
        $rest = [];

        foreach ($edges as [$a, $b]) {
            $rootA = self::findRoot($parent, $a);
            $rootB = self::findRoot($parent, $b);

            if ($rootA !== $rootB) {
                $parent[$rootA] = $rootB;
                $tree[] = [$a, $b];
            } else {
                $rest[] = [$a, $b];
            }
        }

        return [array_values($rotations), [...$tree, ...$rest], $extra];
    }

    /**
     * Корень вершины в лесу Краскала.
     *
     * @param array<int, int> $parent
     */
    private static function findRoot(array $parent, int $vertex): int
    {
        while (isset($parent[$vertex]) && $parent[$vertex] !== $vertex) {
            $vertex = $parent[$vertex];
        }

        return $vertex;
    }

    /**
     * @param array<int, array<int, true>> $graph
     *
     * @return list<list<int>>
     */
    private function getComponents(array $graph): array
    {
        $components = [];
        $seen = [];

        foreach (array_keys($graph) as $start) {
            if (isset($seen[$start])) {
                continue;
            }

            $component = [];
            $stack = [$start];
            $seen[$start] = true;

            while ($stack !== []) {
                $vertex = array_pop($stack);
                $component[] = $vertex;

                foreach (array_keys($graph[$vertex]) as $neighbour) {
                    if (! isset($seen[$neighbour])) {
                        $seen[$neighbour] = true;
                        $stack[] = $neighbour;
                    }
                }
            }

            $components[] = $component;
        }

        return $components;
    }

    /**
     * @param list<array<string, list<Point2D>>> $upper
     */
    private function toDrawing(RoutingGrid $grid, array $upper): LayeredDrawing
    {
        return new LayeredDrawing($grid->vertexes, $grid->pads, [$grid->first, ...$upper]);
    }
}
