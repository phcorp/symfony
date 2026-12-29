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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;

final class ButtonCellCenteringTest extends TestCase
{
    public function testAStretchedButtonCentersItsLabelInRowsAsASizedOneDoes()
    {
        $this->assertSame($this->labelY('<button style="height: 5">Go</button>'), $this->labelY('<div style="display: flex; height: 5"><button style="min-height: 2">Go</button></div>'));
        $this->assertSame(32.0, $this->labelY('<button style="height: 5">Go</button>'));
    }

    public function testAStretchedButtonKeepsItsLabelRowWhenItsPlacementIsReused()
    {
        foreach (['<div style="display: grid; grid-template-rows: 5"><button style="display: block; width: 10ch; min-height: 4">Go</button></div>', '<div style="display: flex; height: 5"><button style="min-height: 2">Go</button></div>'] as $html) {
            $measurer = new TerminalTextMeasurer();
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>body { margin: 0 } button { border: 0; padding: 0; font: inherit }</style><body>'.$html.'<p id="other">x</p>');
            $session = (new HtmlRenderer())->createSession($document, new RenderingContext(800, 640, $measurer, null, new TerminalLayoutMetrics($measurer), null, [], null, [], null, null, null, true, true));
            $first = self::texts($session->render());
            $document->getElementById('other')->textContent = 'y';

            $this->assertSame($first[0], self::texts($session->render())[0], $html);
        }
    }

    /** @return list<array{string, float}> */
    private static function texts(\Symfony\Component\HtmlRenderer\RenderingResult $result): array
    {
        return array_values(\array_map(static fn (array $operation): array => [$operation['text'], $operation['y']], array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type'])));
    }

    private function labelY(string $html): float
    {
        $measurer = new TerminalTextMeasurer();
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>body { margin: 0 } button { border: 0; padding: 0; font: inherit }</style><body>'.$html);
        $result = (new HtmlRenderer())->createSession($document, new RenderingContext(800, 640, $measurer, null, new TerminalLayoutMetrics($measurer), null, [], null, [], null, null, null, true))->render();

        return array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']))[0]['y'];
    }
}
