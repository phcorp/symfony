<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Layout;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\LayoutBudget;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class LayoutBudgetTest extends TestCase
{
    public function testTheTextOfALongDocumentMayBeCutIntoAsManyPartsAsItHasBytesSeveralTimesOver()
    {
        $budget = new LayoutBudget();
        $this->assertSame(100000, $budget->inlineFragments);
        $budget->reset(250000);
        $this->assertSame(1100000, $budget->inlineFragments);
        $this->assertSame(1100000, $budget->justificationFragments);
    }

    public function testTheTextsOfALongDocumentAreLaidOutPastTheLimitOfOneText()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div><p></p><p></p></div>');
        $style = ['font-size' => '16px', 'line-height' => '16px', 'white-space' => 'pre-line', 'text-indent' => '2ch each-line'];
        $paragraphs = [];
        foreach ($document->querySelectorAll('p') as $paragraph) {
            $text = $paragraph->appendChild($document->createTextNode(str_repeat("a\n", 26000)));
            $paragraphs[] = new Box($paragraph, 'block', $style, [new Box($text, 'inline', $style)]);
        }
        $fragment = new LayoutEngine(new MonospaceTextMeasurer())->layout(new Box($document->querySelector('div'), 'block', [], $paragraphs), 80, 32);

        $this->assertGreaterThan(800000.0, $fragment->bounds->height);
    }

    public function testOneTextStillHasALimit()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p></p>');
        $paragraph = $document->querySelector('p');
        $text = $paragraph->appendChild($document->createTextNode(str_repeat("a\n", 50001)));
        $style = ['font-size' => '16px', 'line-height' => '16px', 'white-space' => 'pre-line', 'text-indent' => '2ch each-line'];

        $this->expectException(\LengthException::class);
        new LayoutEngine(new MonospaceTextMeasurer())->layout(new Box($paragraph, 'block', $style, [new Box($text, 'inline', $style)]), 80, 32);
    }

    public function testThePartsOfAnInlineBoxCutAtItsLinesAreNotPlacedAgain()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><body style="margin:0;font:16px/16px monospace;white-space:pre-line"><span id="decorated" style="padding:0 2px;background:#eee">'.str_repeat("a\n", 16999).'a</span>', new RenderingContext(80, 32, new MonospaceTextMeasurer()));

        $this->assertCount(17000, $session->render()->getBounds($session->getDocument()->getElementById('decorated')));
    }
}
