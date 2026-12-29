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

final class RetainedInlineClearApplicabilityTest extends TestCase
{
    #[DataProvider('provideCases')]
    public function testNonFloatingInlineClearAndFloatingCounterparts(string $display, string $side, string $float, Density $density)
    {
        $html = '<div style="float:'.$side.';width:2ch;height:3">F</div><span id="subject" style="display:'.$display.';float:'.$float.';clear:both;width:5ch;height:1;vertical-align:top">S</span>';
        $terminal = new VirtualTerminal(20, 6);
        $tui = new Tui(null, $terminal);
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
        $document = $view->getDocument();
        $source = $document->saveHtml();
        $subject = $view->getById('subject');
        $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $screen = new ScreenBuffer(20, 6);
            $screen->write($terminal->consumeOutput());
            $actual = \array_map('rtrim', explode("\n", $screen->getScreen()));
            if ('none' === $float) {
                $expected = 'left' === $side ? ['F  S'] : ['S                 F'];
            } else {
                $expected = 'left' === $side ? ['F', '', '', 'S'] : ['                  F', '', '', '               S'];
            }
            $this->assertSame($expected, $actual);
            $this->assertSame('both', $view->getSession()->render()->getComputedStyle($subject)['clear']);
            $this->assertSame($document, $view->getDocument());
            $this->assertSame($source, $document->saveHtml());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function provideCases(): iterable
    {
        foreach (['inline', 'inline-block', 'inline-flex', 'inline-grid', 'inline-table', 'ruby'] as $display) {
            foreach (['left', 'right'] as $side) {
                foreach (['none', $side] as $float) {
                    foreach (Density::cases() as $density) {
                        yield implode('-', [$display, $side, $float, $density->value]) => [$display, $side, $float, $density];
                    }
                }
            }
        }
    }
}
