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
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class InlineSpanFlowTest extends TestCase
{
    #[DataProvider('provideFlows')]
    public function testUsedInlineAdvanceKeepsPrefixImageAndSuffixInTheirActualLines(string $prefix, string $wrapper, float $paragraphWidth, array $imageRect, array $suffix, float $spanWidth)
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="16"><rect width="64" height="16" fill="red"/></svg>';
        $image = '<img id="image" width="64" height="16" src="data:image/svg+xml,'.rawurlencode($svg).'">';
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body,p{margin:0;padding:0;font:16px/16px monospace;letter-spacing:calc(8px - 1ch)}p{width:'.$paragraphWidth.'px}img{width:50%;vertical-align:top}</style><p id="paragraph">'.$prefix.str_replace('IMAGE', $image, $wrapper).' Z</p>');
        $source = $document->saveHtml();
        $owner = $document->getElementById('image');
        $span = $document->getElementById('span');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(320, 160, new MonospaceTextMeasurer(.5, 1.0), null, null, new FontStyle('monospace', 16, 16)));
        $bounds = $result->getBounds($owner)[0];
        self::assertSame($imageRect, [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
        self::assertSame($suffix[1] + 16, $result->getBounds($document->getElementById('paragraph'))[0]->height);
        self::assertSame($spanWidth, $result->getBounds($span)[0]->width);
        $texts = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type'] && str_contains($op['text'], 'Z')));
        self::assertCount(1, $texts);
        $z = $texts[0];
        self::assertSame($suffix, [$z['x'] + strpos($z['text'], 'Z') * 8, $z['y']]);
        self::assertSame($owner, $document->getElementById('image'));
        self::assertSame($span, $document->getElementById('span'));
        self::assertSame($source, $document->saveHtml());
        $images = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'svg' === $op['type']));
        self::assertCount(1, $images);
        self::assertSame($imageRect, [$images[0]['x'], $images[0]['y'], $images[0]['width'], $images[0]['height']]);
    }

    public function testAdjacentEditableControlKeepsItsCaretAndHitMapping()
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="16"><rect width="64" height="16" fill="red"/></svg>';
        $html = '<!doctype html><style>html,body,p{margin:0;font:16px/16px monospace}p{width:40px}img{width:50%;vertical-align:top}input{font:16px/16px monospace;border:0;padding:0;margin:0;width:8px;height:16px;min-width:0}</style><p><span><img width="64" height="16" src="data:image/svg+xml,'.rawurlencode($svg).'"></span><input id="field" value="Z"></p>';
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(320, 160, new MonospaceTextMeasurer(.5, 1.0), null, null, new FontStyle('monospace', 16, 16)));
        $document = $session->getDocument();
        $owner = $document->getElementById('field');
        $source = $document->saveHtml();
        $session->focus($owner);
        $session->setTextSelection($owner, 1, 1);
        $result = $session->render();
        $carets = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'caret' === $op['type']));
        self::assertCount(1, $carets);
        self::assertSame([28.0, 0.0, 16.0], [$carets[0]['x'], $carets[0]['y'], $carets[0]['height']]);
        self::assertSame(1, $result->getTextPosition($owner, 27, 8));
        self::assertSame([1, 1], $session->getTextSelection($owner));
        self::assertSame($owner, $result->hitTest(24, 8));
        self::assertSame($source, $document->saveHtml());
        self::assertSame($owner, $document->getElementById('field'));
        $session->setTextSelection($owner, 0, 1);
        $selected = $session->render();
        self::assertSame([0, 1], $session->getTextSelection($owner));
        self::assertSame(0, $selected->getTextPosition($owner, 20, 8));
        self::assertSame(1, $selected->getTextPosition($owner, 27, 8));
        self::assertSame($source, $document->saveHtml());
    }

    public function testDefaultMetricsKeepHorizontalFlowWithoutAssumingBrowserGlyphBaselines()
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="16"><rect width="64" height="16" fill="red"/></svg>';
        foreach (['', 'A '] as $prefix) {
            $html = '<!doctype html><style>html,body,p{margin:0;padding:0}p{width:40px}img{width:50%}</style><p>'.$prefix.'<span id="span"><img id="image" width="64" height="16" src="data:image/svg+xml,'.rawurlencode($svg).'"></span> Z</p>';
            $session = (new HtmlRenderer())->createSession($html, new RenderingContext(320, 160, new MonospaceTextMeasurer(), null, null, new FontStyle('monospace', 16, 16)));
            $document = $session->getDocument();
            $result = $session->render();
            $bounds = $result->getBounds($document->getElementById('image'))[0];
            $span = $result->getBounds($document->getElementById('span'))[0];
            self::assertSame('' === $prefix ? 0.0 : 16.0, $bounds->x);
            self::assertSame(20.0, $span->width);
            $texts = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type'] && str_contains($op['text'], 'Z')));
            self::assertCount(1, $texts);
            $z = $texts[0];
            self::assertSame('' === $prefix ? 28.0 : 0.0, $z['x'] + strpos($z['text'], 'Z') * 8);
            if ('' === $prefix) {
                self::assertLessThan($span->y + $span->height, $z['y']);
            } else {
                self::assertGreaterThanOrEqual($span->y + $span->height, $z['y']);
            }
        }
    }

    public function testImageAndNestedSuffixCanSplitAtTheirBoundaryWithoutChangingTheLinkOwner()
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="16"><rect width="64" height="16" fill="red"/></svg>';
        foreach (['', 'A '] as $prefix) {
            foreach ([false, true] as $linked) {
                $contents = '<img id="image" width="64" height="16" src="data:image/svg+xml,'.rawurlencode($svg).'"> Z';
                $html = '<!doctype html><style>html,body,p{margin:0;font:16px/16px monospace}p{width:40px}img{width:50%;vertical-align:top}</style><p>'.$prefix.'<span id="span">'.($linked ? '<a id="link" href="/x">'.$contents.'</a>' : $contents).'</span></p>';
                $session = (new HtmlRenderer())->createSession($html, new RenderingContext(320, 160, new MonospaceTextMeasurer(.5, 1.0), null, null, new FontStyle('monospace', 16, 16)));
                $document = $session->getDocument();
                $owner = $document->getElementById('image');
                $span = $document->getElementById('span');
                $source = $document->saveHtml();
                $result = $session->render();
                $image = $result->getBounds($owner)[0];
                self::assertSame(['' === $prefix ? 0.0 : 16.0, 0.0, 20.0, 16.0], [$image->x, $image->y, $image->width, $image->height]);
                $texts = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type'] && str_contains($op['text'], 'Z')));
                self::assertCount(1, $texts);
                self::assertSame('' === $prefix ? [28.0, 0.0] : [0.0, 16.0], [$texts[0]['x'] + strpos($texts[0]['text'], 'Z') * 8, $texts[0]['y']]);
                $images = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'svg' === $op['type']));
                self::assertCount(1, $images);
                if ($linked) {
                    self::assertSame('/x', $images[0]['href']);
                    $events = [];
                    $session->on('link', static function ($event) use (&$events): void {
                        $events[] = $event;
                        $event->preventDefault();
                    });
                    $session->pointer($image->x + 4, 4, true);
                    self::assertCount(1, $events);
                    self::assertSame($document->getElementById('link'), $events[0]->target);
                }
                self::assertSame($owner, $document->getElementById('image'));
                self::assertSame($span, $document->getElementById('span'));
                self::assertSame($source, $document->saveHtml());
            }
        }
    }

    public function testImageSplitKeepsItsAtomicBoxAndExistingSafetyGuards()
    {
        $document = \Dom\HTMLDocument::createFromString('<span id="span"><img id="image"></span>', \LIBXML_NOERROR);
        $span = $document->getElementById('span');
        $owner = $document->getElementById('image');
        $image = new \Symfony\Component\HtmlRenderer\Resource\ImageResource('<svg/>', 'image/svg+xml', 20.0, 16.0);
        $leaf = new \Symfony\Component\HtmlRenderer\Layout\Box($owner, 'inline', [], [], null, $image);
        $text = new \Symfony\Component\HtmlRenderer\Layout\Box(null, 'inline', [], [], ' Z');
        $wrapper = new \Symfony\Component\HtmlRenderer\Layout\Box($span, 'inline', [], [$leaf, $text]);
        $remaining = 10;
        $parts = \Symfony\Component\HtmlRenderer\Layout\InlineFormatting::split($wrapper, false, $remaining);
        self::assertNotNull($parts);
        self::assertSame($leaf, $parts[0]->children[0]);
        self::assertSame($image, $parts[0]->children[0]->image);
        self::assertSame($span, $parts[0]->node);
        self::assertLessThan(10, $remaining);
        foreach ([['position' => 'relative'], ['position' => 'absolute'], ['float' => 'left']] as $style) {
            $guarded = new \Symfony\Component\HtmlRenderer\Layout\Box($span, 'inline', [], [new \Symfony\Component\HtmlRenderer\Layout\Box($owner, 'inline', $style, [], null, $image), $text]);
            $remaining = 10;
            self::assertNull(\Symfony\Component\HtmlRenderer\Layout\InlineFormatting::split($guarded, false, $remaining));
            self::assertSame(10, $remaining);
        }
        $layer = new \Symfony\Component\HtmlRenderer\Layout\Box($span, 'inline', [], [new \Symfony\Component\HtmlRenderer\Layout\Box($owner, 'inline', [], [], null, $image, null, null, 1)]);
        $remaining = 10;
        self::assertNull(\Symfony\Component\HtmlRenderer\Layout\InlineFormatting::split($layer, false, $remaining));
        foreach ([['padding' => '1px'], ['border-width' => '1px'], ['opacity' => '.5']] as $style) {
            $decorated = new \Symfony\Component\HtmlRenderer\Layout\Box($span, 'inline', $style, [$leaf, $text]);
            $remaining = 10;
            self::assertNull(\Symfony\Component\HtmlRenderer\Layout\InlineFormatting::split($decorated, false, $remaining));
            self::assertSame(10, $remaining);
        }
        $remaining = 0;
        $this->expectException(\LengthException::class);
        \Symfony\Component\HtmlRenderer\Layout\InlineFormatting::split($wrapper, false, $remaining);
    }

    public static function provideFlows(): iterable
    {
        foreach (['<span id="span">IMAGE</span>', '<span id="span"><a>IMAGE</a></span>'] as $index => $wrapper) {
            yield 'plain '.$index => ['', $wrapper, 40.0, [0.0, 0.0, 20.0, 16.0], [28.0, 0.0], 20.0];
            yield 'prefix '.$index => ['A ', $wrapper, 40.0, [16.0, 0.0, 20.0, 16.0], [0.0, 16.0], 20.0];
        }
        yield 'padding' => ['', '<span id="span" style="padding:0 2px;background:yellow">IMAGE</span>', 40.0, [2.0, 0.0, 20.0, 16.0], [32.0, 0.0], 24.0];
        yield 'border' => ['', '<span id="span" style="border-left:1px solid;border-right:1px solid">IMAGE</span>', 40.0, [1.0, 0.0, 20.0, 16.0], [30.0, 0.0], 22.0];
        yield 'explicit break' => ['', '<span id="span">IMAGE<br></span>', 40.0, [0.0, 0.0, 20.0, 16.0], [0.0, 16.0], 20.0];
        yield 'prefix before explicit break' => ['A ', '<span id="span">IMAGE<br></span>', 40.0, [16.0, 0.0, 20.0, 16.0], [0.0, 16.0], 20.0];
        yield 'atomic countercontrol' => ['', '<span id="span" style="display:inline-block;width:64px;vertical-align:top">IMAGE</span>', 40.0, [0.0, 0.0, 32.0, 16.0], [0.0, 16.0], 64.0];
        yield 'float line room differs from containing width' => ['', '<i style="float:left;width:40px;height:16px"></i><span id="span">IMAGE</span>', 80.0, [40.0, 0.0, 40.0, 16.0], [0.0, 16.0], 40.0];
    }
}
