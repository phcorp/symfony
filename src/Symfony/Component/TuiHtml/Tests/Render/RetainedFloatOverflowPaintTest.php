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

final class RetainedFloatOverflowPaintTest extends TestCase
{
    #[DataProvider('scenes')]
    public function testInlineOverflowAndVisibleFloatsKeepTheirOwnPaintAndHitOwnership(Density $density, string $html, bool $linked, bool $wrapped)
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
        $view->getRoot()->setMediaContext(new MediaContext()->withDensity($density));
        $source = $view->getDocument()->saveHtml();
        $terminal = new VirtualTerminal(20, 4);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        $tui->start();
        try {
            $tui->processRender();
            $screen = new ScreenBuffer(20, 4);
            $screen->write($terminal->consumeOutput());
            $line = implode('', array_column($screen->getCells()[0], 'char'));
            $this->assertSame($wrapped ? 'abcdefghijklmnop R  ' : 'abcdefghijklmnopqrst', $line);
            if ($wrapped) {
                $this->assertSame('qrstuvwxyz          ', implode('', array_column($screen->getCells()[1], 'char')));
            }
            $result = $view->getSession()->render();
            $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
            $this->assertSame('Rabcdefghijklmnopqrstuvwxyz', implode('', array_column($text, 'text')));
            $letters = [];
            foreach (\array_slice($text, 1) as $operation) {
                foreach (str_split($operation['text']) as $index => $letter) {
                    $letters[] = [$letter, $operation['x'] + $index * 8.0, $operation['y']];
                }
            }
            $expectedLetters = [];
            foreach (str_split('abcdefghijklmnopqrstuvwxyz') as $index => $letter) {
                $expectedLetters[] = [$letter, ($wrapped ? $index % 16 : $index) * 8.0, $wrapped && $index >= 16 ? 16.0 : 0.0];
            }
            $this->assertSame($expectedLetters, $letters);
            $this->assertSame([136.0, 0.0, 8.0, 16.0], [$text[0]['x'], $text[0]['y'], $text[0]['width'], $text[0]['height']]);
            $this->assertArrayNotHasKey('href', $text[0]);
            if ($linked) {
                $this->assertSame('http://x', $text[1]['href']);
                $this->assertSame('http://x', $view->getHrefAt(0, 0));
            }
            $this->assertSame($linked && !$wrapped ? 'http://x' : null, $view->getHrefAt(0, 17));
            $hit = $view->querySelector($wrapped ? 'div' : ($linked ? 'a' : 'p'));
            $this->assertNotNull($hit);
            $this->assertSame($hit, $view->getElementAt(0, 17));
            $this->assertSame($hit, $result->getElementAt(140, 8));
            $this->assertSame($source, $view->getDocument()->saveHtml());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function scenes(): iterable
    {
        $plain = '<style>p { margin: 0; white-space: nowrap }</style><div style="float: right; width: 3ch; height: 2">R</div><p>abcdefghijklmnopqrstuvwxyz</p>';
        $linked = '<div style="float: right; width: 3ch; height: 2">R</div><p style="margin: 0; white-space: nowrap"><a href="http://x">abcdefghijklmnopqrstuvwxyz</a></p>';
        foreach (['spacious' => Density::Regular, 'condensed' => Density::Condensed] as $label => $density) {
            yield $label.' plain overflow' => [$density, $plain, false, false];
            yield $label.' linked overflow' => [$density, $linked, true, false];
            yield $label.' visible float beside wrapped link' => [$density, str_replace('white-space: nowrap', 'overflow-wrap: anywhere', $linked), true, true];
        }
    }
}
