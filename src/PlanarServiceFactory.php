<?php

declare(strict_types=1);

namespace EugeneErg\Graphs;

use EugeneErg\Graphs\Services\BlockDiagramService;
use EugeneErg\Graphs\Services\ArenaGeometry;
use EugeneErg\Graphs\Services\BallCameraService;
use EugeneErg\Graphs\Services\BallGeometryService;
use EugeneErg\Graphs\Services\BallInsideOutAnimationService;
use EugeneErg\Graphs\Services\BallInsideOutService;
use EugeneErg\Graphs\Services\BallMorphService;
use EugeneErg\Graphs\Services\BallSvgService;
use EugeneErg\Graphs\Services\CanvasService;
use EugeneErg\Graphs\Services\ClearanceService;
use EugeneErg\Graphs\Services\CompactLayoutService;
use EugeneErg\Graphs\Services\CoordinateService;
use EugeneErg\Graphs\Services\CrossingService;
use EugeneErg\Graphs\Services\EdgeService;
use EugeneErg\Graphs\Services\EmbeddingService;
use EugeneErg\Graphs\Services\EvenRelaxation;
use EugeneErg\Graphs\Services\EyeFigureService;
use EugeneErg\Graphs\Services\FieldOrderService;
use EugeneErg\Graphs\Services\FlowDiagramService;
use EugeneErg\Graphs\Services\FlowOrderService;
use EugeneErg\Graphs\Services\FlowRowService;
use EugeneErg\Graphs\Services\FramedPlaceService;
use EugeneErg\Graphs\Services\FrameService;
use EugeneErg\Graphs\Services\FreeRoutingService;
use EugeneErg\Graphs\Services\GeometryService;
use EugeneErg\Graphs\Services\GraphService;
use EugeneErg\Graphs\Services\HarnessGeometryService;
use EugeneErg\Graphs\Services\HarnessLayoutService;
use EugeneErg\Graphs\Services\HarnessNetworkService;
use EugeneErg\Graphs\Services\HarnessPlaceService;
use EugeneErg\Graphs\Services\HarnessSvgService;
use EugeneErg\Graphs\Services\HarnessTopologyService;
use EugeneErg\Graphs\Services\HubPlaceService;
use EugeneErg\Graphs\Services\IntersectionService;
use EugeneErg\Graphs\Services\LayeredLayoutService;
use EugeneErg\Graphs\Services\LayeredSvgService;
use EugeneErg\Graphs\Services\LayeredPatchService;
use EugeneErg\Graphs\Services\LayerService;
use EugeneErg\Graphs\Services\SheetPathService;
use EugeneErg\Graphs\Services\MinCostFlowService;
use EugeneErg\Graphs\Services\MinimizerService;
use EugeneErg\Graphs\Services\MotionService;
use EugeneErg\Graphs\Services\ObstructionService;
use EugeneErg\Graphs\Services\OrthogonalCompactionService;
use EugeneErg\Graphs\Services\OrthogonalLayoutService;
use EugeneErg\Graphs\Services\OrthogonalShapeService;
use EugeneErg\Graphs\Services\OrthogonalSvgService;
use EugeneErg\Graphs\Services\PadSizeService;
use EugeneErg\Graphs\Services\PlaceService;
use EugeneErg\Graphs\Services\PlanarAnimationService;
use EugeneErg\Graphs\Services\PlanarService;
use EugeneErg\Graphs\Services\RelaxationInterface;
use EugeneErg\Graphs\Services\ScriptService;
use EugeneErg\Graphs\Services\ShortestRoutingService;
use EugeneErg\Graphs\Services\ShiftService;
use EugeneErg\Graphs\Services\SketchGeometryService;
use EugeneErg\Graphs\Services\SketchPathService;
use EugeneErg\Graphs\Services\StoryService;
use EugeneErg\Graphs\Services\SvgService;
use EugeneErg\Graphs\Services\TightenService;
use EugeneErg\Graphs\Services\TopologicalRoutingService;
use EugeneErg\Graphs\Services\TraceStraighteningService;
use EugeneErg\Graphs\Services\TreeService;
use EugeneErg\Graphs\Services\TriangulationService;
use EugeneErg\Graphs\Services\TutteBaseService;
use EugeneErg\Graphs\Services\TutteWeightsRelaxation;
use EugeneErg\Graphs\Services\VertexService;
use EugeneErg\Graphs\Services\WireOrderService;

/**
 * Единственное место, где сервисы собираются вместе.
 *
 * Сами сервисы зависимостей не создают: всё, что им нужно, приходит
 * в конструктор. Поэтому любую часть можно подменить, а кто от кого
 * зависит, видно здесь целиком. Сервисы без состояния, так что каждый
 * метод просто собирает свежий экземпляр.
 */
