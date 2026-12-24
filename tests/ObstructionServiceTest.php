<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Найденная помеха — и правда K5 или K3,3 внутри графа.
 */
final class ObstructionServiceTest extends AbstractTestCase
{
    public function testPlanarGraphHasNone(): void
    {
        for ($seed = 1; $seed <= 60; $seed++) {
            self::assertNull(self::factory()->obstruction()->find((new RandomGraphs($seed))->planar()[1]), 'seed '.$seed);
        }

        self::assertNull(self::factory()->obstruction()->find([]));
    }

    #[DataProvider('getSeeds')]
    public function testObstructionIsKuratowski(int $seed): void
    {
        [$kind, $connections] = (new RandomGraphs($seed))->nonPlanar();
        $found = self::factory()->obstruction()->find($connections);
        self::assertNotNull($found);

        if ($kind === 'k5' || $kind === 'union') {
            self::assertTrue($found->isComplete);
        } elseif ($kind === 'k33') {
            self::assertSame('K3,3', $found->getName());
        }

        $ends = $inside = [];

        foreach ($found->paths as $path) {
            [$from, $to] = [$path[0], $path[count($path) - 1]];
            $ends[] = $from.'-'.$to;
            array_push($inside, ...array_slice($path, 1, -1));

            for ($index = 1; $index < count($path); $index++) {
                self::assertTrue(isset($connections[$path[$index - 1]][$path[$index]]), 'такого ребра в графе нет');
            }
        }

        // Пути нигде не встречаются: ни между собой, ни с главными вершинами.
        self::assertSame(array_unique($inside), $inside);
        self::assertSame([], array_intersect($inside, $found->vertexes));
        $wanted = [];

        foreach ($found->vertexes as $i => $a) {
            foreach ($found->vertexes as $j => $b) {
                if ($i < $j && ($found->isComplete || ($i < 3 && $j >= 3))) {
                    $wanted[] = min($a, $b).'-'.max($a, $b);
                }
            }
        }

        self::assertCount($found->isComplete ? 5 : 6, $found->vertexes);
        self::assertEqualsCanonicalizing($wanted, $ends);
        self::assertCount(count($inside) + count($found->paths), $found->getEdges());
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function getSeeds(): iterable
    {
        for ($seed = 1; $seed <= 200; $seed++) {
            yield 'seed '.$seed => [$seed];
        }
    }

    public function testFamousGraphs(): void
    {
        // Граф Петерсена: у всех вершин по три ребра, поэтому K5 в нём взяться неоткуда.
        $petersen = [[0, 1], [1, 2], [2, 3], [3, 4], [4, 0], [0, 5], [1, 6], [2, 7], [3, 8], [4, 9], [5, 7], [7, 9], [9, 6], [6, 8], [8, 5]];
        self::assertSame('K3,3', self::factory()->obstruction()->find(self::toConnections($petersen))?->getName());
    }

    /**
     * @param list<array{int, int}> $edges
     *
     * @return array<int, array<int, true>>
     */
    private static function toConnections(array $edges): array
    {
        $connections = [];

        foreach ($edges as [$a, $b]) {
            $connections[$a][$b] = $connections[$b][$a] = true;
        }

        return $connections;
    }
}
