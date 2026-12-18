<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\Aggregates\Canvas;
use EugeneErg\Graphs\Aggregates\SliceAggregate;
use EugeneErg\Graphs\Aggregates\Trace;
use EugeneErg\Graphs\Exceptions\NotPlanarGraphException;
use EugeneErg\Graphs\ValueObjects\DirectionGraph;
use EugeneErg\Graphs\ValueObjects\Intersection;
use EugeneErg\Graphs\ValueObjects\StageKind;

readonly class IntersectionService
{
    public function __construct(private CanvasService $canvasService)
    {
    }

    /**
     * @param int[] $path
     * @param array<int, bool> $outerVertexes
     * @return Intersection[]
     * @throws \Exception
     */
    public function getInnerIntersections(
        DirectionGraph $branch,
        array $path,
        array $outerVertexes,
        SliceAggregate $slice,
        ?Trace $trace = null,
    ): array {
        $intersections = $this->getIntersections($branch, $path, $outerVertexes, $trace);
        $matrix = $this->getIntersectionMatrix($path, $intersections);
        $defined = [];
        $undefined = [];
        $result = [];

        foreach ($intersections as $number => $intersection) {
            $intersection->isOuter() !== null
                ? $defined[$number] = true
                : $undefined[$number] = $intersection;
        }

        while ($undefined !== [] || $defined !== []) {
            $newDefined = [];

            foreach ($defined as $vertexA => $isOuter) {
                foreach ($matrix->getConnection($vertexA) ?? [] as $vertexB => $value) {
                    if (isset($undefined[$vertexB])) {
                        $undefined[$vertexB]->setIsOuter(! $isOuter);
                        $newDefined[$vertexB] = ! $isOuter;

                        if ($isOuter) {
                            $result[] = $undefined[$vertexB];
                        }

                        unset($undefined[$vertexB]);
                    } elseif ($intersections[$vertexB]->isOuter() === $isOuter) {
                        throw new NotPlanarGraphException();
                    }
                }
            }

            $defined = $newDefined;

            if ($newDefined === [] && $undefined !== []) {
                $vertexB = $slice->getKey($undefined);
                $result[] = $undefined[$vertexB];
                $defined[$vertexB] = false;
                $undefined[$vertexB]->setIsOuter(false);
                unset($undefined[$vertexB]);
            }
        }

        // Каждый висящий кусок разложен по сторонам. То, что легло наружу,
        // внутрь обхода уже не попадёт — и на картинке уезжает на внешний
        // круг. В этом и состоит проверка: два несовместимых внутрь не
        // помещаются, и если развести их не удалось, граф не планарен.
        foreach ($intersections as $intersection) {
            if ($intersection->isOuter() === true) {
                $trace?->add(
                    StageKind::Outside,
                    sprintf('Снаружи обхода: %s', implode(' - ', $intersection->vertexes)),
                    [],
                    $intersection->vertexes,
                );
            }
        }

        return $result;
    }

    /**
     * @param int[] $path
     * @param Intersection[] $intersections
     */
    private function getIntersectionMatrix(array $path, array $intersections): DirectionGraph
    {
        $matrix = new DirectionGraph([], array_keys($intersections));
        $intersectionsCount = count($intersections);

        foreach ($intersections as $number => $intersectionA) {
            for ($i = $number + 1; $i < $intersectionsCount; $i++) {
                $intersectionB = $intersections[$i];

                if ($this->isConflicted($intersectionA->connections, $intersectionB->connections, $path)) {
                    $matrix->setValue($number, $i, 1);
                }
            }
        }

        return $matrix;
    }

    /**
     * @param DirectionGraph $branch
     * @param int[] $path
     * @param array<int, bool> $outerVertexes
     * @return Intersection[]
     */
    private function getIntersections(DirectionGraph $branch, array $path, array $outerVertexes, ?Trace $trace = null): array
    {
        $canvas = new Canvas($branch);
        $this->canvasService->setPixels($canvas, $path, 1);
        // Обход заперт целиком: дальше заливка из каждого его соседа упрётся
        // в него и накроет ровно один кусок, висящий на обходе. По тому,
        // достаёт ли этот кусок до внешних вершин, и решают, внутри он или
        // снаружи. Это тот же приём, что и с точкой сочленения, только
        // запирают не одну вершину, а весь обход.
        $trace?->add(
            StageKind::Block,
            sprintf('Запираем обход: %s', implode(' - ', $path)),
            [],
            $path,
        );
        $color = 1;
        $colors = [];
        $intersections = [];

        foreach ($path as $vertexA) {
            foreach ($branch->getConnection($vertexA) ?? [] as $vertexB => $value) {
                $oldColor = $canvas->getPixel($vertexB);

                if ($oldColor !== 1) {
                    $intersections[$oldColor === 0 ? $color + 1 : $oldColor][$vertexA] = true;
                }

                if ($oldColor !== 0) {
                    continue;
                }

                $color++;
                $colors[$color] = $this->canvasService->fill($canvas, $vertexB, $color, $trace);
            }
        }

        $outerColors = [];

        foreach ($outerVertexes as $outerVertex => $v) {
            $outerColors[$canvas->getPixel($outerVertex)] = true;
        }

        $result = [];

        foreach ($colors as $color => $vertexes) {
            $result[] = new Intersection(
                $vertexes,
                $intersections[$color],
                isset($outerColors[$color]) ?: null,
            );
        }

        return $result;
    }

    /**
     * @param array<int, bool> $connectionsA
     * @param array<int, bool> $connectionsB
     * @param int[] $path
     */
    private function isConflicted(array $connectionsA, array $connectionsB, array $path): bool
    {
        // Точки крепления A делят обход на дуги, концы дуг — сами точки.
        // Кусок B помещается по ту же сторону, что и A, только если все его
        // точки лежат на одной такой дуге. Раньше это считал автомат по
        // проходу обхода, и он ошибался, когда обход начинался с общей
        // точки: A в 0, 1, 2 и B в 0, 3 объявлялись несовместимыми, хотя B
        // целиком лежит на дуге 2…0. Планарный граф выходил непланарным.
        $positionsA = [];
        $positionsB = [];

        foreach ($path as $position => $vertex) {
            if ($connectionsA[$vertex] ?? false) {
                $positionsA[] = $position;
            }

            if ($connectionsB[$vertex] ?? false) {
                $positionsB[] = $position;
            }
        }

        $count = count($positionsA);

        if ($count === 0) {
            return false;
        }

        $length = count($path);

        for ($i = 0; $i < $count; $i++) {
            $from = $positionsA[$i];
            // Длина дуги от этой точки A до следующей по обходу.
            $arc = (($positionsA[($i + 1) % $count] - $from + $length - 1) % $length) + 1;
            $fits = true;

            foreach ($positionsB as $position) {
                if (($position - $from + $length) % $length > $arc) {
                    $fits = false;

                    break;
                }
            }

            if ($fits) {
                return false;
            }
        }

        return true;
    }
}
