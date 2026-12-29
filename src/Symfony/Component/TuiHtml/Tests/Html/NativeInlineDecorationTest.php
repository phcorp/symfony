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
use Symfony\Component\Tui\Ansi\Bidi;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class NativeInlineDecorationTest extends TestCase
{
    #[DataProvider('profiles')]
    public function testCloneKeepsTheOriginalDecoratedLines(Density $density, int $scale)
    {
        [$tui, $view] = $this->mount('<style>span { border: 1px solid; padding: 0 1ch; box-decoration-break: clone }</style><p id="p">Say <span>one two three four five six seven</span> now.</p>', 21, $density, $scale);
        try {
            $lines = $view->getRoot()->render(new RenderContext(21, 10));
            $this->assertSame(['Say │ one two three │', '│ four five six │', '│ seven │ now.'], \array_slice(\array_map(static fn (string $line): string => rtrim(AnsiUtils::stripAnsiCodes($line)), $lines), 0, 3));
            $this->assertCount(3, $view->getSession()->render()->getBounds($view->querySelector('span')));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('profiles')]
    public function testSliceKeepsOnlyTheOriginalEndDecorations(Density $density, int $scale)
    {
        [$tui, $view] = $this->mount('<style>span { border: 1px solid; padding: 0 1ch; box-decoration-break: slice }</style><p id="p">Say <span>one two three four five six seven</span> now.</p>', 21, $density, $scale);
        try {
            $lines = \array_map(static fn (string $line): string => rtrim(AnsiUtils::stripAnsiCodes($line)), $view->getRoot()->render(new RenderContext(21, 10)));
            $this->assertSame('Say │ one two three', $lines[0]);
            $this->assertStringEndsWith('seven │ now.', trim(implode(' ', $lines)));
            $this->assertSame(2, substr_count(implode('', $lines), '│'));
            $this->assertCount(2, $view->getSession()->render()->getBounds($view->querySelector('span')));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('profiles')]
    public function testOversizedDecorationsAreClippedByTheTerminalViewport(Density $density, int $scale)
    {
        [$tui, $view] = $this->mount('<p id="p">Cloned: <span style="border: 1px solid; padding: 0 30ch; box-decoration-break: clone">a quotation</span> end</p>', 13, $density, $scale);
        try {
            $source = $view->getDocument()->saveHtml();
            $lines = $view->getRoot()->render(new RenderContext(13, 10));
            $this->assertNotEmpty($lines);
            foreach ($lines as $line) {
                $this->assertLessThanOrEqual(13, AnsiUtils::visibleWidth($line));
            }
            $this->assertSame('Cloned: a quotation end', $view->getById('p')->textContent);
            $bounds = $view->getSession()->render()->getBounds($view->querySelector('span'));
            $this->assertGreaterThan(13 * 8 * $scale, $bounds[0]->width);
            $this->assertSame($source, $view->getDocument()->saveHtml());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('profiles')]
    public function testParagraphBidiContextPreservesBothParenthesesAcrossWrapping(Density $density, int $scale)
    {
        if (!Bidi::isEnabled()) {
            $this->markTestSkipped('Intl is needed for terminal bidi shaping.');
        }
        $html = '<style>p{margin:0;width:20ch;direction:rtl}#span{border:1px solid;padding:0 1ch;box-decoration-break:clone}</style><p id="p">Say (<span id="span">one two three four five six seven</span> <span>now</span><span id="close">)</span>.</p>';
        [$tui, $view] = $this->mount($html, 20, $density, $scale);
        try {
            $source = $view->getDocument()->saveHtml();
            $lines = \array_map(static fn (string $line): string => rtrim(AnsiUtils::stripAnsiCodes($line)), $view->getRoot()->render(new RenderContext(20, 10)));
            $this->assertStringContainsString('(', $lines[0]);
            $this->assertSame('     .│ seven │ now)', $lines[2]);
            $result = $view->getSession()->render();
            $close = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type'] && ')' === $op['text']));
            $this->assertCount(1, $close);
            $this->assertSame('ltr', $close[0]['direction']);
            $this->assertSame('rtl', $result->getComputedStyle($view->getById('close'))['direction']);
            $this->assertCount(3, $result->getBounds($view->getById('span')));
            $this->assertSame($source, $view->getDocument()->saveHtml());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function profiles(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ([1, 2] as $scale) {
                yield $density->value.' '.$scale => [$density, $scale];
            }
        }
    }

    private function mount(string $html, int $columns, Density $density, int $scale): array
    {
        $tui = new Tui(null, new VirtualTerminal($columns, 10));
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
        $view->getRoot()->setMediaContext(new MediaContext()->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
        $view->mount($tui);
        $tui->start();
        $tui->processRender();

        return [$tui, $view];
    }
}