final class PlanarServiceFactory
{
    /**
     * @param RelaxationInterface|null $relaxation своё расслабление вместо
     *                                             выравнивания просветов
     */
    public function create(?RelaxationInterface $relaxation = null): PlanarService
    {
        $canvas = $this->canvas();
        $graph = $this->graph($canvas);
        $edge = $this->edge($canvas, $graph);

        return new PlanarService(
            $graph,
            new TreeService($canvas, $graph),
            $edge,
            new VertexService($graph, $edge),
            new FieldOrderService(),
            $this->coordinate(),
            $relaxation ?? $this->relaxation(),
            $this->geometry(),
            new EmbeddingService(),
        );
    }

    /**
     * Разбор графа по плоским слоям.
     */
    public function layers(): LayerService
    {
        return new LayerService($this->create());
    }

    /**
     * Почему граф не плоский: K5 или K3,3 внутри него.
     */
    public function obstruction(): ObstructionService
    {
        return new ObstructionService($this->create());
    }

    /**
     * Непланарный граф на одной плоскости с пересечениями.
     */
    public function crossing(): CrossingService
    {
        return new CrossingService($this->layers(), $this->create(), new EmbeddingService());
    }

    /**
     * Анимированная картинка: то же построение плюс рассказ и SVG.
     *
     * @param RelaxationInterface|null $relaxation см. `create()`
     */
    public function animation(?RelaxationInterface $relaxation = null): PlanarAnimationService
    {
        return new PlanarAnimationService($this->create($relaxation), $this->story(), $this->svg());
    }

    /**
     * Выворачивание через выбранное поле: рисунок обтягивает шар и сходит
     * с него с этим полем снаружи. Пересечений нет ни в одном кадре.
     *
     * @param float $accuracy ровность рисунка на шаре: 1e-7 — ровнее всего, 1e-5 — быстрее
     */
    public function insideOut(?RelaxationInterface $relaxation = null, float $accuracy = 1e-7): BallInsideOutAnimationService
    {
        return new BallInsideOutAnimationService($this->insideOutFrames($relaxation, $accuracy), new BallSvgService());
    }

    /**
     * Кадры выворачивания: места вершин на шаре и его размер.
     */
    public function insideOutFrames(?RelaxationInterface $relaxation = null, float $accuracy = 1e-7): BallInsideOutService
    {
        $relaxation ??= $this->relaxation();
        $minimizer = new MinimizerService();

        return new BallInsideOutService(
            $this->create($relaxation),
            $relaxation,
            new EyeFigureService($minimizer, $accuracy),
            new BallMorphService($minimizer),
            new BallCameraService(),
            new BallGeometryService(),
        );
    }

    /**
     * Ортогональный рисунок: целая сетка, рёбра под прямыми углами,
     * наименьшее число изломов при данной укладке.
     */
    public function orthogonal(): OrthogonalLayoutService
    {
        return new OrthogonalLayoutService(
            $this->create(),
            new EmbeddingService(),
            new OrthogonalShapeService(new MinCostFlowService()),
            new OrthogonalCompactionService(),
            new OrthogonalSvgService(),
        );
    }

    /**
     * Рисунок по слоям, как плата: для непланарных графов.
     */
    public function layered(): LayeredLayoutService
    {
        $paths = new SketchPathService();

        return new LayeredLayoutService(
            $this->layers(),
            $this->orthogonal(),
            $this->create(),
            new ShortestRoutingService(),
            new TopologicalRoutingService($this->graph(), new TreeService($this->canvas(), $this->graph()), $paths),
            new FreeRoutingService($paths),
            new SketchGeometryService(new OrthogonalCompactionService()),
            new TraceStraighteningService(),
            new PadSizeService(),
            new LayeredSvgService(),
        );
    }

    /**
     * Блоки с размерами и линии под прямыми углами, на своих местах тоже.
     */
    public function blockDiagram(): BlockDiagramService
    {
        return new BlockDiagramService(
            $this->crossing(),
            $this->orthogonal(),
            new PadSizeService(),
            new SheetPathService(),
            new TightenService(new MinCostFlowService()),
        );
    }

    /**
     * Блоки с размерами, строками по стрелкам.
     */
    public function flowDiagram(): FlowDiagramService
    {
        $flow = new MinCostFlowService();

        return new FlowDiagramService(new FlowOrderService($flow), new FlowRowService(), new TightenService($flow));
    }

    /**
     * Правка готовой платы: перекладывается только задетое.
     */
    public function layeredPatch(): LayeredPatchService
    {
        return new LayeredPatchService(new SheetPathService(), new PadSizeService());
    }

