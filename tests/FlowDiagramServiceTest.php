<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\Graphs\ValueObjects\Orthogonal\PadSize;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Схема по стрелкам: откуда стрелка, тот блок выше, а рисунок такой же
 * чистый, как у остальных схем из блоков.
 */
final class FlowDiagramServiceTest extends AbstractTestCase
{
    use AssertsBlockDiagram;

    /**
     * Без круга все стрелки смотрят вниз.
     */
    #[DataProvider('getSeeds')]
    public function testArrowsPointDown(int $seed): void
    {
        [$connections, $arrows, $sizes] = self::getFlow($seed, false);
        $drawing = self::factory()->flowDiagram()->connectionsToDrawing($connections, $arrows, $sizes);
        self::assertValid($drawing, $connections, $sizes);

        foreach ($arrows as [$from, $to]) {
            self::assertLessThan($drawing->boxes[$to][0]->y, $drawing->boxes[$from][1]->y, $from.' не выше '.$to);
        }
    }

    /**
     * Стрелки по кругу, в обе стороны, связи без стрелок и одинокие блоки.
     */
    #[DataProvider('getSeeds')]
    public function testAnySchemeIsDrawn(int $seed): void
    {
        [$connections, $arrows, $sizes] = self::getFlow($seed, true);
        $drawing = self::factory()->flowDiagram()->connectionsToDrawing($connections, $arrows, $sizes);
        self::assertValid($drawing, $connections, $sizes);

        foreach (array_keys($drawing->edges) as $edge) {
            [$a, $b] = array_map(intval(...), explode('-', $edge));
            [$one, $two] = [$drawing->boxes[$a], $drawing->boxes[$b]];
            self::assertTrue($one[1]->y < $two[0]->y || $two[1]->y < $one[0]->y, $edge.' в одной строке');
        }
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function getSeeds(): iterable
    {
        for ($seed = 1; $seed <= 25; $seed++) {
            yield 'seed '.$seed => [$seed];
        }
    }

    /**
     * Вход, проверка, повтор: наверх остаётся одна стрелка из четырёх.
     */
    public function testCycleLeavesOneArrowUp(): void
    {
        $arrows = [[0, 1], [1, 2], [2, 3], [3, 1]];
        $drawing = self::factory()->flowDiagram()->connectionsToDrawing(self::edgesToConnections($arrows), $arrows);
        $up = array_filter($arrows, static fn (array $arrow): bool => $drawing->vertexes[$arrow[0]]->y > $drawing->vertexes[$arrow[1]]->y);

        self::assertSame([3 => [3, 1]], $up);
    }

    /**
     * К ромбу одна линия подходит у вершины, а две — рядом с ней, а не у угла.
     */
    public function testLinesMeetTaperedBlockInTheMiddle(): void
    {
        $arrows = [[0, 1], [1, 2], [1, 3]];
        $sizes = [new PadSize(8, 3), new PadSize(12, 5, 0.5), new PadSize(8, 3), new PadSize(8, 3)];
        $drawing = self::factory()->flowDiagram()->connectionsToDrawing(self::edgesToConnections($arrows), $arrows, $sizes);
        $middle = $drawing->vertexes[1]->x;
        $entry = $drawing->edges['0-1'];
        self::assertEqualsWithDelta($middle, $entry[count($entry) - 1]->x, 0.02);

        foreach (['1-2', '1-3'] as $edge) {
            self::assertEqualsWithDelta($middle, $drawing->edges[$edge][0]->x, 1.02);
        }
    }

    /**
     * Заявка, проверка, оплата или уточнение и снова заявка: у проверки стрелок
     * наружу больше, но начали схему с заявки, а наверх и так идёт одна стрелка.
     */
    public function testCycleStartsWithTheFirstNamed(): void
    {
        $arrows = [[0, 1], [1, 2], [1, 3], [3, 0]];
        $drawing = self::factory()->flowDiagram()->connectionsToDrawing(self::edgesToConnections($arrows), $arrows);

        foreach ([1, 2, 3] as $vertex) {
            self::assertLessThan($drawing->vertexes[$vertex]->y, $drawing->vertexes[0]->y);
        }
    }

    public function testTreeIsDrawnWithoutCrossingsAndBendsWhereItCan(): void
    {
        $arrows = [];

        for ($vertex = 1; $vertex < 15; $vertex++) {
            $arrows[] = [intdiv($vertex - 1, 2), $vertex];
        }

        $connections = self::edgesToConnections($arrows);
        $sizes = array_fill(0, 15, new PadSize(10, 3.6));
        $drawing = self::factory()->flowDiagram()->connectionsToDrawing($connections, $arrows, $sizes);

        self::assertSame(0, self::assertValid($drawing, $connections, $sizes));
        // Блоки одной ступени — на одной высоте.
        self::assertCount(4, array_unique(array_map(static fn ($point): string => sprintf('%.3f', $point->y), $drawing->vertexes)));
    }

    public function testArrowNeedsLink(): void
    {
        $this->expectException(InvalidArgumentException::class);
        self::factory()->flowDiagram()->connectionsToDrawing([[], []], [[0, 1]]);
    }

    /**
     * @return array{array<int, array<int, true>>, list<array{int, int}>, array<int, PadSize>}
     */
    private static function getFlow(int $seed, bool $isMixed): array
    {
        $random = new Randomizer(new Mt19937($seed));
        $count = $random->getInt(6, 20);
        $connections = array_fill(0, $count, []);
        $sizes = $arrows = [];

        for ($vertex = 0; $vertex < $count; $vertex++) {
            $sizes[$vertex] = new PadSize($random->getInt(50, 170) / 10, $random->getInt(20, 60) / 10);
        }

        for ($left = $random->getInt($count, 2 * $count); $left > 0; $left--) {
            [$a, $b] = [$random->getInt(0, $count - 2), $random->getInt(1, $count - 1)];

            if ($a >= $b || isset($connections[$a][$b])) {
                continue;
            }

            $connections[$a][$b] = $connections[$b][$a] = true;
            $kind = $isMixed ? $random->getInt(0, 5) : 0;

            // Стрелка вперёд, назад, в обе стороны или никакой.
            if ($kind !== 1 && $kind !== 2) {
                $arrows[] = [$a, $b];
            }

            if ($kind === 2 || $kind === 3) {
                $arrows[] = [$b, $a];
            }
        }

        return [$connections, $arrows, $sizes];
    }
}
