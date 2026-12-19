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

    public function __construct(
        private LayerService $layers,
        private OrthogonalLayoutService $orthogonal,
        private PlanarService $planar,
        private EmbeddingService $embedding,
        private ShortestRoutingService $shortest,
        private TopologicalRoutingService $topology,
        private SketchGeometryService $sketchGeometry,
        private LayeredSvgService $svg,
    ) {
    }

    /**
     * @param array<int, array<int, true>> $connections
     *
     * @throws Exception
     */
    public function connectionsToDrawing(
        array $connections,
        SliceAggregate $slice,
        LayerRouting $routing = LayerRouting::Exact,
    ): LayeredDrawing {
        $layers = $this->layers->split($connections);
        $base = $this->orthogonal->connectionsToDrawing($layers[0], $slice);
        $upper = array_slice($layers, 1);

        if ($routing === LayerRouting::Short) {
            $grid = new RoutingGrid($base, self::SCALE);

            return $this->toDrawing($grid, $this->shortest->route($grid, $upper));
        }

        return $this->routeExact($base, $upper);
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
    ): string {
        return $this->svg->render($this->connectionsToDrawing($connections, $slice, $routing));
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
    private function routeExact(OrthogonalDrawing $base, array $upper): LayeredDrawing
    {
        $grid = new RoutingGrid($base, self::SCALE);
        $frame = array_map(floatval(...), $grid->bounds());
        $layouts = [];
        $sketchXs = [];
        $sketchYs = [];

        foreach ($upper as $layer) {
            [$rotation, $order, $extra] = $this->getPlan($layer, $base->vertexes);
            $sketch = new RoutingSketch($grid->pads, $frame);
            $this->topology->route($sketch, $rotation, $order);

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
     * Из укладки и её зеркала берётся та, где порядок рёбер вокруг вершин
     * чаще совпадает с тем, в какую сторону от вершины стоят соседи: иначе
     * дорожкам приходится обматываться вокруг чужих площадок. Остов —
     * кратчайший по расстоянию между площадками, и короткие рёбра идут
     * раньше: короткая дорожка задаёт обход площадок так, как они стоят.
     *
     * @param array<int, array<int, true>> $layer
     * @param array<int, Point2D> $positions где стоят площадки
     *
     * @return array{array<int, list<int>>, list<array{int, int}>, array<string, true>} укладка, порядок, вспомогательные рёбра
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
        $layout = $this->planar->connectionsToCoordinates($graph, new SliceAggregate(new ZeroSlice()));
        $rotation = $this->embedding->fromLayout($layout, $graph)->rotation;
        $mirror = array_map(array_reverse(...), $rotation);

        if ($this->getAgreement($mirror, $positions) > $this->getAgreement($rotation, $positions)) {
            $rotation = $mirror;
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

        return [$rotation, [...$tree, ...$rest], $extra];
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
     * Сколько раз порядок рёбер вокруг вершины совпадает с порядком
     * соседей по углу: следующий по укладке — следующий и по углу.
     *
     * @param array<int, list<int>> $rotation
     * @param array<int, Point2D> $positions
     */
    private function getAgreement(array $rotation, array $positions): int
    {
        $agreement = 0;

        foreach ($rotation as $vertex => $around) {
            $byAngle = $around;
            $center = $positions[$vertex];
            usort($byAngle, static fn (int $a, int $b): int => atan2($positions[$a]->y - $center->y, $positions[$a]->x - $center->x)
                <=> atan2($positions[$b]->y - $center->y, $positions[$b]->x - $center->x));
            $next = [];
            $count = count($byAngle);

            foreach ($byAngle as $index => $neighbour) {
                $next[$neighbour] = $byAngle[($index + 1) % $count];
            }

            foreach ($around as $index => $neighbour) {
                if ($next[$neighbour] === $around[($index + 1) % $count]) {
                    $agreement++;
                }
            }
        }

        return $agreement;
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