    /**
     * Рисунок жгутом: рёбра — провода в общих трассах.
     *
     * @param float $tolerance см. `relaxation()`
     */
    public function harness(float $tolerance = 0.001): HarnessLayoutService
    {
        return new HarnessLayoutService(
            $this->create(),
            $this->crossing(),
            new HarnessTopologyService(),
            $this->harnessPlace(),
            new EmbeddingService(),
            $this->framedPlace($tolerance),
            new HarnessGeometryService($this->geometry(), new WireOrderService()),
            new HarnessSvgService(),
        );
    }

    /**
     * Прямые рёбра без окружности: край любой, рёбра короткие.
     *
     * @param float $tolerance см. `relaxation()`
     */
    public function compact(float $tolerance = 0.001): CompactLayoutService
    {
        return new CompactLayoutService($this->create(), $this->crossing(), $this->framedPlace($tolerance), $this->clearance());
    }

    private function framedPlace(float $tolerance): FramedPlaceService
    {
        return new FramedPlaceService(
            new FrameService(),
            $this->coordinate(),
            new TutteWeightsRelaxation($this->geometry(), $this->motion(), $this->tutteBase(), tolerance: $tolerance),
        );
    }

    private function harnessPlace(): HarnessPlaceService
    {
        return new HarnessPlaceService(
            new HarnessNetworkService(new TriangulationService(), $this->geometry()),
            new HubPlaceService(
                new MinimizerService(),
                $this->geometry(),
                new HarnessGeometryService($this->geometry(), new WireOrderService()),
            ),
            $this->geometry(),
        );
    }

    public function tutteBase(): TutteBaseService
    {
        return new TutteBaseService(new ShiftService());
    }

    public function canvas(): CanvasService
    {
        return new CanvasService();
    }

    public function graph(?CanvasService $canvas = null): GraphService
    {
        return new GraphService($canvas ?? $this->canvas());
    }

    public function intersection(?CanvasService $canvas = null): IntersectionService
    {
        return new IntersectionService($canvas ?? $this->canvas());
    }

    public function edge(?CanvasService $canvas = null, ?GraphService $graph = null): EdgeService
    {
        $canvas ??= $this->canvas();

        return new EdgeService($canvas, $this->intersection($canvas), $graph ?? $this->graph($canvas));
    }

    public function geometry(): GeometryService
    {
        return new GeometryService();
    }

    public function motion(): MotionService
    {
        return new MotionService($this->geometry());
    }

    public function place(): PlaceService
    {
        return new PlaceService();
    }

    public function clearance(): ClearanceService
    {
        return new ClearanceService($this->geometry());
    }

    public function coordinate(): CoordinateService
    {
        return new CoordinateService($this->tutteBase());
    }

    /**
     * Расслабление по умолчанию — подбор весов Татта и доводка выравниванием
     * просветов. Без доводки (`$polish = false`) — в два-три раза быстрее,
     * но изредка чуть хуже. Другое подставляется в `PlanarService` через
     * `RelaxationInterface`.
     *
     * @param float $accuracy точность доводки
     * @param float $tolerance когда заканчивать подбор весов: если рисунок
     *     почти перестал улучшаться. Больше — быстрее и грубее, 0 — до упора
     */
    public function relaxation(float $accuracy = 0.01, bool $polish = true, float $tolerance = 0.001): RelaxationInterface
    {
        return new TutteWeightsRelaxation(
            $this->geometry(),
            $this->motion(),
            $this->tutteBase(),
            $polish ? $this->evenRelaxation($accuracy) : null,
            tolerance: $tolerance,
        );
    }

    /**
     * Прежнее расслабление: только шаги по вершинам, вершины внешнего поля
     * стоят на месте.
     */
    public function evenRelaxation(float $accuracy = 0.01): RelaxationInterface
    {
        return new EvenRelaxation($this->geometry(), $this->motion(), $this->clearance(), $accuracy);
    }

    public function script(): ScriptService
    {
        return new ScriptService($this->motion());
    }

    public function story(int $targetFrames = 2): StoryService
    {
        return new StoryService($this->motion(), $this->script(), $this->place(), $targetFrames);
    }

    public function svg(
        float $vertexRadius = 11.0,
        float $margin = 24.0,
        float $minVertexGap = 3.2,
        float $minEdgeGap = 1.2,
    ): SvgService {
        return new SvgService($this->geometry(), $vertexRadius, $margin, $minVertexGap, $minEdgeGap);
    }

    /**
     * Раскладка нового конвейера. В отличие от остальных, у неё есть
     * состояние, поэтому каждому рендеру — своя.
     */
    public function arenaGeometry(): ArenaGeometry
    {
        return new ArenaGeometry($this->place(), $this->geometry());
    }
}
