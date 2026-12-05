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
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedFontBindingsTest extends TestCase
{
    private array $mounted = [];

    #[DataProvider('densities')]
    public function testRegisteredFontVariableAndProgrammaticStylesReachTheNativeFontPainter(Density $density)
    {
        [$view, $tui, $terminal] = $this->mount('<!DOCTYPE html><p id="p">Text</p>', $density);
        $style = $view->getDocument()->createElement('style');
        $style->textContent = '@property --weight { syntax:"<number>"; inherits:false; initial-value:700 } p{font-weight:var(--weight);font-style:italic;font-family:slant}';
        $view->getDocument()->head->appendChild($style);
        $view->getSession()->invalidate();
        $tui->requestRender();
        $tui->processRender();
        $paragraph = $view->getById('p');
        $computed = $view->getSession()->render()->getComputedStyle($paragraph);
        self::assertSame('700', $computed['font-weight']);
        self::assertSame('italic', $computed['font-style']);
        self::assertSame('slant', $computed['font-family']);
        self::assertSame('@property --weight { syntax:"<number>"; inherits:false; initial-value:700 } p{font-weight:var(--weight);font-style:italic;font-family:slant}', $style->textContent);
        $cells = TerminalCellSnapshot::normalize($terminal->consumeOutput(), 60, 16);
        self::assertGreaterThan(1, \count($cells));
        $ink = [];
        foreach ($cells as $row) {
            foreach ($row as $cell) {
                if (' ' !== $cell[0]) {
                    $ink[] = $cell;
                }
            }
        }
        self::assertNotEmpty($ink);
        foreach ($ink as $cell) {
            self::assertSame('1;3', $cell[3]);
        }
    }

    #[DataProvider('densities')]
    public function testRelativeWeightAndFontShorthandResolveBeforeTerminalPainting(Density $density)
    {
        [$view, , $terminal] = $this->mount('<!DOCTYPE html><style>section{font-weight:300}p{font:italic 12px slant;font-weight:bolder}</style><section><p id="p">Text</p></section>', $density);
        $computed = $view->getSession()->render()->getComputedStyle($view->getById('p'));
        self::assertSame('400', $computed['font-weight']);
        self::assertSame('italic', $computed['font-style']);
        self::assertSame('slant', $computed['font-family']);
        self::assertSame('12px', $computed['font-size']);
        $cells = TerminalCellSnapshot::normalize($terminal->consumeOutput(), 60, 16);
        self::assertGreaterThan(1, \count($cells));
        $ink = [];
        foreach ($cells as $row) {
            foreach ($row as $cell) {
                if (' ' !== $cell[0]) {
                    $ink[] = $cell;
                }
            }
        }
        self::assertNotEmpty($ink);
        foreach ($ink as $cell) {
            self::assertSame('3', $cell[3]);
        }
    }

    public static function densities(): iterable
    {
        yield 'spacious' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }

    protected function tearDown(): void
    {
        foreach ($this->mounted as [$view, $tui]) {
            $view->unmount();
            $tui->stop();
        }
    }

    private function mount(string $html, Density $density): array
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
        $view->getRoot()->setMediaContext(new MediaContext(60, 16)->withDensity($density));
        $terminal = new VirtualTerminal(60, 16);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        $this->mounted[] = [$view, $tui];
        $tui->start();
        $tui->processRender();

        return [$view, $tui, $terminal];
    }
}
