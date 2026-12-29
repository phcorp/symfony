<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Widget;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Html\HtmlView;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedRichTextFeaturesTest extends TestCase
{
    private array $mounted = [];

    protected function tearDown(): void
    {
        foreach ($this->mounted as [$view, $tui]) {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('provideDensities')]
    public function testAuthorCssKeepsPriorityOverTheNodeUserAgentFormattingPolicy(Density $density)
    {
        $view = self::view('<style>#owner{color:blue;padding:0}#bold{font-weight:500;font-style:normal}</style><main id="owner">a <b id="bold">bold</b></main>', $density);
        self::draw($view, 20, 2);
        $session = $view->getSession();
        $owner = $view->getById('owner');
        $bold = $view->getById('bold');
        $source = $view->getDocument()->saveHtml();
        $session->setUserAgentStyle($owner, ['color' => 'red', 'padding' => '1lh 1ch']);
        $session->setUserAgentStyle($bold, ['font-weight' => 'normal', 'font-style' => 'italic']);
        $result = $session->render();
        $this->assertSame(['blue', '0', '500', 'normal'], [$result->getComputedStyle($owner)['color'], $result->getComputedStyle($owner)['padding-top'], $result->getComputedStyle($bold)['font-weight'], $result->getComputedStyle($bold)['font-style']]);
        $this->assertSame($source, $view->getDocument()->saveHtml());
    }

    #[DataProvider('provideDensities')]
    public function testRubyAnnotationsAreDrawnOverTheirBases(Density $density)
    {
        $ruby = '<ruby>東<rp>(</rp><rt>とう</rt><rp>)</rp></ruby>';
        $view = self::view('a '.$ruby.' b', $density);
        // Like Chrome, the annotation wider than its base overhangs the spaces beside it
        $this->assertSame([' とう', 'a 東 b'], self::draw($view, 20, 5));
        // The literal rp source is retained; this does not restore the formatted-string getter.
        $this->assertSame('a 東(とう) b', $view->getDocument()->body->textContent);
        $owner = $view->querySelector('ruby');
        $owner->setAttribute('style', 'ruby-position:under;ruby-align:start');
        // and a start-aligned one the text after it
        $this->assertSame(['a 東  b', '  とう'], self::draw($view, 20, 5));
        $this->assertSame($owner, $view->querySelector('ruby'));
        $view = self::view('one two <ruby>漢字<rp>(</rp><rt>kanji</rt><rp>)</rp></ruby>', $density);
        $this->assertSame(['one two', 'kanji', '漢字'], self::draw($view, 9, 5));
        // Explicit caller policy corresponding to the old truncateLines constructor, not viewport inference.
        $view = self::view('<style>ruby,rt,rp{display:inline}</style>'.$ruby, $density);
        $this->assertSame(['東(とう)'], self::draw($view, 20, 1));
    }

    #[DataProvider('provideDensities')]
    public function testRubyAnnotationsFollowTheAlignedBases(Density $density)
    {
        $view = self::view('<div id="box" style="display:inline-block;max-width:100%;text-align:center">a <ruby>東<rt>to</rt></ruby> b c<br>longer line here</div>', $density);
        $this->assertSame(['      to', '    a 東 b c', 'longer line here'], self::draw($view, 20, 5));
        $view->getById('box')->setAttribute('style', 'display:inline-block;max-width:100%;text-align:right');
        $this->assertSame(['          to', '        a 東 b c', 'longer line here'], self::draw($view, 20, 5));
        $view = self::view('<div style="text-align:justify">a b <ruby>東<rt>to</rt></ruby> c d e f g h</div>', $density);
        $lines = self::draw($view, 14, 5);
        $prefix = mb_strstr($lines[1], '東', true);
        $this->assertNotFalse($prefix);
        $this->assertSame(14, AnsiUtils::visibleWidth($lines[1]));
        $this->assertSame(mb_strwidth($prefix), \strlen($lines[0]) - \strlen(ltrim($lines[0])));
    }

    #[DataProvider('provideDensities')]
    public function testExplicitRubyBasesStayOnOneLineUnderTheirAnnotations(Density $density)
    {
        // Like Chrome, the rb elements share the first annotation, and the second one, without bases, stands beside it
        $view = self::view('a <ruby><rb>今</rb><rb>日</rb><rt>こん</rt><rt>にち</rt></ruby> b', $density);
        $this->assertSame(['  こんにち', 'a 今日     b'], self::draw($view, 20, 5));
    }

    #[DataProvider('provideDensities')]
    public function testPreservesWhitespace(Density $density)
    {
        $view = self::view('<div id="box" style="white-space:pre">  a'."\n".'    b</div>', $density);
        $this->assertSame("  a\n    b", implode("\n", self::draw($view, 20, 5)));
        $view->getById('box')->setAttribute('style', 'white-space:pre-line');
        $this->assertSame("a\nb", implode("\n", self::draw($view, 20, 5)));
        $this->assertSame("  a\n    b", $view->getById('box')->textContent);
        $view = self::view('<div style="white-space:pre-line">a <b> b '."\n".'</b>  c</div>', $density);
        $this->assertSame("a b\nc", implode("\n", self::draw($view, 20, 5)));
    }

    #[DataProvider('provideDensities')]
    public function testLineGapAndLetterSpacing(Density $density)
    {
        $view = self::view('<div id="box" style="line-height:2;letter-spacing:1ch;margin-bottom:-1rlh">ab cd</div>', $density);
        // Old lineGap means rows BETWEEN lines: this explicit CSS recipe compensates the final line box.
        $this->assertSame(['a b   c d'], self::draw($view, 20, 10));
        $this->assertSame('ab cd', $view->getById('box')->textContent);
        $this->assertSame(['a b', '', 'c d'], self::draw($view, 4, 10));
    }

    #[DataProvider('provideDensities')]
    public function testOrdinaryCssLineHeightRetainsItsFinalLineBox(Density $density)
    {
        $view = self::view('<div style="line-height:2;letter-spacing:1ch">ab cd</div>', $density);
        $this->assertSame(['a b', '', 'c d', ''], self::draw($view, 4, 10));
        foreach (['' => 64.0, ';margin-bottom:-1rlh' => 48.0] as $policy => $afterY) {
            $view = self::view('<div style="line-height:2;letter-spacing:1ch'.$policy.'">ab cd</div><div id="after">After</div>', $density);
            self::draw($view, 4, 10);
            $this->assertSame($afterY, $view->getSession()->render()->getBounds($view->getById('after'))[0]->y);
        }
    }

    #[DataProvider('provideFloatRows')]
    public function testALineBesideAFloatIsAlignedByItsCellsThatShow(string $content, string $expected, bool $background, Density $density)
    {
        $html = '<div id="owner" style="width:20ch;text-align:right"><div id="float" style="float:right;width:3ch;height:1lh"></div>'.$content.'</div>';
        [$view, $screen] = $this->mount($html, $density);
        $cells = $screen->getCells()[0];
        $this->assertSame($expected, implode('', array_column($cells, 'char')));
        $this->assertSame(160.0, $view->getSession()->render()->getBounds($view->getById('owner'))[0]->width);
        $this->assertSame(24.0, $view->getSession()->render()->getBounds($view->getById('float'))[0]->width);
        foreach ([14, 15] as $column) {
            $this->assertSame($background, null !== TerminalCellSnapshot::sgrState($cells[$column]['style'])['bg']);
        }
    }

    #[DataProvider('provideDensities')]
    public function testAnEmptyBoldElementHasNoGlyphOrArea(Density $density)
    {
        $view = self::view('<div id="owner" style="width:20ch;text-align:right"><div id="float" style="float:right;width:3ch;height:1lh"></div><b></b></div>', $density);
        $source = $view->getDocument()->saveHtml();
        self::draw($view, 20, 5);
        $result = $view->getSession()->render();
        $this->assertSame('', $view->querySelector('b')->textContent);
        $this->assertSame([], array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type'])));
        $this->assertSame('700', $result->getComputedStyle($view->querySelector('b'))['font-weight']);
        $this->assertSame(0.0, array_reduce($result->getBounds($view->querySelector('b')), static fn (float $area, \Symfony\Component\HtmlRenderer\Geometry\Rect $bound): float => $area + $bound->width * $bound->height, 0.0));
        $this->assertSame(160.0, $result->getBounds($view->getById('owner'))[0]->width);
        $this->assertSame(24.0, $result->getBounds($view->getById('float'))[0]->width);
        $this->assertSame($source, $view->getDocument()->saveHtml());
    }

    public static function provideDensities(): iterable
    {
        yield [Density::Regular];
        yield [Density::Condensed];
    }

    public static function provideFloatRows(): iterable
    {
        foreach (Density::cases() as $density) {
            yield $density->value.' bold' => ['ab <b>cd </b>', '           ab cd    ', false, $density];
            yield $density->value.' foreground' => ['ab <span style="color:red">cd  </span>', '           ab cd    ', false, $density];
            yield $density->value.' painted spaces' => ['ab <span style="background:red;white-space:pre">cd  </span>', '         ab cd      ', true, $density];
        }
    }

    private static function view(string $html, Density $density): HtmlView
    {
        $view = new HtmlBuilder()->build($html);
        $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));

        return $view;
    }

    private static function draw(HtmlView $view, int $columns, int $rows): array
    {
        $source = $view->getDocument()->saveHtml();
        $output = $view->getRoot()->render(new RenderContext($columns, $rows));
        self::assertSame($source, $view->getDocument()->saveHtml());

        return \array_map(static fn (string $line): string => rtrim(AnsiUtils::stripAnsiCodes($line)), $output);
    }

    private function mount(string $html, Density $density): array
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
        $view->getRoot()->setMediaContext(new MediaContext(ColorScheme::Dark, $density, false, false, false, new CellSize(8, 16)));
        $tui = new Tui(null, $terminal = new VirtualTerminal(20, 5));
        $view->mount($tui);
        $this->mounted[] = [$view, $tui];
        $source = $view->getDocument()->saveHtml();
        $tui->start();
        $tui->processRender();
        $screen = new ScreenBuffer(20, 5);
        $screen->write($terminal->consumeOutput());
        $this->assertSame($source, $view->getDocument()->saveHtml());

        return [$view, $screen];
    }
}
