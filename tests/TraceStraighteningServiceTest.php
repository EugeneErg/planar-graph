<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\Graphs\Services\TraceStraighteningService;
use EugeneErg\Graphs\ValueObjects\Orthogonal\LayeredDrawing;
use EugeneErg\Graphs\ValueObjects\Point2D;

/**
 * Лесенка спрямляется, только если заметаемый прямоугольник пуст.
 */
final class TraceStraighteningServiceTest extends AbstractTestCase
{
    public function testFreeStairIsStraightened(): void
    {
        $result = (new TraceStraighteningService())->straighten($this->drawing([]));

        self::assertEquals([new Point2D(0, 0), new Point2D(8, 0), new Point2D(8, 6)], $result->layers[1]['0-1']);
    }

    public function testStairAroundSomethingStays(): void
    {
        // Чужая дорожка проходит под ступенькой: сдвинуть средний отрезок
        // вправо — значит пересечь её.
        $other = [new Point2D(6, 1), new Point2D(6, 2)];
        $result = (new TraceStraighteningService())->straighten($this->drawing(['2-3' => $other]));

        self::assertCount(5, $result->layers[1]['0-1']);
    }

    /**
     * @param array<string, list<Point2D>> $others
     */
    private function drawing(array $others): LayeredDrawing
    {
        $pads = [
            0 => [new Point2D(-2, -1), new Point2D(0, 1)],
            1 => [new Point2D(7, 6), new Point2D(9, 8)],
            2 => [new Point2D(20, 20), new Point2D(21, 21)],
            3 => [new Point2D(30, 30), new Point2D(31, 31)],
        ];
        $trace = [new Point2D(0, 0), new Point2D(4, 0), new Point2D(4, 3), new Point2D(8, 3), new Point2D(8, 6)];

        return new LayeredDrawing(
            array_map(static fn (array $pad): Point2D => new Point2D(($pad[0]->x + $pad[1]->x) / 2, ($pad[0]->y + $pad[1]->y) / 2), $pads),
            $pads,
            [[], ['0-1' => $trace, ...$others]],
        );
    }
}
