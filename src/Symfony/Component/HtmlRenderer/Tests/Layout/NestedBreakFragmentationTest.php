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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\InlineFormatting;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\Text\TextSelection;

final class NestedBreakFragmentationTest extends TestCase
{
    public function testNestedBreakUsesTheOuterParagraphWidth()
    {
        foreach (['<span id="scope">aaa<br>אבג</span> xyz', '<span><em id="scope">aaa<br>אבג</em></span> xyz'] as $html) {
            $result = $this->render($html);
            $ops = $this->text($result);
            $this->assertSame([0.0, 16.0], array_values(array_unique(array_column($ops, 'y'))));
            $this->assertSame(0.0, $ops[0]['x']);
            $last = $ops[array_key_last($ops)];
            $this->assertSame(160.0, $last['x'] + $last['width']);
            $owner = $result->getDocument()->getElementById('scope');
            // Like Chrome, a culled inline element has a box per text on each line, and one for the break
            $this->assertCount(3, $result->getBounds($owner));
            $this->assertSame('rtl', $result->getComputedStyle($owner)['direction']);
            $this->assertSame('aaaאבג', $owner->textContent);
        }
    }

    public function testEmptyOwnerBeforeBreakRetainsItsStrut()
    {
        foreach (['<span id="scope"><br></span>abc' => 16.0, '<span id="scope" style="font-size:40px;line-height:40px"><br></span>abc' => 40.0, '<span id="scope" style="font-size:40px;line-height:40px"></span><br>abc' => 40.0] as $html => $y) {
            $result = $this->render($html);
            $this->assertSame($y, $this->text($result)[0]['y'], $html);
            $this->assertNotEmpty($result->getBounds($result->getDocument()->getElementById('scope')));
        }
    }

    public function testLeadingConsecutiveAndTrailingBreaksRetainFlowAndOwner()
    {
        foreach (['<span id="scope"><br><br>abc</span>' => 32.0, '<span id="scope"><span style="font-size:40px;line-height:40px"><br></span></span>abc' => 40.0, '<br style="font-size:40px;line-height:40px"><span id="scope">abc</span>' => 16.0] as $html => $y) {
            $result = $this->render($html);
            $this->assertSame($y, $this->text($result)[0]['y'], $html);
            $this->assertNotEmpty($result->getBounds($result->getDocument()->getElementById('scope')));
        }
        $result = $this->render('<span id="scope">abc<br></span>');
        $this->assertSame(16.0, $result->getBounds($result->getDocument()->querySelector('p'))[0]->height);
        $this->assertSame('abc', $result->getDocument()->getElementById('scope')->textContent);
    }

    public function testOrdinaryPhantomOwnerDoesNotCreateALine()
    {
        $result = $this->render('<span id="scope" style="font-size:40px;line-height:40px"></span><div>abc</div>');
        $this->assertSame(0.0, $this->text($result)[0]['y']);
        $this->assertNotEmpty($result->getBounds($result->getDocument()->getElementById('scope')));
    }

    public function testAtomicAndDecoratedOwnersAreNotLifted()
    {
        // A box decorated at its sides keeps its breaks, where it is cut into parts
        foreach ([['-renderer-atomic-inline' => '1'], ['background-color' => 'red', 'padding-left' => '1px']] as $style) {
            $remaining = 100;
            $this->assertNull(InlineFormatting::splitBlocks(new Box(null, 'inline', $style, [new Box(null, 'line-break')]), $remaining));
        }
        // An isolate is put in visual order line by line, like the other inline boxes
        $remaining = 100;
        $this->assertNotNull(InlineFormatting::splitBlocks(new Box(null, 'inline', ['unicode-bidi' => 'isolate'], [new Box(null, 'line-break')]), $remaining));
        $result = $this->render('<span id="scope" style="display:inline-block">aaa<br>אבג</span> xyz');
        $this->assertCount(1, $result->getBounds($result->getDocument()->getElementById('scope')));
        $this->assertSame(32.0, $result->getBounds($result->getDocument()->getElementById('scope'))[0]->height);
    }

    public function testContinuationCopiesPreserveMetadataAndReserveTheirQuota()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><span id="owner"></span>');
        $owner = $document->getElementById('owner');
        $box = new Box($owner, 'inline', [], [new Box(null, 'inline', [], [], 'a'), new Box(null, 'line-break'), new Box(null, 'inline', [], [], 'b')], null, null, null, 'before', null, null, $owner, null, ['--anchor' => $owner], [[[], ['flip-block']]], ['span' => 2]);
        $remaining = 2;
        $parts = InlineFormatting::splitBlocks($box, $remaining);
        $this->assertCount(3, $parts);
        $this->assertSame(0, $remaining);
        foreach ([$parts[0], $parts[2]] as $part) {
            $this->assertSame($owner, $part->node);
            $this->assertSame('before', $part->pseudoElement);
            $this->assertSame($box->anchor, $part->anchor);
            $this->assertSame($box->anchorReferences, $part->anchorReferences);
            $this->assertSame($box->positionTries, $part->positionTries);
            $this->assertSame($box->tableSpans, $part->tableSpans);
        }
        $remaining = 1;
        $this->expectException(\LengthException::class);
        InlineFormatting::splitBlocks($box, $remaining);
    }

    public function testPreservedAndExplicitBreaksShareTheOuterFlow()
    {
        foreach (['pre', 'pre-wrap', 'pre-line', 'break-spaces'] as $whiteSpace) {
            $result = $this->render('<span id="scope" style="white-space:'.$whiteSpace.'">aaa'."\n".'bbb<br>ccc</span>');
            $ops = $this->text($result);
            $this->assertSame(['aaa', 'bbb', 'ccc'], array_column($ops, 'text'), $whiteSpace);
            $this->assertSame([0.0, 16.0, 32.0], array_column($ops, 'y'), $whiteSpace);
            $this->assertSame('aaa'."\n".'bbbccc', $result->getDocument()->getElementById('scope')->textContent);
            $this->assertSame($result->getDocument()->getElementById('scope'), $result->getElementAt($ops[2]['x'] + 4, 40));
        }
    }

    public function testSelectionOwnerIsNotSplitOrRewritten()
    {
        $selection = new TextSelection(1, 2);
        $box = new Box(null, 'inline', [], [new Box(null, 'line-break')], null, null, $selection);
        $remaining = 10;
        $this->assertNull(InlineFormatting::splitBlocks($box, $remaining));
        $this->assertSame($selection, $box->selection);
        $this->assertSame(10, $remaining);
    }

    private function render(string $html): \Symfony\Component\HtmlRenderer\RenderingResult
    {
        return (new HtmlRenderer())->render('<!doctype html><style>html,body{margin:0;font:16px/16px monospace}p{margin:0;width:160px;direction:rtl;unicode-bidi:plaintext;text-align:justify}</style><p>'.$html.'</p>', new RenderingContext(200, 300));
    }

    private function text(\Symfony\Component\HtmlRenderer\RenderingResult $result): array
    {
        return array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']));
    }
}
