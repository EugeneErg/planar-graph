<?php

declare(strict_types=1);

namespace EugeneErg\Graphs;

use EugeneErg\Graphs\Services\ArcService;
use EugeneErg\Graphs\Services\ArenaGeometry;
use EugeneErg\Graphs\Services\BallCameraService;
use EugeneErg\Graphs\Services\BallGeometryService;
use EugeneErg\Graphs\Services\BallInsideOutAnimationService;
use EugeneErg\Graphs\Services\BallInsideOutService;
use EugeneErg\Graphs\Services\BallMorphService;
use EugeneErg\Graphs\Services\BallSvgService;
use EugeneErg\Graphs\Services\CanvasService;
use EugeneErg\Graphs\Services\ClearanceService;
use EugeneErg\Graphs\Services\CoordinateService;
use EugeneErg\Graphs\Services\EdgeService;
use EugeneErg\Graphs\Services\EvenRelaxation;
use EugeneErg\Graphs\Services\TutteWeightsRelaxation;
use EugeneErg\Graphs\Services\PlanarMorphService;
use EugeneErg\Graphs\Services\EyeFigureService;
use EugeneErg\Graphs\Services\GeometryService;
use EugeneErg\Graphs\Services\LayeredLayoutService;
use EugeneErg\Graphs\Services\LayeredSvgService;
use EugeneErg\Graphs\Services\LayerService;
use EugeneErg\Graphs\Services\ShortestRoutingService;
use EugeneErg\Graphs\Services\TopologicalRoutingService;
use EugeneErg\Graphs\Services\SketchGeometryService;
use EugeneErg\Graphs\Services\TraceStraighteningService;
use EugeneErg\Graphs\Services\EmbeddingService;
use EugeneErg\Graphs\Services\GraphService;
use EugeneErg\Graphs\Services\InsideOutAnimationService;
use EugeneErg\Graphs\Services\InsideOutService;
use EugeneErg\Graphs\Services\InsideOutSvgService;
use EugeneErg\Graphs\Services\IntersectionService;
use EugeneErg\Graphs\Services\MinCostFlowService;
use EugeneErg\Graphs\Services\MinimizerService;
use EugeneErg\Graphs\Services\MotionService;
use EugeneErg\Graphs\Services\OrthogonalCompactionService;
use EugeneErg\Graphs\Services\OrthogonalLayoutService;
use EugeneErg\Graphs\Services\OrthogonalShapeService;
use EugeneErg\Graphs\Services\OrthogonalSvgService;
use EugeneErg\Graphs\Services\PlaceService;
use EugeneErg\Graphs\Services\PlanarAnimationService;
use EugeneErg\Graphs\Services\PlanarService;
use EugeneErg\Graphs\Services\RelaxationInterface;
use EugeneErg\Graphs\Services\ScriptService;
use EugeneErg\Graphs\Services\StoryService;
use EugeneErg\Graphs\Services\SvgService;
use EugeneErg\Graphs\Services\TreeService;
use EugeneErg\Graphs\Services\VertexService;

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
            new ArcService(),
            $this->coordinate(),
            $relaxation ?? $this->relaxation(),
            $this->geometry(),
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
     * Анимированная картинка: то же построение плюс рассказ и SVG.
     *
     * @param RelaxationInterface|null $relaxation см. `create()`
     */
    public function animation(?RelaxationInterface $relaxation = null): PlanarAnimationService
    {
        return new PlanarAnimationService($this->create($relaxation), $this->story(), $this->svg());
    }

    /**
     * Выворачивание через выбранное поле: от связей до картинки.
     */
    public function insideOut(?RelaxationInterface $relaxation = null): InsideOutAnimationService
    {
        return new InsideOutAnimationService($this->insideOutFrames($relaxation), new InsideOutSvgService($this->geometry()));
    }

    /**
     * Кадры выворачивания. Плоский переход по весам Татта работает, только
     * если расслабление — подбор весов: ему нужны звёзды граней; с другим
     * расслаблением выворачивание смешивает укладки по-старому.
     */
    public function insideOutFrames(?RelaxationInterface $relaxation = null): InsideOutService
    {
        $relaxation ??= $this->relaxation();

        return new InsideOutService(
            $this->create($relaxation),
            $this->geometry(),
            relaxation: $relaxation instanceof TutteWeightsRelaxation ? $relaxation : null,
            morph: new PlanarMorphService(),
            motion: $this->motion(),
        );
    }

    /**
     * Выворачивание через шар: рисунок обтягивает шар и сходит с него
     * с другим внешним полем. Пересечений нет ни в одном кадре.
     *
     * @param float $accuracy ровность рисунка на шаре: 1e-7 — ровнее всего, 1e-5 — быстрее
     */
    public function ballInsideOut(?RelaxationInterface $relaxation = null, float $accuracy = 1e-7): BallInsideOutAnimationService
    {
        return new BallInsideOutAnimationService($this->ballInsideOutFrames($relaxation, $accuracy), new BallSvgService());
    }

    /**
     * Кадры выворачивания через шар: места вершин на шаре и его размер.
     */
    public function ballInsideOutFrames(?RelaxationInterface $relaxation = null, float $accuracy = 1e-7): BallInsideOutService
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
    public function orthogonal(?RelaxationInterface $relaxation = null): OrthogonalLayoutService
    {
        return new OrthogonalLayoutService(
            $this->create($relaxation),
            $this->geometry(),
            new EmbeddingService($this->geometry()),
            new OrthogonalShapeService(new MinCostFlowService()),
            new OrthogonalCompactionService(),
            new OrthogonalSvgService(),
        );
    }

    /**
     * Рисунок по слоям, как плата: для непланарных графов.
     *
     * @param RelaxationInterface|null $relaxation см. `create()`
     */
    public function layered(?RelaxationInterface $relaxation = null): LayeredLayoutService
    {
        return new LayeredLayoutService(
            $this->layers(),
            $this->orthogonal($relaxation),
            $this->create($relaxation),
            new EmbeddingService($this->geometry()),
            new ShortestRoutingService(),
            new TopologicalRoutingService(),
            new SketchGeometryService(new OrthogonalCompactionService()),
            new TraceStraighteningService(),
            new LayeredSvgService(),
        );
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
        return new CoordinateService($this->geometry(), $this->clearance());
    }

    /**
     * Расслабление по умолчанию — подбор весов Татта и доводка выравниванием
     * просветов. Без доводки (`$polish = false`) — в два-три раза быстрее,
     * но изредка чуть хуже. Другое подставляется в `PlanarService` через
     * `RelaxationInterface`.
     */
    public function relaxation(float $accuracy = 0.01, bool $polish = true): RelaxationInterface
    {
        return new TutteWeightsRelaxation(
            $this->geometry(),
            $this->motion(),
            $polish ? $this->evenRelaxation($accuracy) : null,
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
