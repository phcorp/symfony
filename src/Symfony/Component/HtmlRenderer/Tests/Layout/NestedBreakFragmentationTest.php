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
            self::assertSame([0.0, 16.0], array_values(array_unique(array_column($ops, 'y'))));
            self::assertSame(0.0, $ops[0]['x']);
            $last = $ops[array_key_last($ops)];
            self::assertSame(160.0, $last['x'] + $last['width']);
            $owner = $result->getDocument()->getElementById('scope');
            self::assertCount(2, $result->getBounds($owner));
            self::assertSame('rtl', $result->getComputedStyle($owner)['direction']);
            self::assertSame('aaaאבג', $owner->textContent);
        }
    }

    public function testEmptyOwnerBeforeBreakRetainsItsStrut()
    {
        foreach (['<span id="scope"><br></span>abc' => 16.0, '<span id="scope" style="font-size:40px;line-height:40px"><br></span>abc' => 40.0, '<span id="scope" style="font-size:40px;line-height:40px"></span><br>abc' => 40.0] as $html => $y) {
            $result = $this->render($html);
            self::assertSame($y, $this->text($result)[0]['y'], $html);
            self::assertNotEmpty($result->getBounds($result->getDocument()->getElementById('scope')));
        }
    }

    public function testLeadingConsecutiveAndTrailingBreaksRetainFlowAndOwner()
    {
        foreach (['<span id="scope"><br><br>abc</span>' => 32.0, '<span id="scope"><span style="font-size:40px;line-height:40px"><br></span></span>abc' => 40.0, '<br style="font-size:40px;line-height:40px"><span id="scope">abc</span>' => 16.0] as $html => $y) {
            $result = $this->render($html);
            self::assertSame($y, $this->text($result)[0]['y'], $html);
            self::assertNotEmpty($result->getBounds($result->getDocument()->getElementById('scope')));
        }
        $result = $this->render('<span id="scope">abc<br></span>');
        self::assertSame(16.0, $result->getBounds($result->getDocument()->querySelector('p'))[0]->height);
        self::assertSame('abc', $result->getDocument()->getElementById('scope')->textContent);
    }

    public function testOrdinaryPhantomOwnerDoesNotCreateALine()
    {
        $result = $this->render('<span id="scope" style="font-size:40px;line-height:40px"></span><div>abc</div>');
        self::assertSame(0.0, $this->text($result)[0]['y']);
        self::assertNotEmpty($result->getBounds($result->getDocument()->getElementById('scope')));
    }

    public function testAtomicDecoratedAndIsolateOwnersAreNotLifted()
    {
        foreach ([['-renderer-atomic-inline' => '1'], ['unicode-bidi' => 'isolate'], ['background-color' => 'red']] as $style) {
            $remaining = 100;
            self::assertNull(InlineFormatting::splitBlocks(new Box(null, 'inline', $style, [new Box(null, 'line-break')]), $remaining));
        }
        $result = $this->render('<span id="scope" style="display:inline-block">aaa<br>אבג</span> xyz');
        self::assertCount(1, $result->getBounds($result->getDocument()->getElementById('scope')));
        self::assertSame(32.0, $result->getBounds($result->getDocument()->getElementById('scope'))[0]->height);
    }

    public function testContinuationCopiesPreserveMetadataAndReserveTheirQuota()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><span id="owner"></span>');
        $owner = $document->getElementById('owner');
        $box = new Box($owner, 'inline', [], [new Box(null, 'inline', [], [], 'a'), new Box(null, 'line-break'), new Box(null, 'inline', [], [], 'b')], null, null, null, 'before', null, null, $owner, null, ['--anchor' => $owner], [[[], ['flip-block']]], ['span' => 2]);
        $remaining = 2;
        $parts = InlineFormatting::splitBlocks($box, $remaining);
        self::assertCount(3, $parts);
        self::assertSame(0, $remaining);
        foreach ([$parts[0], $parts[2]] as $part) {
            self::assertSame($owner, $part->node);
            self::assertSame('before', $part->pseudoElement);
            self::assertSame($box->anchor, $part->anchor);
            self::assertSame($box->anchorReferences, $part->anchorReferences);
            self::assertSame($box->positionTries, $part->positionTries);
            self::assertSame($box->tableSpans, $part->tableSpans);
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
            self::assertSame(['aaa', 'bbb', 'ccc'], array_column($ops, 'text'), $whiteSpace);
            self::assertSame([0.0, 16.0, 32.0], array_column($ops, 'y'), $whiteSpace);
            self::assertSame('aaa'."\n".'bbbccc', $result->getDocument()->getElementById('scope')->textContent);
            self::assertSame($result->getDocument()->getElementById('scope'), $result->hitTest($ops[2]['x'] + 4, 40));
        }
    }

    public function testSelectionOwnerIsNotSplitOrRewritten()
    {
        $selection = new TextSelection(1, 2);
        $box = new Box(null, 'inline', [], [new Box(null, 'line-break')], null, null, $selection);
        $remaining = 10;
        self::assertNull(InlineFormatting::splitBlocks($box, $remaining));
        self::assertSame($selection, $box->selection);
        self::assertSame(10, $remaining);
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
