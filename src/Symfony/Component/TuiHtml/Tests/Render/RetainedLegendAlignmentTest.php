<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Render;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedLegendAlignmentTest extends TestCase
{
    #[DataProvider('scenes')]
    public function testAlignmentRetainsFractionalGeometryBeforeTerminalPainting(Density $density, string $html, string $expected, float $x, float $width, float $textX)
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
        $view->getRoot()->setMediaContext(new MediaContext()->withDensity($density));
        $source = $view->getDocument()->saveHtml();
        $element = $view->querySelector('legend') ?? $view->querySelector('p');
        $this->assertNotNull($element);
        $terminal = new VirtualTerminal(20, 8);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        $tui->start();
        try {
            $tui->processRender();
            $screen = new ScreenBuffer(20, 8);
            $screen->write($terminal->consumeOutput());
            $this->assertSame($expected, implode('', array_column($screen->getCells()[0], 'char')));
            $result = $view->getSession()->render();
            $bounds = $result->getBounds($element);
            $this->assertCount(1, $bounds);
            $this->assertSame([$x, 0.0, $width, 16.0], [$bounds[0]->x, $bounds[0]->y, $bounds[0]->width, $bounds[0]->height]);
            $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
            $this->assertSame($textX, $text[0]['x']);
            $this->assertSame('legend' === $element->localName ? 'Title' : 'a', $text[0]['text']);
            $this->assertSame($source, $view->getDocument()->saveHtml());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function scenes(): iterable
    {
        $template = '<style>fieldset { border: 1px solid } p { margin: 0 }</style><fieldset %s><legend style="%s">Title</legend><p>body</p></fieldset>';
        $rtl = '<style>fieldset { border: 1px solid } p { margin: 0 }</style><fieldset dir="rtl"><legend style="justify-self: %s">Title</legend><p>body</p></fieldset>';
        $grid = '<div style="display: grid; grid-template-columns: 10ch; direction: rtl"><p style="justify-self: %s; margin: 0">a</p></div>';
        $hint = '<style>fieldset { border: 1px solid } p { margin: 0 }</style><fieldset><legend align="%s">Title</legend><p>body</p></fieldset>';
        $cases = [
            'start' => [\sprintf($template, '', ''), '┌─ Title ──────────┐', 16.0, 56.0, 24.0],
            'rtl' => [\sprintf($template, 'dir="rtl"', ''), '┌────────── Title ─┐', 88.0, 56.0, 96.0],
            'left-auto' => [\sprintf($template, '', 'margin-left: auto'), '┌────────── Title ─┐', 88.0, 56.0, 96.0],
            'numeric-margins' => [\sprintf($template, '', 'margin: 0 auto 0 3ch'), '┌──── Title ───────┐', 40.0, 56.0, 48.0],
            'auto-center' => [\sprintf($template, '', 'margin: 0 auto'), '┌──────Title ──────┐', 52.0, 56.0, 60.0],
            'justify-center' => [\sprintf($template, '', 'justify-self: center'), '┌─ Title ──────────┐', 16.0, 56.0, 24.0],
            'rtl-justify-left' => [\sprintf($rtl, 'left'), '┌────────── Title ─┐', 88.0, 56.0, 96.0],
            'rtl-justify-start' => [\sprintf($rtl, 'start'), '┌────────── Title ─┐', 88.0, 56.0, 96.0],
            'grid-left' => [\sprintf($grid, 'left'), '          a         ', 80.0, 8.0, 80.0],
            'grid-right' => [\sprintf($grid, 'right'), '                   a', 152.0, 8.0, 152.0],
            'grid-end' => [\sprintf($grid, 'end'), '          a         ', 80.0, 8.0, 80.0],
            'hint-left' => [\sprintf($hint, 'left'), '┌─ Title ──────────┐', 16.0, 56.0, 24.0],
            'hint-center' => [\sprintf($hint, 'center'), '┌──────Title ──────┐', 52.0, 56.0, 60.0],
            'hint-right' => [\sprintf($hint, 'RIGHT'), '┌────────── Title ─┐', 88.0, 56.0, 96.0],
        ];
        $condensed = [
            'start' => ['┌ Title ───────────┐', 8.0, 16.0],
            'rtl' => ['┌─────────── Title ┐', 96.0, 104.0],
            'left-auto' => ['┌─────────── Title ┐', 96.0, 104.0],
            'numeric-margins' => ['┌─── Title ────────┐', 32.0, 40.0],
            'justify-center' => ['┌ Title ───────────┐', 8.0, 16.0],
            'rtl-justify-left' => ['┌─────────── Title ┐', 96.0, 104.0],
            'rtl-justify-start' => ['┌─────────── Title ┐', 96.0, 104.0],
            'hint-left' => ['┌ Title ───────────┐', 8.0, 16.0],
            'hint-right' => ['┌─────────── Title ┐', 96.0, 104.0],
        ];
        foreach (['spacious' => Density::Regular, 'condensed' => Density::Condensed] as $label => $density) {
            foreach ($cases as $name => $case) {
                if (Density::Condensed === $density && isset($condensed[$name])) {
                    [$case[1], $case[2], $case[4]] = $condensed[$name];
                }
                yield $label.' '.$name => [$density, ...$case];
            }
        }
    }
}
