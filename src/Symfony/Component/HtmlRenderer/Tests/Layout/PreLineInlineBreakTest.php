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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class PreLineInlineBreakTest extends TestCase
{
    #[DataProvider('provideInlineBreaks')]
    public function testPreservedBreaksCrossInlineBoundaries(string $source, array $expected)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>body,div{margin:0}div{white-space:pre-line;font:16px/16px monospace}</style><div id="owner">'.$source.'</div>');
        $before = $document->saveHtml();
        $owner = $document->getElementById('owner');
        $result = new HtmlRenderer()->render($document, new RenderingContext(400, 200));
        $lines = array_fill(0, \count($expected), '');
        foreach ($result->getDisplayList()->getOperations() as $operation) {
            if ('text' !== $operation['type']) {
                continue;
            }
            $row = (int) ($operation['y'] / 16);
            $column = (int) ($operation['x'] / 8);
            $lines[$row] = str_pad($lines[$row] ?? '', $column).$operation['text'];
        }
        $this->assertSame($expected, \array_map(rtrim(...), $lines));
        $this->assertSame($before, $document->saveHtml());
        $this->assertSame($owner, $document->getElementById('owner'));
    }

    public function testRemovingABreakReflowsWithoutChangingSourceIdentity()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><style>body,div{margin:0}div{white-space:pre-line;font:16px/16px monospace}</style><div id="owner">a <b> b '."\n".'</b>  c</div>', new RenderingContext(400, 200));
        $owner = $session->getDocument()->getElementById('owner');
        $text = $owner->querySelector('b')->firstChild;
        $this->assertInstanceOf(\Dom\Text::class, $text);
        $before = $session->render();
        $this->assertSame(32.0, $before->getBounds($owner)[0]->height);
        $text->data = ' b ';
        $after = $session->render();
        $this->assertSame(16.0, $after->getBounds($owner)[0]->height);
        $this->assertSame(32.0, $before->getBounds($owner)[0]->height);
        $this->assertSame($owner, $session->getDocument()->getElementById('owner'));
        $this->assertSame($text, $owner->querySelector('b')->firstChild);
    }

    public function testTransparentContentsKeepPreservedRtlTabStopsAtTheInlineOwner()
    {
        foreach (['A&#9;<span id="b">B</span>', '<span>A&#9;<span id="b">B</span></span>', '<span style="display:contents">A&#9;<span id="b">B</span></span>', '<span style="display:contents"><span>A&#9;<span id="b">B</span></span></span>'] as $body) {
            $session = new HtmlRenderer()->createSession('<!doctype html><style>html,body{margin:0}p{margin:0;font:16px/16px monospace;white-space:pre;tab-size:4;direction:rtl;width:10ch}</style><p>'.$body.'</p>', new RenderingContext(400, 200));
            $document = $session->getDocument();
            $before = $document->saveHtml();
            $target = $document->getElementById('b');
            $result = $session->render();
            $this->assertSame(40.0, $result->getBounds($target)[0]->x, $body);
            $this->assertSame($target, $document->getElementById('b'));
            $this->assertSame($before, $document->saveHtml());
        }
    }

    public static function provideInlineBreaks(): iterable
    {
        yield 'original mixed runs' => ["a <b> b \n</b>  c", ['a b', 'c']];
        yield 'adjacent runs' => ["<b>a\n</b><i>b</i>", ['a', 'b']];
        yield 'newline only run' => ["a <b>\n</b> b", ['a', 'b']];
        yield 'empty line' => ["<b>a\n\nb</b> c", ['a', '', 'b c']];
        yield 'normal child' => ["a <b style=\"white-space:normal\"> b\n</b> c", ['a b c']];
        yield 'hidden child' => ["a<b style=\"display:none\">\n</b> b", ['a b']];
    }
}
