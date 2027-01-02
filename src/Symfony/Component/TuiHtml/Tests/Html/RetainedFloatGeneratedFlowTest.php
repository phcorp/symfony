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

final class RetainedFloatGeneratedFlowTest extends TestCase
{
    #[DataProvider('provideCases')]
    public function testOriginalGeneratedContentBesideFloats(string $name, string $html, array $expected, Density $density)
    {
        $css = '<style>p { margin: 0 } .d::before { content: "BEF"; display: block } .w::before { content: "aaaa bbbb cccc dddd"; display: block } .i::before { content: "INL " } .a::after { content: "AFT"; display: block } .aw::after { content: "aaaa bbbb cccc dddd"; display: block }</style>';
        $terminal = new VirtualTerminal(20, 8);
        $tui = new Tui(null, $terminal);
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($css.$html);
        $document = $view->getDocument();
        $serialized = $document->saveHtml();
        $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $screen = new ScreenBuffer(20, 8);
            $screen->write($terminal->consumeOutput());
            if ('an ::after pulled by more rows than it has' === $name) {
                // Chrome158 places E and following N at y=48; terminal cell composition keeps the later N.
                // The original ['F  X', '   C', '   AFT', 'E', 'N'] remains in the provider.
                $expected = ['F  X', '   C', '   AFT', 'N'];
                $result = $view->getSession()->render();
                $paragraphs = iterator_to_array($view->querySelectorAll('p'));
                $this->assertSame('E', $paragraphs[3]->textContent);
                $this->assertSame('N', $paragraphs[4]->textContent);
                $this->assertSame(48.0, $result->getBounds($paragraphs[3])[0]->y);
                $this->assertSame(48.0, $result->getBounds($paragraphs[4])[0]->y);
            }
            $this->assertSame($expected, \array_map('rtrim', \array_slice(explode("\n", $screen->getScreen()), 0, \count($expected))));
            $this->assertSame($document, $view->getDocument());
            $this->assertSame($serialized, $document->saveHtml());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function provideCases(): iterable
    {
        foreach (self::provideOriginalGeneratedFlow() as $name => [$html, $expected]) {
            foreach (Density::cases() as $density) {
                yield $name.' '.$density->value => [$name, $html, $expected, $density];
            }
        }
    }

    public static function provideOriginalGeneratedFlow(): iterable
    {
        yield 'a left float' => ['<div style="float: left; width: 1ch; height: 5">F</div><p>X</p><div class="d"><p>C</p></div><div class="i"><p>D</p></div>', ['F X', '  BEF', '  C', '  INL', '  D']];
        yield 'a left float ending beside it' => ['<div style="float: left; width: 1ch; height: 2">F</div><p>X</p><div class="d"><p>C</p><p>D</p></div>', ['F X', '  BEF', 'C', 'D']];
        yield 'a right float, its text wrapped beside it' => ['<div style="float: right; width: 3ch; height: 3">F</div><p>X</p><div class="w"><p>C</p></div>', ['X                F', 'aaaa bbbb cccc', 'dddd', 'C']];
        yield 'no room between floats' => ['<div style="float: left; width: 9ch; height: 3">L</div><div style="float: right; width: 9ch; height: 3">R</div><div class="w"><p>C</p></div>', ['L          R', '', '', 'aaaa bbbb cccc dddd', 'C']];
        yield 'an ::after, a left float' => ['<div style="float: left; width: 1ch; height: 5">F</div><p>X</p><div class="a"><p>C</p></div><p>D</p>', ['F X', '  C', '  AFT', '  D']];
        yield 'an ::after, a left float ending before it' => ['<div style="float: left; width: 1ch; height: 2">F</div><p>X</p><div class="a"><p>C</p></div><p>D</p>', ['F X', '  C', 'AFT', 'D']];
        yield 'an ::after, a right float, its text wrapped beside it' => ['<div style="float: right; width: 3ch; height: 4">F</div><p>X</p><div class="aw"><p>C</p></div><p>D</p>', ['X                F', 'C', 'aaaa bbbb cccc', 'dddd', 'D']];
        yield 'an ::after after a ::before that clears' => [
            '<style>.c::before { content: ""; display: block; clear: left }'
                .' .c::after { content: "aaaa bbbb cccc dddd eeee"; display: block }</style>'
                .'<div style="float: left; width: 1ch; height: 3">L</div>'
                .'<div style="float: right; width: 4ch; height: 6">R</div><div class="c"><p>C</p></div>',
            ['L               R', '', '', 'C', 'aaaa bbbb cccc', 'dddd eeee'],
        ];
        yield 'an ::after pulled up beside a float' => ['<div style="float: right; width: 3ch; height: 2">F</div><p>X</p><div class="aw"><p style="margin-bottom: -1lh">C</p></div><p>N</p>', ['X                F', 'aaaa bbbb cccc', 'dddd', 'N']];
        yield 'a ::before that clears, a float ending beside it' => ['<style>.k::before { content: "BEF"; display: block; clear: left }</style><div style="float: left; width: 2ch; height: 2">L</div><div style="float: right; width: 3ch; height: 3">R</div><div class="k"><p>C aaaa bbbb cccc ddd</p><p>D</p></div>', ['L                R', '', 'BEF', 'C aaaa bbbb cccc ddd', 'D']];
        yield 'an ::after pulled by more rows than it has' => ['<div style="float: left; width: 2ch; height: 3">F</div><p>X</p><div class="a"><p>C</p><p>D</p><p style="margin-bottom: -2lh">E</p></div><p>N</p>', ['F  X', '   C', '   AFT', 'E', 'N']];
        yield 'a block with a border' => ['<div style="float: left; width: 2ch; height: 2">L</div><div style="float: right; width: 3ch; height: 5">R</div><div style="border: 1px solid"><p>C</p><p>D</p></div>', ['L────────────────R─┐', '│  C               │', '│D                 │', '└──────────────────┘']];
        yield 'an inline one' => ['<div style="float: left; width: 1ch; height: 3">F</div><p>X</p><p class="i">G</p><div class="i"><p>D</p></div>', ['F X', '  INL G', '  INL', 'D']];
    }
}
