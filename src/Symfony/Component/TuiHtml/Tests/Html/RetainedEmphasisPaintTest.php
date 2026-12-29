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
use Symfony\Component\TuiHtml\Tests\DataProvider\DensitiesTrait;

final class RetainedEmphasisPaintTest extends TestCase
{
    use DensitiesTrait;

    private Density $density;

    #[DataProvider('densities')]
    public function testMarksAreOverEachCharacterButTheSpacesAndThePunctuation(Density $density)
    {
        $this->density = $density;
        $this->assertSame(['   ●● ●●●●', 'It is very, sure.'], $this->render('<p>It <em style="text-emphasis: filled circle">is very</em>, sure.</p>'));
        $this->assertSame(['  ◦◦', 'a do b'], $this->render('<p>a <span style="text-emphasis-style: open dot">do</span> b</p>'));
    }

    #[DataProvider('densities')]
    public function testUnderAStringAndInheritance(Density $density)
    {
        $this->density = $density;
        $this->assertSame(['ab cd', '** **'], $this->render('<p style="text-emphasis: \'*\'; text-emphasis-position: under">ab <span>cd</span></p>'), 'Under the line, inherited by the span.');
        $this->assertSame(['xy'], $this->render('<p style="text-emphasis: dot"><span style="text-emphasis: none">xy</span></p>'), 'none turns them off.');
    }

    #[DataProvider('densities')]
    public function testTheMarksOfWideCharacters(Density $density)
    {
        $this->density = $density;
        $this->assertSame(['﹅﹅', '日本'], $this->render('<p style="text-emphasis: sesame">日本</p>'), 'A sesame is as wide as the character.');
        $this->assertSame(['● ●', '日本'], $this->render('<p style="text-emphasis: circle">日本</p>'), 'A narrower mark in its first column, a half one not being drawn.');
    }

    #[DataProvider('densities')]
    public function testTheShorthandOfAnElementWinsOverTheLonghandsItInherits(Density $density)
    {
        $this->density = $density;
        $this->assertSame(['••', 'ab cd'], $this->render('<style>.s { text-emphasis-style: dot } .s em { text-emphasis: none }</style><p class="s">ab <em>cd</em></p>'));
        $this->assertSame(['   •', 'ab c'], $this->render('<style>.c { text-emphasis-color: blue } .c i { text-emphasis: dot }</style><p class="c">ab <i>c</i></p>'));
    }

    #[DataProvider('densities')]
    public function testExplicitEmergencyWrappingPreservesEveryEmphasisMark(Density $density)
    {
        $this->density = $density;
        $this->assertSame(['••••••••••', 'abcdefghij'], $this->render('<p style="width: 6ch; text-emphasis: dot">abcdefghij</p>'));
        $this->assertSame(['••••••', 'abcdef', '••••', 'ghij'], $this->render('<p style="width: 6ch; text-emphasis: dot; overflow-wrap: break-word">abcdefghij</p>'));
    }

    #[DataProvider('densities')]
    public function testBrokenImageAlternativeReceivesEmphasis(Density $density)
    {
        $this->density = $density;
        $this->assertSame(['•  ••••', 'x  picy'], $this->render('<p style="text-emphasis: dot">x<img alt="pic">y</p>'));
    }

    #[DataProvider('densities')]
    public function testSpacingDoesNotMoveMarksIntoTheInsertedGap(Density $density)
    {
        $this->density = $density;
        $this->assertSame(['•  •', 'a  b'], $this->render('<p style="letter-spacing: 2ch; text-emphasis: dot">ab</p>'));
        $this->assertSame(['•   •', 'a   b'], $this->render('<p style="word-spacing: 2ch; text-emphasis: dot">a b</p>'));
        $this->assertSame(['●   ●', '中  a'], $this->render('<p style="letter-spacing: 2ch; text-emphasis: circle">中a</p>'));
    }

    #[DataProvider('densities')]
    public function testRubyAnnotationRemainsVisibleBelowItsEmphasis(Density $density)
    {
        $this->density = $density;
        // Like Chrome, the annotation wider than its base overhangs the text after it
        $this->assertSame([' •', 'kan•', '漢字'], $this->render('<p style="text-emphasis: dot"><ruby>漢<rt>kan</rt></ruby>字</p>'));
    }

    private function render(string $html): array
    {
        $terminal = new VirtualTerminal(30, 6);
        $tui = new Tui(null, $terminal);
        $view = new HtmlBuilder()->build('<style>p { margin: 0 }</style>'.$html);
        $view->getRoot()->setMediaContext(new MediaContext()->withDensity($this->density));
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $buffer = new ScreenBuffer(30, 6);
            $buffer->write($terminal->consumeOutput());

            return array_values(array_filter(\array_map('rtrim', explode("\n", $buffer->getScreen())), static fn (string $line) => '' !== $line));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }
}
