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

final class RetainedKeepAllOverflowTest extends TestCase
{
    #[DataProvider('densities')]
    public function testKeepAllOverflowsItsCssBoxWithoutLosingWideCharacters(Density $density)
    {
        $view = new HtmlBuilder()->build('<p style="margin: 0; max-width: 6ch; word-break: keep-all">日本語の長い単語です</p>');
        $view->getRoot()->setMediaContext((new MediaContext(30, 6))->withDensity($density));
        $source = $view->getDocument()->saveHtml();
        $paragraph = $view->querySelector('p');
        $nativeText = $paragraph->firstChild;
        $tui = new Tui(null, $terminal = new VirtualTerminal(30, 6));
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $result = $view->getSession()->render();
            self::assertSame('keep-all', $result->getComputedStyle($paragraph)['word-break']);
            self::assertSame(48.0, $result->getBounds($paragraph)[0]->width);
            $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
            self::assertCount(1, $text);
            self::assertSame('日本語の長い単語です', $text[0]['text']);
            self::assertSame([0.0, 0.0, 160.0, 16.0], [$text[0]['x'], $text[0]['y'], $text[0]['width'], $text[0]['height']]);
            $screen = new ScreenBuffer(30, 6);
            $screen->write($terminal->getOutput());
            $lines = array_values(array_filter(array_map('rtrim', explode("\n", $screen->getScreen())), static fn (string $line): bool => '' !== $line));
            self::assertSame(['日本語の長い単語です'], $lines);
            self::assertSame(20, mb_strwidth($lines[0]));
            self::assertSame($source, $view->getDocument()->saveHtml());
            self::assertSame($nativeText, $paragraph->firstChild);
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
