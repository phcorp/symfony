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

final class RetainedFlexPaintingTest extends TestCase
{
    #[DataProvider('densities')]
    public function testTheWidthOfAGrowingItemOnlyStartsIt(Density $density)
    {
        $this->assertSame(['resume.pdf          Download'], $this->lines($density, '#a { width: 0; flex: 1 1 0% }'));
        $this->assertSame(['resume.pdf          Download'], $this->lines($density, '#a { width: 2ch; flex-grow: 1 }'), 'It grows past its width.');
        $this->assertSame(['resumeDownload'], $this->lines($density, '#a { width: 0; flex: 1 1 0%; max-width: 6ch }'), 'A max-width still bounds it.');
    }

    #[DataProvider('densities')]
    public function testFixedWidthsAndFlexBasesKeepTheirMarginsAndIntrinsicMinimums(Density $density)
    {
        $this->assertSame(['  ┌──────┐  Download', '  │resume.pdf', '  └──────┘'], $this->lines($density, '#a { width: 8ch; margin: 0 2ch; border: 1px solid }'));
        $this->assertSame(['  ┌──────────┐  Download', '  │resume.pdf│', '  └──────────┘'], $this->lines($density, '#a { flex: 0 1 8ch; margin: 0 2ch; border: 1px solid }'), 'An automatic minimum can expand an authored flex basis.');
        $this->assertSame(['   ┌──┐', 'a  │b │  c', '   └──┘'], $this->lines($density, '', '<p>a<span style="display: inline-block; width: 4ch; margin: 0 2ch; border: 1px solid">b</span>c</p>'));
        $this->assertSame(['Web     CSS'], $this->lines($density, 'ul { display: flex; list-style: none; margin: 0; padding: 0 } li { display: flex } li:first-child::after { content: ""; width: 3ch; margin: 0 1ch; background: red }', '<ul><li><a>Web</a></li><li><a>CSS</a></li></ul>'));
    }

    #[DataProvider('densities')]
    public function testNarrowBoxesKeepVisibleTextAndFlexItemMinimums(Density $density)
    {
        $this->assertSame([' ┌┐', 'x│yz', ' └┘'], $this->lines($density, '', '<p>x<span style="display: inline-block; width: 2ch; border: 1px solid">y</span>z</p>'));
        $this->assertSame(['┌┐', '│y', '└┘'], $this->lines($density, '', '<div style="width: 2ch; border: 1px solid">y</div>'), 'A block too.');
        $this->assertSame(['┌─┐┌─┐', '│y││y│', '└─┘└─┘'], $this->lines($density, '', '<div style="display: flex; width: 2ch"><div style="border: 1px solid">y</div><div style="border: 1px solid">y</div></div>'), 'Automatic minimums preserve both borders and the content.');
    }

    public static function densities(): iterable
    {
        yield 'spacious' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }

    private function lines(Density $density, string $css, ?string $html = null): array
    {
        $terminal = new VirtualTerminal(28, 5);
        $tui = new Tui(null, $terminal);
        $view = new HtmlBuilder()->build('<style>.row { display: flex } #b { flex: none } '.$css.'</style>'.($html ?? '<div class="row"><div id="a">resume.pdf</div><div id="b">Download</div></div>'));
        $view->getRoot()->setMediaContext(new MediaContext(28, 5)->withDensity($density));
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $buffer = new ScreenBuffer(28, 5);
            $buffer->write($terminal->consumeOutput());

            return array_values(array_filter(array_map(rtrim(...), explode("\n", $buffer->getScreen())), static fn (string $line) => '' !== $line));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }
}
