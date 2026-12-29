<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Result;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class HitTesterTest extends TestCase
{
    /**
     * Like elementFromPoint() in Chrome, an inline box is hit over its content area, its client rect, and the half-leading
     * of its line above and below that area hits the block the line is in.
     */
    #[DataProvider('provideInlineBoxes')]
    public function testInlineBoxIsHitOverItsContentAreaNotOverItsLineHeight(string $doctype, string $box)
    {
        $document = \Dom\HTMLDocument::createFromString($doctype.'<style>body{margin:0;font-size:16px}p{margin:0;line-height:40px;width:300px}</style><p id="p">aaa '.$box.' bbb</p><p>ccc</p>', \LIBXML_NOERROR);
        $result = (new HtmlRenderer())->render($document, new RenderingContext(400, 300));
        $inline = $document->getElementById('t');
        $paragraph = $document->getElementById('p');
        [$rect] = $result->getBounds($inline);
        $this->assertLessThan(40.0, $rect->height);
        $x = $rect->x + $rect->width / 2;
        $this->assertSame($inline, $result->getElementAt($x, $rect->y + 1.0));
        $this->assertSame($inline, $result->getElementAt($x, $rect->y + $rect->height - 1.0));
        $this->assertSame($paragraph, $result->getElementAt($x, $rect->y - 2.0));
        $this->assertSame($paragraph, $result->getElementAt($x, $rect->y + $rect->height + 2.0));
    }

    public static function provideInlineBoxes(): iterable
    {
        foreach (['standards mode' => '<!doctype html>', 'quirks mode' => ''] as $mode => $doctype) {
            yield 'a span in '.$mode => [$doctype, '<span id="t">sss</span>'];
            yield 'a span with a background in '.$mode => [$doctype, '<span id="t" style="background:yellow">sss</span>'];
            yield 'a link in '.$mode => [$doctype, '<a id="t" href="#">link</a>'];
            yield 'a span with vertical padding in '.$mode => [$doctype, '<span id="t" style="padding:4px 0;background:#eee">sss</span>'];
            yield 'a span raised as a superscript in '.$mode => [$doctype, '<span id="t" style="vertical-align:super">sss</span>'];
            yield 'a span in a larger font in '.$mode => [$doctype, '<span id="t" style="font-size:24px">sss</span>'];
        }
    }
}
