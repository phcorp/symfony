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
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class LoadedImageEmphasisPaintTest extends TestCase
{
    #[DataProvider('densities')]
    #[RequiresPhpExtension('gd')]
    public function testLoadedImagesDoNotRenderOrEmphasizeTheirTextAlternative(Density $density)
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"><rect width="16" height="16" fill="red"/></svg>';
        $view = new HtmlBuilder()->build('<style>p{margin:0;text-emphasis:dot}</style><p>x<img id="image" alt="pic" src="data:image/svg+xml,'.rawurlencode($svg).'">y</p>');
        $view->getRoot()->setMediaContext((new MediaContext(10, 6))->withDensity($density));
        $tui = new Tui(null, $terminal = new VirtualTerminal(10, 6));
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $marks = array_values(array_filter($view->getSession()->render()->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type'] && '•' === $operation['text']));
            self::assertCount(2, $marks);
            self::assertSame([0.0, 24.0], array_column($marks, 'x'));
            $operations = $view->getSession()->render()->getDisplayList()->getOperations();
            self::assertCount(1, array_filter($operations, static fn (array $operation): bool => 'svg' === $operation['type']));
            self::assertSame('pic', $view->getSession()->getDocument()->getElementById('image')->getAttribute('alt'));
            $screen = new ScreenBuffer(10, 6);
            $screen->write($terminal->getOutput());
            self::assertSame('•▀▀•', rtrim(explode("\n", $screen->getScreen())[0]));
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
