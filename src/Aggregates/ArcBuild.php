<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Aggregates;

use EugeneErg\Graphs\ValueObjects\Arc;
use EugeneErg\Graphs\ValueObjects\Edge;
use EugeneErg\Graphs\ValueObjects\SubGraph;
use EugeneErg\Graphs\ValueObjects\Trouble;

/**
 * Состояние раскладки граней по дугам (`ArcService::createArcs`): что уже
 * уложено, что отложено и какие куски ещё ждут разбора.
 *
 * Отложенное поле («беда», `Trouble`) — поле, которое пока не на что
 * повесить: оно ляжет, когда соседи замкнут вокруг него границу.
 */
final class ArcBuild
{
    /** @var Arc[] уложенные дуги, по порядку укладки */
    public array $arcs = [];

    /** @var array<int, array<int, Trouble>> отложенные поля: от вершины => до вершины => поле */
    public array $troubles = [];

    /** @var array<int, Trouble> внутренняя вершина отложенного поля => поле */
    public array $troubleVertexes = [];

    /** @var SubGraph[] куски, которые ещё предстоит разобрать */
    public array $graphs;

    /**
     * @param Edge[] $edges
     */
    public function __construct(Edge $outerEdge, array $edges)
    {
        $this->graphs = [new SubGraph($outerEdge, $edges)];
    }

    public function nextGraph(): ?SubGraph
    {
        return array_shift($this->graphs);
    }

    /**
     * @param SubGraph[] $graphs
     */
    public function addGraphs(array $graphs): void
    {
        $this->graphs = array_merge($this->graphs, $graphs);
    }

    /**
     * Отложенное поле больше не ждёт: его вершины свободны, запись снята.
     */
    public function forget(Trouble $trouble): void
    {
        unset($this->troubles[$trouble->fromVertex][$trouble->toVertex]);

        if (($this->troubles[$trouble->fromVertex] ?? null) === []) {
            unset($this->troubles[$trouble->fromVertex]);
        }
    }

    /**
     * Внутренние вершины пути (без концов) отходят к отложенному полю.
     *
     * @param int[] $path
     */
    public function claimInner(array $path, Trouble $trouble): void
    {
        for ($i = 1; $i < count($path) - 1; $i++) {
            $this->troubleVertexes[$path[$i]] = $trouble;
        }
    }

    /**
     * Внутренние вершины пути (без концов) больше ничьи.
     *
     * @param int[] $path
     */
    public function releaseInner(array $path): void
    {
        for ($i = 1; $i < count($path) - 1; $i++) {
            unset($this->troubleVertexes[$path[$i]]);
        }
    }
}
