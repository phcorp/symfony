<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Render;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot;

final class TextOriginTest extends TestCase
{
    #[DataProvider('origins')]
    public function testTextOriginsIgnoreOnlyMachinePrecisionNoiseAtCellBoundaries(Density $density, float $x, float $y, array $expected)
    {
        $operation = ['type' => 'text', 'x' => $x, 'y' => $y, 'width' => 16.0, 'height' => 16.0, 'text' => 'Hi', 'color' => '#ffffff'];
        $list = new DisplayList([$operation]);
        $before = $list->getOperations();
        $renderer = new DisplayListRenderer(new TerminalTextMeasurer(), new MediaContext(3, 2)->withDensity($density));
        $cells = TerminalCellSnapshot::normalize(implode("\r\n", $renderer->render($list, 3, 2)), 3, 2);
        $grid = [];
        for ($row = 0; $row < 2; ++$row) {
            $line = '';
            for ($column = 0; $column < 3; ++$column) {
                $line .= $cells[$row][$column][0] ?? ' ';
            }
            $grid[] = $line;
        }
        self::assertSame($expected, $grid);
        self::assertSame($before, $list->getOperations());
    }

    public static function origins(): iterable
    {
        $cases = [
            [8.0 - 8 * \PHP_FLOAT_EPSILON, 0.0, [' Hi', '   ']],
            [8.0 - 1e-8, 0.0, ['Hi ', '   ']],
            [-8.0 - 8 * \PHP_FLOAT_EPSILON, 0.0, ['i  ', '   ']],
            [-8.0 - 1e-8, 0.0, ['   ', '   ']],
            [0.0, 16.0 - 16 * \PHP_FLOAT_EPSILON, ['   ', 'Hi ']],
            [0.0, 16.0 - 1e-8, ['Hi ', '   ']],
        ];
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ($cases as $index => $case) {
                yield $density->value.' '.$index => [$density, ...$case];
            }
        }
    }
}
