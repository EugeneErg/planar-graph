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
        // вправо — значит пересечь её. Площадка конца низкая, и выйти
        // сбоку из неё тоже некуда.
        $other = [new Point2D(6, 1), new Point2D(6, 2)];
        $result = (new TraceStraighteningService())->straighten($this->drawing(['2-3' => $other]));

        self::assertCount(5, $result->layers[1]['0-1']);
    }

    public function testExitSlidesAlongItsSideToGoStraight(): void
    {
        $pads = [0 => [new Point2D(0, 0), new Point2D(4, 2)], 1 => [new Point2D(2, 10), new Point2D(4, 12)]];
        $trace = [new Point2D(1, 2), new Point2D(1, 4), new Point2D(3, 4), new Point2D(3, 10)];
        $result = (new TraceStraighteningService())->straighten($this->ofPads($pads, ['0-1' => $trace]));

        self::assertEquals([new Point2D(3, 2), new Point2D(3, 10)], $result->layers[1]['0-1']);
    }

    public function testExitMovesToTheSideTheStairTurnsTo(): void
    {
        $result = (new TraceStraighteningService())->straighten($this->ofPads($this->cornerPads(), ['0-1' => $this->cornerTrace()]));

        self::assertEquals([new Point2D(2, 2), new Point2D(6, 2), new Point2D(6, 10)], $result->layers[1]['0-1']);
    }

    public function testExitDoesNotJumpOverAnotherExit(): void
    {
        // Из правой стороны у самого угла уже выходит чужая дорожка: выход
        // ниже неё пришлось бы провести поперёк. Другой конец дорожки
        // спрямиться может, этот — нет.
        $pads = $this->cornerPads() + [2 => [new Point2D(8, 2), new Point2D(9, 4)]];
        $other = [new Point2D(2, 3), new Point2D(8, 3)];
        $result = (new TraceStraighteningService())->straighten($this->ofPads($pads, ['0-1' => $this->cornerTrace(), '0-2' => $other]));

        self::assertEquals(new Point2D(1, 4), $result->layers[1]['0-1'][0]);
    }

    /**
     * @return array<int, array{Point2D, Point2D}>
     */
    private function cornerPads(): array
    {
        return [0 => [new Point2D(0, 0), new Point2D(2, 4)], 1 => [new Point2D(5, 10), new Point2D(7, 12)]];
    }

    /**
     * Выходит вверх, сворачивает вправо, за площадкой снова вверх.
     *
     * @return list<Point2D>
     */
    private function cornerTrace(): array
    {
        return [new Point2D(1, 4), new Point2D(1, 5), new Point2D(6, 5), new Point2D(6, 10)];
    }

    /**
     * @param array<int, array{Point2D, Point2D}> $pads
     * @param array<string, list<Point2D>> $traces
     */
    private function ofPads(array $pads, array $traces): LayeredDrawing
    {
        return new LayeredDrawing(
            array_map(static fn (array $pad): Point2D => new Point2D(($pad[0]->x + $pad[1]->x) / 2, ($pad[0]->y + $pad[1]->y) / 2), $pads),
            $pads,
            [[], $traces],
        );
    }

    /**
     * @param array<string, list<Point2D>> $others
     */
    private function drawing(array $others): LayeredDrawing
    {
        $pads = [
            0 => [new Point2D(-1, -1), new Point2D(0, 1)],
            1 => [new Point2D(7, 6), new Point2D(9, 7)],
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
