<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\Graphs\Aggregates\LooseEmbedding;
use EugeneErg\Graphs\Aggregates\RoutingSketch;
use EugeneErg\Graphs\ValueObjects\Point2D;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Куда может выйти дорожка с площадки: порядок внутри двусвязной ветви
 * цел, ветви не переплетены, остальное свободно.
 */
final class LooseEmbeddingTest extends AbstractTestCase
{
    /**
     * Площадка 0, выходы 1, 2, 3 уже стоят против часовой стрелки внизу,
     * справа и сверху; ищется место для 4.
     *
     * @param array<int, int> $branches сосед => ветвь
     * @param list<string> $expected стороны, куда можно
     */
    #[DataProvider('getCases')]
    public function testGaps(array $branches, ?bool $mirrored, array $expected): void
    {
        $sketch = new RoutingSketch([0 => [new Point2D(1, 1), new Point2D(2, 2)]], [0, 0, 3, 3]);
        $embedding = new LooseEmbedding([0 => [1, 2, 3, 4]], [
            0 => $branches,
        ] + array_map(static fn (int $branch): array => [0 => $branch], $branches));

        foreach ([1 => ['h:1:1', [1, 0]], 2 => ['v:2:1', [2, 1]], 3 => ['h:1:2', [1, 2]]] as $neighbour => [$side, $cell]) {
            $sketch->addTrace('0:'.$neighbour, [[$side.':0', $cell], [$side === 'v:2:1' ? 'v:3:1:0' : ($side === 'h:1:1' ? 'h:1:0:0' : 'h:1:3:0'), null]]);
            $ids = $sketch->traces()['0:'.$neighbour];
            $embedding->draw(0, $neighbour, $ids[0], $ids[1], null);
        }

        $gaps = array_keys($embedding->getGaps($sketch, 0, 4, $mirrored));
        sort($gaps);

        self::assertSame($expected, $gaps);
    }

    /**
     * @return iterable<string, array{array<int, int>, bool|null, list<string>}>
     */
    public static function getCases(): iterable
    {
        // Щели: h:1:1 — низ, v:2:1 — право, h:1:2 — верх, v:1:1 — лево.
        yield 'одна ветвь: только между третьим и первым' => [
            [1 => 0, 2 => 0, 3 => 0, 4 => 0], false, ['h:1:1:0', 'h:1:2:0', 'v:1:1:0'],
        ];
        yield 'одна ветвь в зеркале: так соседи уже не встают' => [
            [1 => 0, 2 => 0, 3 => 0, 4 => 0], true, [],
        ];
        yield 'мост встаёт куда угодно' => [
            [1 => 0, 2 => 0, 3 => 0, 4 => 1], null,
            ['h:1:1:0', 'h:1:1:1', 'h:1:2:0', 'h:1:2:1', 'v:1:1:0', 'v:2:1:0', 'v:2:1:1'],
        ];
        yield 'ветвь 2-4 не переплетается с ветвью 1-3' => [
            [1 => 0, 2 => 1, 3 => 0, 4 => 1], null, ['h:1:1:1', 'h:1:2:1', 'v:2:1:0', 'v:2:1:1'],
        ];
    }

    public function testMirrorIsDecidedOnlyWhenItMatters(): void
    {
        $embedding = new LooseEmbedding(
            [0 => [1, 2, 3], 1 => [0], 2 => [0], 3 => [0]],
            [0 => [1 => 0, 2 => 0, 3 => 0], 1 => [0 => 0], 2 => [0 => 0], 3 => [0 => 0]],
        );

        self::assertSame([null], $embedding->getSides(0, 1));
        $embedding->draw(0, 1, 0, 1, null);
        $embedding->draw(0, 2, 2, 3, null);
        self::assertSame([false, true], $embedding->getSides(0, 3));
        $embedding->draw(0, 3, 4, 5, true);
        self::assertSame([true], $embedding->getSides(0, 3));
    }
}
