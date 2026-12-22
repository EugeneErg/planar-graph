<?php

namespace EugeneErg\Graphs\Services;

use Closure;
use EugeneErg\Graphs\Aggregates\ArcBuild;
use EugeneErg\Graphs\Aggregates\Trace;
use EugeneErg\Graphs\ValueObjects\Arc;
use EugeneErg\Graphs\ValueObjects\Edge;
use EugeneErg\Graphs\ValueObjects\GravityVertexes;
use EugeneErg\Graphs\ValueObjects\Replacement;
use EugeneErg\Graphs\ValueObjects\Solution;
use EugeneErg\Graphs\ValueObjects\SolutionType;
use EugeneErg\Graphs\ValueObjects\StageKind;
use EugeneErg\Graphs\ValueObjects\SubGraph;
use EugeneErg\Graphs\ValueObjects\Trouble;
use EugeneErg\Graphs\ValueObjects\TroubleTree;
use LogicException;

final readonly class ArcService
{
    /**
     * Раскладывает внутренние грани по дугам, начиная от внешней грани.
     *
     * Грань ложится, когда её путь заменяет участок текущей границы куска
     * (`getReplacement`). Если ей не на что лечь — она откладывается
     * («беда», `Trouble`) и ложится потом: либо её поглотит соседняя грань,
     * либо, когда больше ничего не ложится, отложенные укладываются разом.
     *
     * @param Edge[] $edges
     *
     * @return Arc[]
     */
    public function createArcs(array $edges, Edge $outerEdge, ?Trace $trace = null): array
    {
        $state = new ArcBuild($outerEdge, $edges);

        // У точки и отрезка внутренних граней нет: раскладывать нечего.
        while ($edges !== [] && ($graph = $state->nextGraph()) !== null) {
            do {
                $found = 0;
                /** @var Edge[] $nextEdges */
                $nextEdges = [];

                while ($graph->edges !== []) {
                    $edge = array_shift($graph->edges);

                    if ($this->placeEdge($state, $graph, $edge, $trace)) {
                        $found++;
                    } else {
                        $nextEdges[] = $edge;
                    }
                }

                if ($found === 0) {
                    $this->placeStuck($state, $graph, $nextEdges, $trace);
                }

                $graph->edges = array_merge($graph->edges, $nextEdges);
            } while ($found !== 0);
        }

        $trace?->add(
            StageKind::Order,
            sprintf('Порядок полей определён: дуг — %d', count($state->arcs)),
        );

        return $state->arcs;
    }

    /**
     * Одна грань: ложится дугой, откладывается или разрешает отложенные.
     * Ложь — грань пока лечь не может и пойдёт в следующий круг.
     */
    private function placeEdge(ArcBuild $state, SubGraph $graph, Edge $edge, ?Trace $trace): bool
    {
        $replacement = $this->getReplacement($graph->counter, $edge);

        if ($replacement === null) {
            return false;
        }

        $replaced = $graph->counter->getVertexes($replacement->start, $replacement->length);
        $prevCounter = $graph->counter;
        $graph->counter = $graph->counter->replace(
            $replacement->vertexes,
            $replacement->start,
            $replacement->length,
        );

        if ($state->troubles !== []) {
            $decisions = $this->getDecisions($state, $replaced, $replacement->firstVertex, $replacement->lastVertex);

            if ($this->isCircle($decisions)) {
                $graph->counter = $prevCounter;

                return false;
            }

            if (isset($decisions[SolutionType::Embedding->value])) {
                $trouble = $decisions[SolutionType::Embedding->value][0]->trouble;
                $state->releaseInner($replaced);
                $state->claimInner($replacement->vertexes, $trouble);
                $this->embedded($trouble, $edge, $replacement);
                $this->tracePostpone($trace, $edge, $trouble);

                return true;
            }

            if (isset($decisions[SolutionType::Absorption->value])) {
                $this->absorb($state, $graph, $edge, $replacement, $decisions[SolutionType::Absorption->value], $trace);

                return true;
            }
        }

        if ($replacement->length === 2 || isset($state->troubles[$replacement->firstVertex][$replacement->lastVertex])) {
            $this->postpone($state, $edge, $replacement, $replaced, $trace);
        } else {
            $state->arcs[] = new Arc(
                new GravityVertexes(...array_slice($replaced, count($replaced) >> 1, 1)),
                [$replacement->vertexes],
            );
            $this->traceArcs($trace, StageKind::Arc, [$edge], count($state->arcs) - 1, $state->arcs);
        }

        return true;
    }

    /**
     * Что делать с отложенными полями, задетыми новой гранью: по решению
     * на каждое, сгруппировано по типу решения.
     *
     * @param int[] $replaced участок границы, который заменила грань
     *
     * @return Solution[][]
     */
    private function getDecisions(ArcBuild $state, array $replaced, int $fromVertex, int $toVertex): array
    {
        /** @var Trouble[] $selected */
        $selected = [];

        foreach ($replaced as $vertex) {
            if (isset($state->troubleVertexes[$vertex])) {
                $selected[$state->troubleVertexes[$vertex]->fromVertex] = $state->troubleVertexes[$vertex];
            }
        }

        $decisions = [];

        foreach ($selected as $trouble) {
            $decision = new Solution($trouble, $fromVertex, $toVertex);
            $decisions[$decision->type->value][] = $decision;
        }

        return $decisions;
    }

    /**
     * Грань поглощает отложенные поля: они ложатся вместе с ней.
     *
     * @param Solution[] $solutions
     */
    private function absorb(
        ArcBuild $state,
        SubGraph $graph,
        Edge $edge,
        Replacement $replacement,
        array $solutions,
        ?Trace $trace,
    ): void {
        foreach ($solutions as $solution) {
            foreach ($solution->trouble->vertexes as $vertex) {
                unset($state->troubleVertexes[$vertex]);
            }

            $state->forget($solution->trouble);
        }

        $before = count($state->arcs);
        $state->addGraphs($this->applySolution($solutions, $replacement->vertexes, $state->arcs, $graph));
        $this->traceArcs(
            $trace,
            StageKind::Absorb,
            [$edge, ...array_merge(...array_map(
                static fn (Solution $solution): array => $solution->trouble->edges,
                $solutions,
            ))],
            $before,
            $state->arcs,
        );
    }

    /**
     * Грань пока не на что повесить: она откладывается вместе с участком
     * границы, который заменила, или присоединяется к уже отложенному
     * полю между теми же вершинами.
     *
     * @param int[] $replaced
     */
    private function postpone(ArcBuild $state, Edge $edge, Replacement $replacement, array $replaced, ?Trace $trace): void
    {
        $fromVertex = $replacement->firstVertex;
        $toVertex = $replacement->lastVertex;

        if (isset($state->troubles[$fromVertex][$toVertex])) {
            $state->releaseInner($replaced);
        } else {
            $state->troubles[$fromVertex][$toVertex] = new Trouble($replaced, $fromVertex, $toVertex);
        }

        $trouble = $state->troubles[$fromVertex][$toVertex];
        $this->embedded($trouble, $edge, $replacement);
        $this->tracePostpone($trace, $edge, $trouble);
        $state->claimInner($replacement->vertexes, $trouble);
    }

    /**
     * За круг не легла ни одна грань: отложенные поля на границе куска
     * укладываются разом, каждое — своим куском для дальнейшего разбора.
     *
     * @param Edge[] $nextEdges грани, которые так и не легли
     */
    private function placeStuck(ArcBuild $state, SubGraph $graph, array $nextEdges, ?Trace $trace): void
    {
        /** @var Trouble[] $decisions */
        $decisions = [];

        foreach ($graph->counter->vertexes as $vertex) {
            if (
                isset($state->troubleVertexes[$vertex])
                && ! isset($decisions[$state->troubleVertexes[$vertex]->fromVertex])
            ) {
                $trouble = $state->troubleVertexes[$vertex];
                $decisions[$trouble->fromVertex] = $trouble;
                $state->forget($trouble);
            }
        }

        if ($decisions === []) {
            // Когда всё легло, остаётся одна грань — та, что и есть граница.
            // Иначе какая-то грань потерялась или застряла.
            if (count($nextEdges) !== 1) {
                throw new LogicException('Грани не ложатся и отложить нечего.');
            }

            return;
        }

        $mainGravityVertexes = [];

        foreach ($graph->counter->vertexes as $vertex) {
            if (isset($state->troubleVertexes[$vertex])) {
                unset($state->troubleVertexes[$vertex]);
            } else {
                $mainGravityVertexes[] = $vertex;
            }
        }

        $before = count($state->arcs);
        $state->addGraphs($this->solutionTroubles($decisions, $state->arcs, $mainGravityVertexes));
        $this->traceArcs(
            $trace,
            StageKind::Merge,
            array_merge(...array_map(static fn (Trouble $trouble): array => $trouble->edges, array_values($decisions))),
            $before,
            $state->arcs,
        );
    }

    /**
     * Журнал: поле отложено над ребром границы. Логики не меняет.
     */
    private function tracePostpone(?Trace $trace, Edge $face, Trouble $trouble): void
    {
        $trace?->add(
            StageKind::Postpone,
            sprintf('Откладываем поле %s над ребром %d-%d', implode(' - ', $face->vertexes), $trouble->fromVertex, $trouble->toVertex),
            [$face->vertexes],
            [$trouble->fromVertex, $trouble->toVertex],
        );
    }

    /**
     * Журнал: какие поля легли какими дугами. Логики не меняет.
     *
     * @param Edge[] $faces
     * @param Arc[] $arcs
     */
    private function traceArcs(?Trace $trace, StageKind $kind, array $faces, int $from, array $arcs): void
    {
        if ($trace === null) {
            return;
        }

        $numbers = range($from, count($arcs) - 1);
        $trace->add(
            $kind,
            sprintf('Дуги %s: %s', implode(', ', $numbers), implode(' + ', array_map(
                static fn (Edge $face): string => implode(' - ', $face->vertexes),
                $faces,
            ))),
            array_values(array_map(static fn (Edge $face): array => $face->vertexes, $faces)),
            $numbers,
            [],
            array_map(static fn (int $number): array => array_merge(...$arcs[$number]->vertexes), $numbers),
        );
    }

    private function getReplacement(Edge $edgeA, Edge $edgeB): ?Replacement
    {
        $intersectA = array_intersect($edgeA->vertexes, $edgeB->vertexes);
        $intersectCount = count($intersectA);

        if ($intersectCount < 2) {
            return null;
        }

        $edgeCountA = count($edgeA->vertexes);
        $edgeCountB = count($edgeB->vertexes);

        if ($edgeCountA === $intersectCount && $edgeCountB === $intersectCount) {
            return null;
        }

        if ($edgeCountA === $intersectCount) {
            $intersectB = array_intersect($edgeB->vertexes, $intersectA);
            $shiftsAndDirection = $this->getShiftsAndDirection($intersectB, $edgeCountB, $edgeA, $edgeB);

            if ($shiftsAndDirection === null) {
                return null;
            }

            ['shiftA' => $shiftA, 'shiftB' => $shiftB, 'isRightDirection' => $isRightDirection] = $shiftsAndDirection;

            if (! $isRightDirection) {
                $shiftA++;
                $shiftB = $edgeB->findVertexPosition($edgeA->getVertex($shiftA));

                if ($shiftB === null) {
                    return null;
                }
            }
        } else {
            $shiftsAndDirection = $this->getShiftsAndDirection($intersectA, $edgeCountA, $edgeB, $edgeA);

            if ($shiftsAndDirection === null) {
                return null;
            }

            ['shiftB' => $shiftA, 'shiftA' => $shiftB, 'isRightDirection' => $isRightDirection] = $shiftsAndDirection;
        }

        for ($i = 0; $i < $intersectCount; $i++) {
            $vertex = $edgeA->getVertex($shiftA + $i);

            if ($vertex !== $edgeB->getVertex($shiftB + ($isRightDirection ? $i : -$i))) {
                return null;
            }
        }

        return new Replacement(
            $edgeB->getVertexes(
                $shiftB,
                $isRightDirection ? $intersectCount - $edgeCountB - 2 : $edgeCountB - $intersectCount + 2
            ),
            $shiftA,
            $intersectCount
        );
    }

    /**
     * @param int[] $intersect
     * @return array{shiftA: int, shiftB: int, isRightDirection: bool}|null
     */
    private function getShiftsAndDirection(array $intersect, int $edgeCount, Edge $edgeA, Edge $edgeB): ?array
    {
        $shiftB = $this->getShift($intersect, $edgeCount);

        if ($shiftB === null) {
            return null;
        }

        $shiftA = $edgeA->findVertexPosition($edgeB->vertexes[$shiftB]);

        if ($shiftA === null) {
            return null;
        }

        $isRightDirection = $edgeA->getVertex($shiftA + 1) === $edgeB->getVertex($shiftB + 1);

        return ['shiftA' => $shiftA, 'shiftB' => $shiftB, 'isRightDirection' => $isRightDirection];
    }

    /**
     * @param int[] $vertexes
     */
    private function getShift(array $vertexes, int $maxCount): ?int
    {
        $shift = isset($vertexes[0]) && ! isset($vertexes[$maxCount - 1]);
        $prevKey = 0;
        $result = array_key_first($vertexes);

        foreach ($vertexes as $key => $value) {
            if ($key !== $prevKey) {
                $result = $key;

                if ($shift) {
                    return null;
                }

                $shift = true;
            }

            $prevKey = $key + 1;
        }

        /** @var int|null $result */
        return $result;
    }

    /**
     * @param Solution[][] $decisions
     */
    private function isCircle(array $decisions): bool
    {
        if ($decisions === []) {
            return false;
        }

        if (isset($decisions[SolutionType::Circle->value])) {
            return true;
        }

        $from = null;
        $to = null;

        foreach ($decisions[SolutionType::Absorption->value] ?? [] as $decision) {
            if ($decision->fromPosition !== null) {
                $from = $decision;
            } elseif ($decision->toPosition !== null) {
                $to = $decision;
            }
        }

        return $from !== null && $to !== null && $from->trouble->fromVertex === $to->trouble->toVertex;
    }

    public function embedded(Trouble $trouble, Edge $edge, Replacement $replacement): void
    {
        $trouble->edges[] = $edge;

        if ($replacement->firstVertex === $trouble->fromVertex && $replacement->lastVertex === $trouble->toVertex) {
            $trouble->firstVertexes = $trouble->vertexes;
            $trouble->vertexes = $replacement->vertexes;
            $tree = new TroubleTree($edge, $replacement->vertexes);
            $trouble->trees = array_fill_keys($replacement->vertexes, $tree);
            $trouble->mainTree = $tree;
        } else {
            $fromPosition = $trouble->getVertexPosition($replacement->firstVertex);
            array_splice($trouble->vertexes, $fromPosition, $replacement->length, $replacement->vertexes);

            if (! isset($trouble->trees[$replacement->firstVertex], $trouble->trees[$replacement->lastVertex])) {
                throw new LogicException();
            }

            $parents = $this->getParentTrees($trouble, $replacement->firstVertex, $replacement->lastVertex);

            foreach ($parents as $parent) {
                /** @var TroubleTree $troubleTree */
                $troubleTree = $parent->rightChild;
                $troubleTree->removeLeftParent($parent);
            }

            $tree = new TroubleTree(
                $edge,
                $replacement->vertexes,
                $this->getParentEdges($parents),
                $trouble->trees[$replacement->firstVertex],
                $trouble->trees[$replacement->lastVertex],
            );

            for ($i = 1; $i < count($replacement->vertexes) - 1; $i++) {
                $trouble->trees[$replacement->vertexes[$i]] = $tree;
            }
        }
    }

    /**
     * @return TroubleTree[]
     */
    private function getParentTrees(Trouble $trouble, int $leftVertex, int $rightVertex): array
    {
        /** @var TroubleTree[][] $parents */
        $parents = [];
        $this->mapTree(
            $trouble,
            $leftVertex,
            $rightVertex,
            static function (
                array $vertexes,
                TroubleTree $tree,
                ?bool $onRight,
                ?TroubleTree $leftParentTree = null
            ) use ($leftVertex, &$parents): void {
                $parentVertex = $leftParentTree === null ? null
                    : $leftParentTree->vertexes[count($leftParentTree->vertexes) - 1];
                /** @var int|null $parentPosition */
                $parentPosition = $leftParentTree === null
                    ? null
                    : array_search($leftParentTree, $tree->leftParents[$parentVertex], true);

                foreach ($vertexes as $vertex) {
                    if ($vertex === $leftVertex) {
                        continue;
                    }

                    if ($vertex === $parentVertex) {
                        $parents[] = array_slice($tree->leftParents[$vertex], $parentPosition + 1);
                    } elseif (isset($tree->leftParents[$vertex])) {
                        $parents[] = $tree->leftParents[$vertex];
                    }
                }
            }
        );

        return array_merge(...$parents);
    }

    /**
     * @param Closure(int[], TroubleTree, ?bool, ?TroubleTree=): void $closure
     */
    private function mapTree(Trouble $trouble, int $leftVertex, int $rightVertex, Closure $closure): void
    {
        $leftTree = $trouble->trees[$leftVertex];
        $rightTree = $trouble->trees[$rightVertex];
        $parentLeftTree = null;

        while ($leftTree !== $rightTree) {
            if ($leftTree->level > $rightTree->level) {
                $pos = $leftTree->getVertexPosition($leftVertex);
                $closure(array_slice($leftTree->vertexes, $pos, -1), $leftTree, false, $parentLeftTree);
                $leftVertex = $leftTree->vertexes[count($leftTree->vertexes) - 1];
                $parentLeftTree = $leftTree;
                /** @var TroubleTree $leftTree */
                $leftTree = $leftTree->rightChild;
            } else {
                $pos = $rightTree->getVertexPosition($rightVertex);
                $closure(array_slice($rightTree->vertexes, 1, $pos), $rightTree, true, null);
                $rightVertex = $rightTree->vertexes[0];
                /** @var TroubleTree $rightTree */
                $rightTree = $rightTree->leftChild;
            }
        }

        /** @var int $leftPos */
        $leftPos = $leftTree->getVertexPosition($leftVertex);
        /** @var int $rightPos */
        $rightPos = $rightTree->getVertexPosition($rightVertex);
        $closure(
            array_slice($leftTree->vertexes, $leftPos, $rightPos - $leftPos + 1),
            $rightTree,
            null,
            $parentLeftTree
        );
    }

    /**
     * @param TroubleTree[] $parents
     * @return Edge[]
     */
    private function getParentEdges(array $parents): array
    {
        $result = [];

        while ($parent = array_shift($parents)) {
            $result[] = $parent->edges;
            $result[][] = $parent->edge;

            if ($parent->leftParents !== []) {
                array_push($parents, ...array_merge(...$parent->leftParents));
            }
        }

        $result = array_merge(...$result);

        if (count(array_unique($result, SORT_REGULAR)) !== count($result)) {
            throw new LogicException();
        }

        return $result;
    }

    /**
     * @param Solution[] $solutions
     * @param int[] $vertexes
     * @param Arc[] $arcs
     * @return SubGraph[]
     */
    private function applySolution(array $solutions, array $vertexes, array &$arcs, SubGraph $subGraph): array
    {
        $mainVertexes = [$vertexes];
        /** @var int[] $mainGravityVertexes */
        $mainGravityVertexes = [];
        /** @var SubGraph[] $graphs */
        $graphs = [];
        $newArcs = [&$mainVertexes];

        foreach ($solutions as $solution) {
            $mainGravityVertexes[$solution->trouble->fromVertex] = $solution->trouble->fromVertex;
            $mainGravityVertexes[$solution->trouble->toVertex] = $solution->trouble->toVertex;

            if ($solution->fromPosition !== null && $solution->fromVertex !== $solution->trouble->fromVertex) {
                $tree = $solution->trouble->trees[$solution->fromVertex];
                $leftPart = $tree->findPath($solution->fromVertex, false);
                $innerEdges = $this->getInnerEdges($solution->trouble, $solution->trouble->fromVertex, $solution->fromVertex);
                $subGraph->edges = array_merge($subGraph->edges, $innerEdges);
                $pos = $subGraph->counter->getVertexPosition($solution->trouble->fromVertex);
                $pos2 = $subGraph->counter->getVertexPosition($solution->fromVertex);
                $length = $subGraph->counter->getNormalVertexNumber($pos2 - $pos);
                $subGraph->counter = $subGraph->counter->replace($leftPart, $pos, $length);
                $pos = $solution->trouble->getVertexPosition($solution->fromVertex);
                $leftArc = array_slice($solution->trouble->vertexes, $pos);
                $newArcs[] = [&$leftArc];
                $leftPart1 = $leftPart;
                $leftPart1[] = array_shift($mainVertexes[0])
                    ?? throw new LogicException('Главная дуга пуста.');
                $mainVertexes = array_merge([$leftPart1], $mainVertexes);
                $innerEdges = $this->excludeEdges($solution->trouble->edges, $innerEdges);
                $graphs[] = new SubGraph(new Edge(array_merge($leftPart, $leftArc)), $innerEdges);
            } elseif ($solution->toPosition !== null && $solution->toVertex !== $solution->trouble->toVertex) {
                $tree = $solution->trouble->trees[$solution->toVertex];
                $rightPath = $tree->findPath($solution->toVertex, true);
                $innerEdges = $this->getInnerEdges($solution->trouble, $solution->toVertex, $solution->trouble->toVertex);
                $subGraph->edges = array_merge($subGraph->edges, $innerEdges);
                $pos = $subGraph->counter->getVertexPosition($solution->toVertex);
                $pos2 = $subGraph->counter->getVertexPosition($solution->trouble->toVertex);
                $length = $subGraph->counter->getNormalVertexNumber($pos2 - $pos);
                $subGraph->counter = $subGraph->counter->replace($rightPath, $pos + 1, $length);
                $pos = $solution->trouble->getVertexPosition($solution->toVertex);
                $rightArc = array_slice($solution->trouble->vertexes, 0, $pos + 1);
                $newArcs[] = [&$rightArc];
                $rightPart1 = $rightPath;
                array_unshift($rightPart1, array_pop($mainVertexes[count($mainVertexes) - 1])
                    ?? throw new LogicException('Главная дуга пуста.'));
                $mainVertexes = array_merge($mainVertexes, [$rightPart1]);
                $innerEdges = $this->excludeEdges($solution->trouble->edges, $innerEdges);
                $graphs[] = new SubGraph(new Edge(array_merge($rightArc, $rightPath)), $innerEdges);
            } else {
                $newArcs[] = [$solution->trouble->vertexes];
                $graphs[] = new SubGraph(new Edge($solution->trouble->vertexes), $solution->trouble->edges);
            }
        }

        $mainGravityVertexes[$mainVertexes[0][0]] = $mainVertexes[0][0];
        /** @var int $lastKey */
        $lastKey = array_key_last($mainVertexes);
        $subMainVertexes = $mainVertexes[$lastKey];
        /** @var int $lastKey */
        $lastKey = array_key_last($subMainVertexes);
        /** @var int $last */
        $last = $subMainVertexes[$lastKey];
        /** @var int[] $mainGravityVertexes */
        $mainGravityVertexes[$last] = $last;

        foreach ($newArcs as $arc) {
            $arcs[] = new Arc(
                new GravityVertexes(...$mainGravityVertexes),
                array_values(array_filter($arc, fn (array $subArc) => $subArc !== [])),
            );
        }

        return $graphs;
    }

    /**
     * @return Edge[]
     */
    public function getInnerEdges(Trouble $trouble, int $leftVertex, int $rightVertex): array
    {
        return $this->getParentEdges($this->getParentTrees($trouble, $leftVertex, $rightVertex));
    }

    /**
     * Рёбра — объекты, поэтому вычитаем их по тождеству экземпляров:
     * array_diff приводит элементы к строке и падает на объектах.
     *
     * @param Edge[] $edges
     * @param Edge[] $excluded
     *
     * @return Edge[]
     */
    private function excludeEdges(array $edges, array $excluded): array
    {
        return array_values(array_filter(
            $edges,
            static fn (Edge $edge): bool => ! in_array($edge, $excluded, true),
        ));
    }

    /**
     * @param Trouble[] $troubles
     * @param Arc[] $arcs
     * @param int[] $mainGravityVertexes
     * @return SubGraph[]
     */
    private function solutionTroubles(
        array $troubles,
        array &$arcs,
        array $mainGravityVertexes
    ): array {
        $result = [];

        foreach ($troubles as $trouble) {
            $arcs[] = new Arc(new GravityVertexes(...$mainGravityVertexes), [$trouble->vertexes]);
            $result[] = new SubGraph(new Edge($trouble->vertexes), $trouble->edges);
        }

        return $result;
    }
}
