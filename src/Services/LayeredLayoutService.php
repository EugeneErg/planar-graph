<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\Aggregates\RoutingSketch;
use EugeneErg\Graphs\Aggregates\SliceAggregate;
use EugeneErg\Graphs\ValueObjects\Orthogonal\LayeredDrawing;
use EugeneErg\Graphs\ValueObjects\Orthogonal\LayerRouting;
use EugeneErg\Graphs\ValueObjects\Orthogonal\OrthogonalDrawing;
use EugeneErg\Graphs\ValueObjects\Orthogonal\PadSize;
use EugeneErg\Graphs\ValueObjects\Orthogonal\RoutingGrid;
use EugeneErg\Graphs\ValueObjects\Point2D;
use EugeneErg\Graphs\ValueObjects\ZeroSlice;
use Exception;
use InvalidArgumentException;

/**
 * Рисунок графа по слоям, как плата: непланарный граф раскладывается по
 * плоским слоям (`LayerService`), первый рисуется ортогонально
 * (`OrthogonalLayoutService`), остальные прокладываются дорожками по той же
 * сетке между теми же площадками — способом, который выбрал пользователь
 * (`LayerRouting`).
 *
 * Места вершин можно задать самому, тогда дорожками прокладываются все слои.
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
        private ShortestRoutingService $shortest,
        private TopologicalRoutingService $topology,
        private FreeRoutingService $free,
        private SketchGeometryService $sketchGeometry,
        private TraceStraighteningService $straightening,
        private PadSizeService $padSize,
        private LayeredSvgService $svg,
    ) {
    }

    /**
     * @param array<int, array<int, true>> $connections
     * @param array<int, Point2D>|null $places места всех вершин, ось y вверх,
     *     масштаб любой. Тогда площадки стоят в том же порядке по обеим
     *     осям, а промежутки между ними раздвигаются, где дорожкам тесно.
     *     null — места выбирает первый слой
     * @param float|null $pitch шаг дорожек в единицах `$places`. С ним
     *     площадки стоят точно на своих местах, ничего не раздвигается,
     *     и рисунок выходит в тех же единицах: площадка — квадрат в два
     *     шага, оси дорожек — не ближе шага. Кому не хватило места, уходит
     *     в следующий слой, поэтому способ — только `LayerRouting::Short`.
     *     Все места должны попадать на сетку с этим шагом
     * @param float $layerPrice для `Exact`: сколько длины должен сберечь
     *     лишний слой, в долях суммы расстояний между соединёнными
     *     площадками. INF — слоёв не больше, чем при разборе; чем меньше
     *     число, тем охотнее добавляются слои и тем короче дорожки
     * @param array<int, PadSize> $sizes наименьшие размеры площадок в шагах
     *     дорожек. Рисунок под них раздвигается, поэтому с `$pitch`, где
     *     ничего двигать нельзя, размеры не задаются
     *
     * @throws Exception
     */
    public function connectionsToDrawing(
        array $connections,
        SliceAggregate $slice,
        LayerRouting $routing = LayerRouting::Exact,
        ?array $places = null,
        ?float $pitch = null,
        float $layerPrice = INF,
        array $sizes = [],
    ): LayeredDrawing {
        $drawing = $this->draw($connections, $slice, $routing, $places, $pitch, $layerPrice, $sizes);

        if ($places === null || $places === [] || $pitch === null) {
            return $drawing;
        }

        // Рисунок собран в шагах от угла — возвращается в единицы мест.
        $corner = $this->getCorner($places);
        $back = static fn (Point2D $point): Point2D => new Point2D($corner->x + $point->x * $pitch, $corner->y + $point->y * $pitch);

        return new LayeredDrawing(
            array_map($back, $drawing->vertexes),
            array_map(static fn (array $pad): array => [$back($pad[0]), $back($pad[1])], $drawing->pads),
            array_map(static fn (array $layer): array => array_map(
                static fn (array $trace): array => array_map($back, $trace),
                $layer,
            ), $drawing->layers),
        );
    }

    /**
     * Рисунок в шагах сетки, площадки — нужного размера.
     *
     * @param array<int, array<int, true>> $connections
     * @param array<int, Point2D>|null $places
     * @param array<int, PadSize> $sizes
     *
     * @throws Exception
     */
    private function draw(
        array $connections,
        SliceAggregate $slice,
        LayerRouting $routing,
        ?array $places,
        ?float $pitch,
        float $layerPrice,
        array $sizes,
    ): LayeredDrawing {
        if ($sizes !== [] && ($pitch !== null || array_diff_key($sizes, $connections) !== [])) {
            throw new InvalidArgumentException(
                'Размеры задаются только вершинам графа и без шага дорожек: под размеры рисунок раздвигается,'
                .' а с шагом площадки стоят на месте.',
            );
        }

        $drawing = $this->route($connections, $slice, $routing, $places, $pitch, $layerPrice);

        return $sizes === [] ? $drawing : $this->padSize->fit($drawing, $sizes);
    }

    /**
     * @param array<int, array<int, true>> $connections
     * @param array<int, Point2D>|null $places
     *
     * @throws Exception
     */
    private function route(
        array $connections,
        SliceAggregate $slice,
        LayerRouting $routing,
        ?array $places,
        ?float $pitch,
        float $layerPrice,
    ): LayeredDrawing {
        if ($pitch !== null && ($places === null || $routing !== LayerRouting::Short || ! ($pitch > 0))) {
            throw new InvalidArgumentException(
                'Шаг дорожек — положительное число, и он нужен только вместе с местами и способом LayerRouting::Short:'
                .' когда места не сдвинуть, дорожкам может понадобиться лишний слой.',
            );
        }

        if (! ($layerPrice >= 0) || ($layerPrice < INF && $routing === LayerRouting::Short)) {
            throw new InvalidArgumentException(
                'Цена слоя — неотрицательное число, и она нужна только способу LayerRouting::Exact:'
                .' «коротко» добавляет слои сам, когда не хватает места.',
            );
        }

        $layers = $this->layers->split($connections);

        if ($places !== null) {
            $this->assertPlaces($connections, $places);
            $base = new OrthogonalDrawing($pitch === null ? $this->spread($places) : $this->toSteps($places, $pitch), [], 0);

            return $this->drawAt($base, $layers, $routing, $layerPrice);
        }

        $base = $this->orthogonal->connectionsToDrawing($layers[0], $slice);
        $upper = array_slice($layers, 1);

        if ($routing === LayerRouting::Short) {
            $grid = new RoutingGrid($base, self::SCALE);

            return $this->straightening->straighten($this->toDrawing($grid, $this->shortest->route($grid, $upper)));
        }

        return $this->straightening->straighten($this->routeExact($base, self::SCALE, $upper, $layerPrice));
    }

    /**
     * @param array<int, array<int, true>> $connections
     * @param array<int, Point2D>|null $places
     * @param array<int, PadSize> $sizes
     *
     * @throws Exception
     */
    public function connectionsToSvg(
        array $connections,
        SliceAggregate $slice,
        LayerRouting $routing = LayerRouting::Exact,
        ?array $places = null,
        ?float $pitch = null,
        float $layerPrice = INF,
        array $sizes = [],
    ): string {
        return $this->svg->render($this->draw($connections, $slice, $routing, $places, $pitch, $layerPrice, $sizes));
    }

    /**
     * Площадки стоят на заданных местах, и первый слой ничем не лучше
     * остальных: его дорожки ищутся так же, между теми же площадками.
     *
     * @param list<array<int, array<int, true>>> $layers
     *
     * @throws Exception
     */
    private function drawAt(OrthogonalDrawing $base, array $layers, LayerRouting $routing, float $layerPrice): LayeredDrawing
    {
        if ($routing === LayerRouting::Short) {
            $grid = new RoutingGrid($base, 1);
            $drawing = $this->toDrawing($grid, $this->shortest->route($grid, $layers));
        } else {
            $drawing = $this->routeExact($base, 1, $layers, $layerPrice);
        }

        // Своего ортогонального слоя здесь нет, и спереди он пуст.
        $traced = count($drawing->layers) > 1 ? array_slice($drawing->layers, 1) : $drawing->layers;

        return $this->straightening->straighten(new LayeredDrawing($drawing->vertexes, $drawing->pads, $traced), 0);
    }

    /**
     * @param array<int, array<int, true>> $connections
     * @param array<int, Point2D> $places
     */
    private function assertPlaces(array $connections, array $places): void
    {
        if (array_diff_key($connections, $places) !== [] || array_diff_key($places, $connections) !== []) {
            throw new InvalidArgumentException('Места нужны всем вершинам графа и только им.');
        }

        if ($this->getClosest($places)[0] <= 0) {
            throw new InvalidArgumentException('Две вершины стоят на одном месте.');
        }
    }

    /**
     * Самая близкая пара: расстояние по большей из осей и сами вершины.
     *
     * @param array<int, Point2D> $places
     *
     * @return array{float, int, int}
     */
    private function getClosest(array $places): array
    {
        $result = [INF, 0, 0];

        foreach ($places as $a => $first) {
            foreach ($places as $b => $second) {
                if ($a < $b) {
                    $result = min($result, [max(abs($first->x - $second->x), abs($first->y - $second->y)), $a, $b]);
                }
            }
        }

        return $result;
    }

    /**
     * Заданные места — на целую сетку: ближайшие площадки расходятся
     * настолько, чтобы не касаться, вершины с одной координатой остаются
     * на одной линии.
     *
     * @param array<int, Point2D> $places
     *
     * @return array<int, Point2D>
     */
    private function spread(array $places): array
    {
        [$closest] = $this->getClosest($places);
        // Округление сдвигает каждую не больше чем на половину клетки.
        $scale = is_infinite($closest) ? 1.0 : (self::SCALE + 1) / $closest;
        ksort($places);

        return array_map(
            static fn (Point2D $place): Point2D => new Point2D(round($place->x * $scale), round($place->y * $scale)),
            $places,
        );
    }

    /**
     * Те же места в шагах от угла. Сдвигать их нельзя, поэтому место мимо
     * сетки или площадки вплотную — ошибка, а не повод подвинуть.
     *
     * @param array<int, Point2D> $places
     *
     * @return array<int, Point2D>
     */
    private function toSteps(array $places, float $pitch): array
    {
        ksort($places);
        $corner = $this->getCorner($places);
        $result = [];

        foreach ($places as $vertex => $place) {
            [$x, $y] = [($place->x - $corner->x) / $pitch, ($place->y - $corner->y) / $pitch];
            $result[$vertex] = new Point2D(round($x), round($y));

            if (max(abs($x - $result[$vertex]->x), abs($y - $result[$vertex]->y)) > 1e-6) {
                throw new InvalidArgumentException(sprintf(
                    'Вершина %d стоит мимо сетки с шагом %s. Ближайшее место на сетке — (%s; %s).',
                    $vertex,
                    $pitch,
                    round($corner->x + $result[$vertex]->x * $pitch, 6),
                    round($corner->y + $result[$vertex]->y * $pitch, 6),
                ));
            }
        }

        [$closest, $a, $b] = $this->getClosest($result);

        // Площадка — шаг в каждую сторону, и шаг между площадками.
        if ($closest < 3) {
            throw new InvalidArgumentException(sprintf(
                'Площадки %d и %d стоят слишком близко: между ними должно быть не меньше трёх шагов по одной из осей.',
                $a,
                $b,
            ));
        }

        return $result;
    }

    /**
     * @param array<int, Point2D> $places
     */
    private function getCorner(array $places): Point2D
    {
        return new Point2D(
            min([INF, ...array_map(static fn (Point2D $place): float => $place->x, array_values($places))]),
            min([INF, ...array_map(static fn (Point2D $place): float => $place->y, array_values($places))]),
        );
    }

    /**
     * Каждый верхний слой — по своей укладке: сначала топологический
     * эскиз (`TopologicalRoutingService`) — с какой стороны каких площадок
     * идёт каждая дорожка, — потом геометрия по нему
     * (`SketchGeometryService`). Между ними дорожки перекладываются без
     * оглядки на укладку (`FreeRoutingService`). Каждый слой раздвигает линии сетки
     * по-своему; общие линии стоят так, чтобы хватило всем, и каждый слой
     * растягивается до них — равномерно внутри промежутков, поэтому порядок
     * и прямые углы не меняются ни у одного слоя.
     *
     * @param list<array<int, array<int, true>>> $upper
     *
     * @throws Exception
     */
    private function routeExact(OrthogonalDrawing $base, int $scale, array $upper, float $layerPrice): LayeredDrawing
    {
        $grid = new RoutingGrid($base, $scale);
        $frame = array_map(floatval(...), $grid->bounds());
        $sketches = [];

        foreach ($upper as $layer) {
            if (array_filter($layer) === []) {
                continue;
            }

            [$rotation, $edges, $extra] = $this->getPlan($layer, $base->vertexes);
            $sketch = new RoutingSketch($grid->pads, $frame);
            $mirrored = new RoutingSketch($grid->pads, $frame);
            $this->topology->route($sketch, $rotation, $edges, false);
            $this->topology->route($mirrored, $rotation, $edges, true);

            // У самой большой ветви слоя два положения — берётся то, при
            // котором дорожки короче.
            if ($mirrored->length() < $sketch->length()) {
                $sketch = $mirrored;
            }

            // Связки между кусками слоя нужны были только как стены.
            foreach ($extra as [$a, $b]) {
                $sketch->removeTrace($a.':'.$b);
            }

            $sketches[] = $sketch;
        }

        if ($sketches === []) {
            return $this->toDrawing($grid, []);
        }

        $sketches = $this->free->shorten($sketches, new RoutingSketch($grid->pads, $frame), $layerPrice);
        $sketchXs = $sketches[0]->xs;
        $sketchYs = $sketches[0]->ys;
        $layouts = array_map($this->sketchGeometry->layout(...), $sketches);

        // Линии сетки у всех слоёв общие; промежуток между соседними — самый
        // широкий из нужных слоям, и первому слою тоже.
        $globalXs = $this->getGlobalLines($sketchXs, array_column($layouts, 0));
        $globalYs = $this->getGlobalLines($sketchYs, array_column($layouts, 1));
        $first = fn (Point2D $point): Point2D => new Point2D(
            $this->map($point->x, $sketchXs, $globalXs),
            $this->map($point->y, $sketchYs, $globalYs),
        );
        $routed = [];

        foreach ($layouts as [$xs, $ys, $traces]) {
            $layer = [];

            foreach ($traces as $key => $points) {
                [$a, $b] = array_map(intval(...), explode(':', $key));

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
     * Укладка слоя и его рёбра, короткие раньше.
     *
     * Несвязный слой сначала связывается вспомогательными рёбрами между
     * ближайшими вершинами кусков — мосты плоскости не нарушают, — иначе
     * один кусок мог бы запереть вершину другого.
     *
     * @param array<int, array<int, true>> $layer
     * @param array<int, Point2D> $positions где стоят площадки
     *
     * @return array{array<int, list<int>>, list<array{int, int}>, list<array{int, int}>} укладка, рёбра, вспомогательные рёбра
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
            $extra[] = [min($a, $b), max($a, $b)];
            array_push($joined, ...$component);
        }

        ksort($graph);
        // Кусок один: вспомогательные рёбра уже всё связали.
        $rotation = $this->planar->connectionsToEmbeddings($graph, new SliceAggregate(new ZeroSlice()))[0]->rotation;
        $edges = [];

        foreach ($graph as $a => $neighbours) {
            foreach (array_keys($neighbours) as $b) {
                if ($a < $b) {
                    $edges[] = [$a, $b];
                }
            }
        }

        usort($edges, static fn (array $x, array $y): int => [$length(...$x), $x] <=> [$length(...$y), $y]);

        return [$rotation, $edges, $extra];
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
