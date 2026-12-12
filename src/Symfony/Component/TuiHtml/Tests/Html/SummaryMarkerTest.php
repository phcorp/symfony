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
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class SummaryMarkerTest extends TestCase
{
    private ?MediaContext $media = null;

    #[DataProvider('profiles')]
    public function testTheSummaryIsStyledLikeAnElement(Density $density, int $scale)
    {
        $this->media = new MediaContext(40, 5)->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale));
        $header = $this->header('<style>.faq summary { color: #ff0000 }</style><details class="faq" id="d"><summary>Question</summary><p>Answer</p></details>');
        $this->assertSame('▸ Question', AnsiUtils::stripAnsiCodes($header));
        $this->assertStringContainsString('38;2;255;0;0m', $header);
    }

    #[DataProvider('profiles')]
    public function testListStyleNoneHidesTheMarker(Density $density, int $scale)
    {
        $this->media = new MediaContext(40, 5)->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale));
        $this->assertSame('Question', AnsiUtils::stripAnsiCodes($this->header('<style>summary { list-style: none }</style><details id="d"><summary>Question</summary></details>')));
        $this->assertSame('▸ Question', AnsiUtils::stripAnsiCodes($this->header('<style>summary::-webkit-details-marker { display: none }</style><details id="d"><summary>Question</summary></details>')));
    }

    #[DataProvider('profiles')]
    public function testTheMarkerContent(Density $density, int $scale)
    {
        $this->media = new MediaContext(40, 5)->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale));
        $css = '<style>summary::marker { content: "+ " } details[open] > summary::marker { content: "− " }</style>';
        $this->assertSame('+ Question', AnsiUtils::stripAnsiCodes($this->header($css.'<details id="d"><summary>Question</summary></details>')));
        $this->assertSame('− Question', AnsiUtils::stripAnsiCodes($this->header($css.'<details id="d" open><summary>Question</summary><p>a</p></details>')), 'Open: the open marker.');
    }

    public static function profiles(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ([1, 2] as $scale) {
                yield $density->value.' '.$scale => [$density, $scale];
            }
        }
    }

    private function header(string $html): string
    {
        $view = new HtmlBuilder()->build($html);
        $tui = new Tui(null, new VirtualTerminal(40, 5));
        if (null !== $this->media) {
            $view->getRoot()->setMediaContext($this->media);
        }
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $cache = $view->getRoot()->getCurrentRenderCache();
            self::assertNotNull($cache);

            $line = rtrim($cache->getLine(0));
            $reference = json_decode(file_get_contents(__DIR__.'/../Fixtures/SummaryMarkerNativeCases.json'), true, 512, \JSON_THROW_ON_ERROR);
            $case = array_search($html, array_column($reference['cases'], 'source'), true);
            self::assertNotFalse($case);
            $rects = $reference['cases'][$case]['rects'];
            self::assertSame($rects[1][0] > $rects[0][0], !str_starts_with(AnsiUtils::stripAnsiCodes($line), 'Question'));

            return $line;
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }
}
