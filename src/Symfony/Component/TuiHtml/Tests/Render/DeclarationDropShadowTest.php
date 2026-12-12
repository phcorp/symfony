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
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class DeclarationDropShadowTest extends TestCase
{
    #[DataProvider('provideOriginalDeclarations')]
    public function testOriginalDropEffectsPaintWithoutReplacingTheirSourceOrReservingFlow(Density $density, string $declaration, bool $boxShadow)
    {
        $base = 'width:1ch;height:1lh;background:white;color:black;';
        $view = (new HtmlBuilder())->build('<div id="source" style="'.$base.$declaration.'">X</div><div id="after" style="height:1lh">Y</div>');
        $owner = $view->querySelector('#source');
        $renderer = new Renderer();
        $tui = new Tui(null, new VirtualTerminal(8, 5), null, null, $renderer);
        $view->mount($tui);
        try {
            $view->getRoot()->setMediaContext(new MediaContext(8, 5, ColorScheme::Dark, $density, false, false))->setDensity($density);
            $lines = $renderer->renderWidgetLines($view->getRoot(), new RenderContext(8, 5))->toArray();
            $screen = new ScreenBuffer(8, 5);
            $screen->write(implode("\r\n", $lines));
            $cells = $screen->getCells();
            self::assertSame('X', $cells[0][0]['char']);
            self::assertSame('Y', $cells[1][0]['char']);
            if ($boxShadow) {
                self::assertSame([0, 0, 255], self::background($cells[1][3] ?? []));
                self::assertSame([255, 0, 0], self::background($cells[2][5] ?? []));
            } else {
                self::assertSame([100, 89, 69], self::background($cells[1][2] ?? []));
                self::assertSame([255, 255, 239], self::background($cells[0][0]));
            }
            $result = $view->getSession()->render();
            $bounds = $result->getBounds($owner)[0];
            self::assertSame([0.0, 0.0, 8.0, 16.0], [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
            self::assertSame(16.0, $result->getBounds($view->querySelector('#after'))[0]->y);
            $context = $view->getSession()->getContext();
            self::assertSame([64.0, 80.0, 8.0, 16.0], [$context->width, $context->height, $context->textMeasurer->cellWidth, $context->textMeasurer->cellHeight]);
            self::assertSame($owner, $view->querySelector('#source'));
            self::assertSame($base.$declaration, $owner->getAttribute('style'));
            $drops = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'push-drop-shadow' === $operation['type']));
            self::assertCount(1, $drops);
            self::assertSame([16.0, 16.0], [$drops[0]['x'], $drops[0]['y']]);
            $boxes = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'box-shadow' === $operation['type']));
            self::assertCount($boxShadow ? 1 : 0, $boxes);
            if ($boxShadow) {
                self::assertSame(24.0, $boxes[0]['layers'][0]['x']);
            }

            $owner->setAttribute('style', $base.'filter:none'.($boxShadow ? ';box-shadow:3ch 1 blue' : ''));
            $view->getSession()->invalidate();
            $withoutDrop = new ScreenBuffer(8, 5);
            $withoutDrop->write(implode("\r\n", $renderer->renderWidgetLines($view->getRoot(), new RenderContext(8, 5))->toArray()));
            $withoutCells = $withoutDrop->getCells();
            self::assertNull(self::background($withoutCells[$boxShadow ? 2 : 1][$boxShadow ? 5 : 2] ?? []));
            if ($boxShadow) {
                self::assertSame([0, 0, 255], self::background($withoutCells[1][3]));
            }
            self::assertSame($owner, $view->querySelector('#source'));
            self::assertSame('X', $withoutCells[0][0]['char']);
            self::assertSame('Y', $withoutCells[1][0]['char']);
            self::assertSame(16.0, $view->getSession()->render()->getBounds($view->querySelector('#after'))[0]->y);
        } finally {
            $view->unmount();
        }
    }

    public static function provideOriginalDeclarations(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            yield $density->value.' filtered drop' => [$density, 'filter:drop-shadow(2ch 1 red) sepia(1)', false];
            yield $density->value.' separate box and drop' => [$density, 'filter:drop-shadow(2ch 1 red);box-shadow:3ch 1 blue', true];
        }
    }

    private static function background(array $cell): ?array
    {
        return preg_match('/48;2;(\d+);(\d+);(\d+)/', $cell['style'] ?? '', $match) ? [(int) $match[1], (int) $match[2], (int) $match[3]] : null;
    }
}
