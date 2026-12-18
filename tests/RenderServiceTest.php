<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\Graphs\Services\InstructionService;
use EugeneErg\Graphs\Services\RenderService;
use EugeneErg\Graphs\ValueObjects\Scene;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Новый конвейер целиком: инструкция → геометрия → отрисовка.
 */
final class RenderServiceTest extends AbstractTestCase
{
    /** @var array<string, Scene[]> */
    private static array $rendered = [];

    /**
     * Ничего не появляется из ниоткуда: и шары, и палки — те же во всех
     * кадрах. Раздвоенное до разреза лежит поверх того, от чего раздвоится.
     *
     * @param array<int, array<int, true>> $connections
     */
    #[DataProvider('getGraphs')]
    public function testNothingAppearsOutOfThinAir(array $connections): void
    {
        $scenes = $this->render($connections);
        $vertexes = array_keys($scenes[0]->vertexes);
        $edges = array_keys($scenes[0]->edges);
        sort($vertexes);
        sort($edges);

        foreach ($scenes as $number => $scene) {
            $now = array_keys($scene->vertexes);
            $lines = array_keys($scene->edges);
            sort($now);
            sort($lines);

            self::assertSame($vertexes, $now, sprintf('Кадр %d: набор шаров изменился.', $number));
            self::assertSame($edges, $lines, sprintf('Кадр %d: набор палок изменился.', $number));
        }
    }

    /**
     * Вопрос не остаётся без ответа: к концу ничего не заперто и не залито
     * краской вопроса.
     *
     * @param array<int, array<int, true>> $connections
     */
    #[DataProvider('getGraphs')]
    public function testEveryQuestionIsAnswered(array $connections): void
    {
        $scenes = $this->render($connections);
        $last = end($scenes);
        self::assertNotFalse($last, 'Кадров нет.');

        self::assertSame([], $last->blocked);
    }

    /**
     * Граф собран: в последнем кадре все копии каждой вершины лежат в одной
     * точке — там, где её поставило расслабление.
     *
     * @param array<int, array<int, true>> $connections
     */
    #[DataProvider('getGraphs')]
    public function testEveryCopyEndsInTheDrawing(array $connections): void
    {
        $scenes = $this->render($connections);
        $last = end($scenes);
        self::assertNotFalse($last, 'Кадров нет.');
        $points = [];

        foreach ($last->vertexes as $key => $point) {
            $points[Scene::vertexOf($key)][] = $point;
        }

        foreach ($points as $vertex => $list) {
            foreach ($list as $point) {
                self::assertEqualsWithDelta($list[0]->x, $point->x, 1e-6, sprintf('Копии вершины %d не сошлись.', $vertex));
                self::assertEqualsWithDelta($list[0]->y, $point->y, 1e-6, sprintf('Копии вершины %d не сошлись.', $vertex));
            }
        }
    }

    /**
     * @return array<string, array{array<int, array<int, true>>}>
     */
    public static function getGraphs(): array
    {
        return [
            'много кусков' => [self::loadGraph('ManyParts')],
            'колёса' => [self::loadGraph('SevenFields')],
            'разбор отрезанного' => [self::loadGraph('Nested')],
        ];
    }

    /**
     * @param array<int, array<int, true>> $connections
     *
     * @return Scene[]
     */
    private function render(array $connections): array
    {
        // Раскладка и рендер детерминированы и на крупных графах идут
        // десятки секунд, а каждый граф проверяют несколько тестов.
        return self::$rendered[serialize($connections)] ??= $this->renderFresh($connections);
    }

    /**
     * @param array<int, array<int, true>> $connections
     *
     * @return Scene[]
     */
    private function renderFresh(array $connections): array
    {
        [$frames, $trace] = $this->built($connections);
        $instruction = (new InstructionService())->build($trace, $connections);
        $geometry = self::factory()->arenaGeometry();

        return (new RenderService())->render($geometry->layout(
            $instruction,
            $frames[min(2, count($frames) - 1)],
            $frames[count($frames) - 1],
        ));
    }
}
