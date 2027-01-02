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
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedGeneratedClearMarginTest extends TestCase
{
    #[DataProvider('provideCases')]
    public function testOriginalGeneratedBeforeClearsWithoutLeakingItsChildMargin(string $html, int $row, string $line, bool $logo, Density $density)
    {
        $terminal = new VirtualTerminal(20, 14);
        $tui = new Tui(null, $terminal);
        $style = '<style>.c::before { content: ""; display: block; clear: both } p { margin: 0 }</style>';
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($style.$html);
        $document = $view->getDocument();
        $source = $document->saveHtml();
        $paragraphs = iterator_to_array($view->querySelectorAll('p'));
        $cleared = $paragraphs[\count($paragraphs) - 1];
        $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $screen = new ScreenBuffer(20, 14);
            $screen->write($terminal->consumeOutput());
            $lines = \array_map('rtrim', explode("\n", $screen->getScreen()));
            $this->assertSame($line, $lines[$row]);
            $this->assertSame($row * 16.0, $view->getSession()->render()->getBounds($cleared)[0]->y);
            if ($logo) {
                $this->assertSame('[logo]', $lines[0]);
            }
            $this->assertSame($document, $view->getDocument());
            $this->assertSame($source, $document->saveHtml());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function provideCases(): iterable
    {
        $cases = [
            ['<div style="float: left; width: 5ch; height: 2">F</div><p style="margin-bottom: 3">x</p><div class="c"><p style="margin-top: 3">cleared</p></div>', 4, 'cleared', false],
            ['<div style="float: left; width: 5ch; height: 2">F</div><p style="margin-bottom: 3">x</p><section><div class="c"><p style="margin-top: 3">cleared</p></div></section>', 4, 'cleared', false],
            ['<div style="float: left; width: 5ch; height: 2">F</div><p style="margin-bottom: 3">x</p><section style="padding-left: 1ch"><div class="c"><p style="margin-top: 3">cleared</p></div></section>', 4, ' cleared', false],
            ['<div><span style="float: left; height: 1">[logo]</span></div><div class="c"><p style="margin-top: 2">cleared</p></div>', 3, 'cleared', true],
            ['<div style="float: left; width: 5ch; height: 8">F</div><p style="margin-bottom: 3">x</p><div class="c"><p style="margin-top: 3">cleared</p></div>', 11, 'cleared', false],
        ];
        foreach ($cases as $index => [$html, $row, $line, $logo]) {
            foreach (Density::cases() as $density) {
                yield $index.' '.$density->value => [$html, $row, $line, $logo, $density];
            }
        }
    }
}
