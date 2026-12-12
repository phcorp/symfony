<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Html;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class RetainedBoxShadowLayoutTest extends TestCase
{
    #[DataProvider('densities')]
    public function testSpreadPaintsOutsideTheBoxWithoutReservingTextSpace(Density $density)
    {
        $html = '<p style="width: 5ch; margin: 0; box-shadow: 1ch 0 0 1ch #ff0000">ab cd</p>';
        $terminal = new VirtualTerminal(10, 5);
        $tui = new Tui(null, $terminal);
        $view = (new HtmlBuilder())->build($html)->mount($tui);
        $view->getRoot()->setMediaContext(new MediaContext(10, 5)->withDensity($density))->setDensity($density);
        $screen = new ScreenBuffer(10, 5);
        $lines = static function () use ($terminal, $screen): array {
            $screen->write($terminal->consumeOutput());
            $lines = [];
            foreach ($screen->getCells() as $row) {
                $line = '';
                foreach ($row as $cell) {
                    $line .= ' ' === $cell['char'] && str_contains($cell['style'], '48;2;255;0;0') ? '#' : $cell['char'];
                }
                $lines[] = rtrim($line);
            }

            return array_values(array_filter($lines, static fn (string $line): bool => '' !== $line));
        };
        try {
            $tui->start();
            $tui->processRender();
            self::assertSame(['ab cd##', '#######'], $lines());
            $paragraph = $view->querySelector('p');
            $result = $view->getSession()->render();
            $bounds = $result->getBounds($paragraph)[0];
            self::assertSame([0.0, 0.0, 40.0, 16.0], [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
            $shadows = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'box-shadow' === $operation['type']));
            self::assertCount(1, $shadows);
            self::assertSame([8.0, 0.0, 0.0, 8.0], [$shadows[0]['layers'][0]['x'], $shadows[0]['layers'][0]['y'], $shadows[0]['layers'][0]['blur'], $shadows[0]['layers'][0]['spread']]);
            $paragraph->setAttribute('style', 'width:5ch;margin:0;box-shadow:none');
            $view->getSession()->invalidate();
            $tui->requestRender();
            $tui->processRender();
            self::assertSame(['ab cd'], $lines());
            $after = $view->getSession()->render();
            self::assertEquals($bounds, $after->getBounds($paragraph)[0]);
            self::assertSame([], array_values(array_filter($after->getDisplayList()->getOperations(), static fn (array $operation): bool => 'box-shadow' === $operation['type'])));
            self::assertSame($paragraph, $view->querySelector('p'));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function densities(): iterable
    {
        yield 'spacious' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }
}
