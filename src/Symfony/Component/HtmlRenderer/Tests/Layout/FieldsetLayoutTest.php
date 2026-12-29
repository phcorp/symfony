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
use Symfony\Component\HtmlRenderer\RenderingContext;

final class FieldsetLayoutTest extends TestCase
{
    public function testFirstLegendIsLiftedOutOfTheInnerFormattingContext()
    {
        $result = (new HtmlRenderer())->render(
            '<!doctype html><style>html,body{margin:0;font-size:16px;line-height:20px;font-family:Arial}'
            .'fieldset{margin:20px;padding:10px;border:2px solid black;width:200px;box-sizing:border-box}'
            .'legend{display:block;padding:0;width:60px;height:20px;line-height:20px}'
            .'#content{width:40px;height:16px;background:blue}</style><fieldset id="host"><legend id="caption">'
            .'</legend><div id="content"></div></fieldset>',
            new RenderingContext(400, 300),
        );
        $document = $result->getDocument();
        $host = $document->getElementById('host');
        $caption = $document->getElementById('caption');
        $content = $document->getElementById('content');
        $this->assertSame($host, $caption->parentElement);
        $this->assertSame($host, $content->parentElement);
        $bounds = $result->getBounds($host)[0];
        $this->assertSame([20.0, 20.0, 200.0, 58.0], [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
        $bounds = $result->getBounds($caption)[0];
        $this->assertSame([32.0, 20.0, 60.0, 20.0], [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
        $bounds = $result->getBounds($content)[0];
        $this->assertSame([32.0, 50.0, 40.0, 16.0], [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
    }

    public function testLegendIsNotAFlexItemAndOnlyTheFirstEligibleLegendIsLifted()
    {
        $result = (new HtmlRenderer())->render(
            '<!doctype html><style>html,body{margin:0;font-size:16px;line-height:20px}'
            .'fieldset{display:flex;gap:5px;margin:20px;padding:10px;border:2px solid;width:200px;'
            .'box-sizing:border-box}legend{display:block;padding:0;width:60px;height:20px}#hidden{display:none}'
            .'div{width:40px;height:16px}</style><fieldset id="host"><legend id="hidden"></legend>'
            .'<legend id="caption"></legend><div id="one"></div><div id="two"></div></fieldset>',
            new RenderingContext(400, 300),
        );
        $document = $result->getDocument();
        $caption = $result->getBounds($document->getElementById('caption'))[0];
        $first = $result->getBounds($document->getElementById('one'))[0];
        $second = $result->getBounds($document->getElementById('two'))[0];
        $this->assertSame([32.0, 20.0], [$caption->x, $caption->y]);
        $this->assertSame([32.0, 50.0], [$first->x, $first->y]);
        $this->assertSame([77.0, 50.0], [$second->x, $second->y]);
        $this->assertSame([], $result->getBounds($document->getElementById('hidden')));
    }

    public function testBackgroundStartsAtTheLegendCenteredBorderBox()
    {
        $result = (new HtmlRenderer())->render('<!doctype html><style>html,body{margin:0;font-size:16px;line-height:20px}fieldset{margin:20px;padding:10px;border:2px solid black;width:200px;box-sizing:border-box;background:blue}legend{display:block;padding:0;width:60px;height:20px}div{height:16px}</style><fieldset><legend></legend><div></div></fieldset>', new RenderingContext(400, 300));
        $blue = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'rectangle' === $operation['type'] && '#0000ff' === $operation['color']));
        $this->assertCount(1, $blue);
        $this->assertSame([20.0, 29.0, 200.0, 49.0], [$blue[0]['x'], $blue[0]['y'], $blue[0]['width'], $blue[0]['height']]);
    }

    public function testOnlyTheInnerContentBoxScrolls()
    {
        $result = (new HtmlRenderer())->render(
            '<!doctype html><style>html,body{margin:0;font-size:16px;line-height:20px}'
            .'fieldset{margin:20px;padding:10px;border:2px solid;width:200px;height:80px;box-sizing:border-box;'
            .'overflow:auto}legend{display:block;padding:0;width:60px;height:20px}div{height:200px}</style>'
            .'<fieldset id="host"><legend id="caption"></legend><div id="content"></div></fieldset>',
            new RenderingContext(400, 300),
        );
        $document = $result->getDocument();
        $scroll = $result->getScrollGeometry($document->getElementById('host'));
        $this->assertNotNull($scroll);
        $this->assertSame([22.0, 40.0, 196.0, 58.0], [$scroll->port->x, $scroll->port->y, $scroll->port->width, $scroll->port->height]);
        $this->assertSame(220.0, $scroll->content->height);
        $bounds = $result->getBounds($document->getElementById('caption'))[0];
        $this->assertSame([32.0, 20.0], [$bounds->x, $bounds->y]);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('legendCases')]
    public function testLegendEdgeGeometry(string $rules, string $content, array $expected)
    {
        $result = (new HtmlRenderer())->render('<!doctype html><style>html,body{margin:0;font-size:16px;line-height:20px}fieldset{margin:20px;padding:10px;border:2px solid;width:200px;box-sizing:border-box}legend{display:block;padding:0;width:60px;height:20px}#content{height:16px}'.$rules.'</style><fieldset id="host">'.$content.'</fieldset>', new RenderingContext(400, 300));
        $document = $result->getDocument();
        $host = $result->getBounds($document->getElementById('host'))[0];
        $child = $result->getBounds($document->getElementById('content'))[0];
        $this->assertSame($expected, [$host->height, $child->x, $child->y]);
    }

    public static function legendCases(): iterable
    {
        $standard = '<legend></legend><div id="content"></div>';
        yield 'thick top border' => ['fieldset{border-top-width:12px}', $standard, [58.0, 32.0, 50.0]];
        yield 'border taller than legend' => ['fieldset{border-top-width:40px}', $standard, [78.0, 32.0, 70.0]];
        yield 'no border' => ['fieldset{border:0}', $standard, [56.0, 30.0, 50.0]];
        yield 'legend bottom margin' => ['legend{margin:4px 0 6px}', $standard, [64.0, 32.0, 56.0]];
        yield 'second legend remains normal content' => ['', '<legend></legend><legend></legend><div id="content"></div>', [78.0, 32.0, 70.0]];
        yield 'preceding child remains normal content' => ['', '<div style="height:16px"></div><legend></legend><div id="content"></div>', [74.0, 32.0, 66.0]];
        yield 'hidden first legend' => ['', '<legend style="display:none"></legend>'.$standard, [58.0, 32.0, 50.0]];
        yield 'authored inline legend is rendered as a legend' => ['legend{display:inline}', $standard, [58.0, 32.0, 50.0]];
        yield 'floating legend is ordinary content' => ['legend{float:left}', $standard, [44.0, 32.0, 32.0]];
        yield 'positioned legend is ordinary content' => ['legend{position:absolute}', $standard, [40.0, 32.0, 32.0]];
    }

    public function testWheelUsesTheSemanticInnerPortAndKeepsTheLegendStationary()
    {
        $session = (new HtmlRenderer())->createSession(
            '<!doctype html><style>html,body{margin:0;font-size:16px;line-height:20px}'
            .'fieldset{margin:20px;padding:10px;border:2px solid;width:200px;height:80px;box-sizing:border-box;'
            .'overflow:auto}legend{display:block;padding:0;width:60px;height:20px}#content{height:200px}</style>'
            .'<fieldset id="host"><legend id="caption"></legend><div id="content"></div></fieldset>',
            new RenderingContext(400, 300),
        );
        $document = $session->getDocument();
        $host = $document->getElementById('host');
        $caption = $document->getElementById('caption');
        $content = $document->getElementById('content');
        $events = [];
        $session->on('wheel', static function ($event) use (&$events): void { $events[] = $event->target; }, $host);
        $this->assertTrue($session->handleWheel(new \Symfony\Component\HtmlRenderer\Event\WheelEvent(40, 60, 0, 40)));
        $result = $session->render();
        $this->assertSame([0.0, 40.0], $session->getScroll($host));
        $this->assertSame(20.0, $result->getBounds($caption)[0]->y);
        $this->assertSame(10.0, $result->getBounds($content)[0]->y);
        $this->assertSame([$content], $events);
        $this->assertSame($content, $result->getElementAt(40, 60));
        $this->assertSame($caption, $result->getElementAt(40, 25));
        $this->assertTrue($session->handleWheel(new \Symfony\Component\HtmlRenderer\Event\WheelEvent(40, 60, 0, 1000)));
        $this->assertSame([0.0, 162.0], $session->getScroll($host));
    }

    public function testLegendBorderGapUsesDisjointClipsWithoutDuplicatingAlpha()
    {
        $result = (new HtmlRenderer())->render(
            '<!doctype html><style>html,body{margin:0;font-size:16px;line-height:20px}'
            .'fieldset{margin:20px;padding:10px;border:2px solid rgba(0,0,0,.5);width:200px;box-sizing:border-box;'
            .'background:rgba(0,0,255,.5)}legend{display:block;padding:0;width:60px;height:20px}div{height:16px}'
            .'</style><fieldset><legend></legend><div></div></fieldset>',
            new RenderingContext(400, 300),
        );
        $operations = $result->getDisplayList()->getOperations();
        $this->assertCount(1, array_filter($operations, static fn (array $operation): bool => 'rectangle' === $operation['type']));
        foreach ([[40.0, 30.0, 0], [25.0, 30.0, 1], [100.0, 30.0, 1], [40.0, 77.0, 1]] as [$x, $y, $expected]) {
            $clips = [];
            $painted = 0;
            foreach ($operations as $operation) {
                if ('push-clip' === $operation['type']) {
                    $clips[] = $operation;
                } elseif ('pop-clip' === $operation['type']) {
                    array_pop($clips);
                } elseif ('border' === $operation['type']) {
                    $inside = static fn (array $rect): bool => $x >= $rect['x'] && $x < $rect['x'] + $rect['width'] && $y >= $rect['y'] && $y < $rect['y'] + $rect['height'];
                    if ($inside($operation) && !array_any($clips, static fn (array $clip): bool => !$inside($clip))) {
                        ++$painted;
                    }
                }
            }
            $this->assertSame($expected, $painted);
        }
    }

    public function testBackgroundPatternsUseTheShiftedFieldsetBorderBox()
    {
        $result = (new HtmlRenderer())->render(
            '<!doctype html><style>html,body{margin:0;font-size:16px;line-height:20px}'
            .'fieldset{margin:20px;padding:10px;border:2px solid;width:200px;box-sizing:border-box;'
            .'background-image:linear-gradient(red,blue);background-origin:border-box}'
            .'legend{display:block;padding:0;width:60px;height:20px}div{height:16px}</style><fieldset><legend>'
            .'</legend><div></div></fieldset>',
            new RenderingContext(400, 300),
        );
        $gradients = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'gradient' === $operation['type']));
        $this->assertCount(1, $gradients);
        $this->assertSame(49.0, $gradients[0]['pattern']['y']['size']);
        $this->assertSame(29.0, $gradients[0]['y']);
    }

    public function testAutoHeightMaximumConstrainsTheInnerScrollport()
    {
        $result = (new HtmlRenderer())->render(
            '<!doctype html><style>html,body{margin:0;font-size:16px;line-height:20px}'
            .'fieldset{margin:20px;padding:10px;border:2px solid;width:200px;max-height:80px;'
            .'box-sizing:border-box;overflow:auto}legend{display:block;padding:0;width:60px;height:20px}'
            .'div{height:200px}</style><fieldset id="host"><legend></legend><div></div></fieldset>',
            new RenderingContext(400, 300),
        );
        $host = $result->getDocument()->getElementById('host');
        $this->assertSame(80.0, $result->getBounds($host)[0]->height);
        $scroll = $result->getScrollGeometry($host);
        $this->assertNotNull($scroll);
        $this->assertSame(58.0, $scroll->port->height);
        $this->assertSame(162.0, $scroll->maxY);
    }

    public function testFocusRevealAndClickKeepThePrincipalAndInnerOwnerIdentity()
    {
        $session = (new HtmlRenderer())->createSession(
            '<!doctype html><style>html,body{margin:0;font-size:16px;line-height:20px}'
            .'fieldset{margin:20px;padding:10px;border:2px solid;width:200px;height:80px;box-sizing:border-box;'
            .'overflow:auto}legend{display:block;padding:0;width:60px;height:20px}#spacer{height:190px}'
            .'#target{height:10px}</style><fieldset id="host"><legend id="caption"></legend><div id="spacer">'
            .'</div><div id="target" tabindex="0"></div></fieldset>',
            new RenderingContext(400, 300),
        );
        $document = $session->getDocument();
        $host = $document->getElementById('host');
        $target = $document->getElementById('target');
        $before = $session->render()->getBounds($host);
        // like Element.getClientRects() in Chrome, the anonymous content box is no box of the fieldset
        $this->assertCount(1, $before);
        $this->assertSame([20.0, 20.0, 200.0, 80.0], [$before[0]->x, $before[0]->y, $before[0]->width, $before[0]->height]);
        $session->focus($target);
        $this->assertSame($target, $session->getFocusedElement());
        $this->assertSame([0.0, 152.0], $session->getScroll($host));
        $result = $session->render();
        $this->assertSame(20.0, $result->getBounds($document->getElementById('caption'))[0]->y);
        $this->assertSame(88.0, $result->getBounds($target)[0]->y);
        $this->assertEquals($before, $result->getBounds($host));
        $clicked = [];
        $session->on('click', static function ($event) use (&$clicked): void { $clicked[] = $event->target; }, $host);
        $this->assertSame($target, $session->handlePointerAt(40, 90, true));
        $this->assertSame([$target], $clicked);
    }

    public function testDocumentDefaultsUseTheMeasuredFieldsetAndLegendSpacing()
    {
        $result = (new HtmlRenderer())->render('<!doctype html><style>html,body{margin:0;font-size:16px;line-height:20px}legend{width:60px}#content{height:16px}</style><fieldset id="host"><legend id="caption">Contact</legend><div id="content"></div></fieldset>', new RenderingContext(400, 300));
        $document = $result->getDocument();
        $bounds = $result->getBounds($document->getElementById('host'))[0];
        $this->assertSame([2.0, 0.0, 396.0], [$bounds->x, $bounds->y, $bounds->width]);
        $this->assertEqualsWithDelta(53.59375, $bounds->height, .02);
        $bounds = $result->getBounds($document->getElementById('content'))[0];
        $this->assertSame(16.0, $bounds->x);
        $this->assertEqualsWithDelta(25.59375, $bounds->y, .02);
        $this->assertSame(368.0, $bounds->width);
    }

    public function testMinimumContentIncludesTheRenderedLegendAndAuthorCanDisableIt()
    {
        foreach (['' => 84.0, 'min-width:0' => 24.0] as $override => $expected) {
            $result = (new HtmlRenderer())->render('<!doctype html><style>html,body{margin:0;font-size:16px;line-height:20px}fieldset{margin:0;padding:10px;border:2px solid;width:10px;box-sizing:border-box;'.$override.'}legend{padding:0;width:60px;height:20px}div{width:40px;height:16px}</style><fieldset id="host"><legend></legend><div></div></fieldset>', new RenderingContext(400, 300));
            $this->assertSame($expected, $result->getBounds($result->getDocument()->getElementById('host'))[0]->width);
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('sizingCases')]
    public function testSizingMatchesChrome(string $style, bool $twoChildren, float $width, float $height)
    {
        $result = (new HtmlRenderer())->render(
            '<!doctype html><style>html,body{margin:0;font-size:16px;line-height:20px}'
            .'fieldset{margin:20px;padding:10px;border:2px solid;width:200px;box-sizing:border-box;'
            .$style
            .'}legend{padding:0;width:60px;height:20px}div{width:40px;height:16px}</style><fieldset id="host"><legend></legend><div></div>'
            .($twoChildren ? '<div></div>' : '')
            .'</fieldset>',
            new RenderingContext(400, 300),
        );
        $bounds = $result->getBounds($result->getDocument()->getElementById('host'))[0];
        $this->assertSame([$width, $height], [$bounds->width, $bounds->height]);
    }

    public static function sizingCases(): iterable
    {
        yield 'natural legend minimum' => ['width:10px', false, 84.0, 58.0];
        yield 'author removes automatic minimum' => ['width:10px;min-width:0', false, 24.0, 58.0];
        yield 'content box width' => ['width:100px;box-sizing:content-box', false, 124.0, 58.0];
        yield 'inline shrink to fit' => ['display:inline-block;width:auto', false, 84.0, 58.0];
        yield 'nowrap flex minimum' => ['display:flex;width:10px;gap:5px', true, 109.0, 58.0];
        yield 'wrapping flex minimum' => ['display:flex;width:10px;gap:5px;flex-wrap:wrap', true, 84.0, 79.0];
        yield 'inline flex keeps inner solver' => ['display:inline-flex;width:auto;gap:5px', true, 109.0, 58.0];
        yield 'minimum wins maximum' => ['max-width:30px', false, 84.0, 58.0];
        yield 'author maximum with zero minimum' => ['max-width:30px;min-width:0', false, 30.0, 58.0];
        yield 'content box height' => ['height:80px;box-sizing:content-box;overflow:auto', false, 224.0, 104.0];
        yield 'legend floors specified height' => ['height:10px;overflow:auto', false, 200.0, 42.0];
        yield 'legend floors maximum height' => ['max-height:10px;overflow:auto', false, 200.0, 42.0];
        yield 'minimum height' => ['min-height:80px;overflow:auto', false, 200.0, 80.0];
    }

    public function testProportionalLegendMeasurementsRemainFractional()
    {
        $measurer = new class implements \Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface {
            public function measure(string $text, \Symfony\Component\HtmlRenderer\Font\FontStyle $font): \Symfony\Component\HtmlRenderer\Font\TextMetrics
            {
                $width = 0.0;
                foreach (str_split($text) as $character) {
                    $width += match ($character) {
                        'W' => 9.3, 'i' => 2.8, default => 4.0,
                    };
                }

                return new \Symfony\Component\HtmlRenderer\Font\TextMetrics($width, 14, 4);
            }
        };
        $result = (new HtmlRenderer())->render('<!doctype html><style>html,body{margin:0;font-size:16px;line-height:20px}fieldset{margin:0;padding:10px;border:2px solid;width:100px;box-sizing:border-box}legend{padding:0}</style><fieldset><legend id="caption">Wi</legend></fieldset>', new RenderingContext(400, 300, $measurer));
        // The advance of 12.1 of its text, rounded up to layout units of 1/64 pixel like Chrome's
        $this->assertSame(775 / 64, $result->getBounds($result->getDocument()->getElementById('caption'))[0]->width);
    }

    public function testExplicitAutoInlineWidthUsesTheExistingIntrinsicSizingPath()
    {
        foreach (['', 'width:auto'] as $width) {
            $result = (new HtmlRenderer())->render('<!doctype html><style>html,body{margin:0;font-size:16px;line-height:20px}#host{display:inline-block;'.$width.'}#content{width:40px;height:16px}</style><span id="host"><span id="content" style="display:block"></span></span>', new RenderingContext(400, 300));
            $this->assertSame(40.0, $result->getBounds($result->getDocument()->getElementById('host'))[0]->width);
        }
    }

    public function testInlineFlexIntrinsicGapUsesOnlyInFlowVisibleItems()
    {
        foreach (['row', 'row-reverse'] as $direction) {
            foreach (['nowrap', 'wrap'] as $wrap) {
                $result = (new HtmlRenderer())->render(
                    '<!doctype html><style>html,body{margin:0}#host{display:inline-flex;width:auto;gap:2px 5px;flex-direction:'
                    .$direction
                    .';flex-wrap:'
                    .$wrap
                    .'}#host>span{display:block;width:40px;height:16px}</style><div id="host"><span></span><span></span>'
                    .'<span style="display:none"></span><span style="position:absolute"></span></div>',
                    new RenderingContext(400, 300),
                );
                $this->assertSame(85.0, $result->getBounds($result->getDocument()->getElementById('host'))[0]->width);
            }
        }
    }

    public function testFieldsetDocumentPolicyRespectsSchemeAndAuthorColors()
    {
        foreach (['light' => 239, 'dark' => 59] as $scheme => $channel) {
            foreach (['' => null, 'fieldset{border-color:red}' => [1.0, 0.0, 0.0]] as $override => $expected) {
                $result = (new HtmlRenderer())->render('<!doctype html><style>html{color-scheme:'.$scheme.'}'.$override.'</style><fieldset><div style="height:16px"></div></fieldset>', new RenderingContext(400, 300));
                $borders = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'border' === $operation['type']));
                $this->assertNotEmpty($borders);
                $color = \Symfony\Component\HtmlRenderer\Css\ColorValue::parse($borders[0]['color'], $scheme);
                $this->assertSame([$expected ?? [$channel / 255, $channel / 255, $channel / 255], 1.0], $color);
            }
        }
    }

    public function testExplicitUserAgentProfileDoesNotAcquireDocumentFieldsetDefaults()
    {
        $result = (new HtmlRenderer())->render('<!doctype html><fieldset id="host"><div style="height:16px"></div></fieldset>', new RenderingContext(400, 300, null, null, null, null, [], ''));
        $bounds = $result->getBounds($result->getDocument()->getElementById('host'))[0];
        $this->assertSame([0.0, 0.0, 400.0, 16.0], [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
        $this->assertSame([], array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'border' === $operation['type'])));
    }

    public function testRowFlexMinimumContentMatchesChromeForNoWrapAndWrap()
    {
        foreach (['nowrap' => 85.0, 'wrap' => 40.0] as $wrap => $expected) {
            $result = (new HtmlRenderer())->render('<!doctype html><style>html,body{margin:0}#host{display:inline-flex;width:min-content;gap:5px;flex-wrap:'.$wrap.'}#host>div{width:40px;height:16px}</style><div id="host"><div></div><div></div></div>', new RenderingContext(400, 300));
            $this->assertSame($expected, $result->getBounds($result->getDocument()->getElementById('host'))[0]->width);
        }
    }

    public function testAnonymousContentInheritsLayoutAndRadiiButNotPrincipalPaintEffects()
    {
        $result = (new HtmlRenderer())->render('<!doctype html><style>fieldset{width:200px;height:200px;box-shadow:0 0 red;isolation:isolate;border-radius:20px;overflow:hidden}</style><fieldset id="host"><legend>Caption</legend><div>Body</div></fieldset>', new RenderingContext(400, 300));
        $host = $result->getDocument()->getElementById('host');
        $owned = [];
        $visit = static function ($fragment) use (&$visit, &$owned, $host): void {
            if ($fragment->node === $host) {
                $owned[] = $fragment;
            }
            foreach ($fragment->children as $child) {
                $visit($child);
            }
        };
        $visit($result->getLayout());
        $this->assertCount(2, $owned);
        $this->assertArrayHasKey('box-shadow', $owned[0]->style);
        $this->assertArrayNotHasKey('box-shadow', $owned[1]->style);
        $this->assertArrayNotHasKey('isolation', $owned[1]->style);
        $this->assertSame([20.0, 20.0], \Symfony\Component\HtmlRenderer\Paint\RoundedRectangle::radii($owned[1], $owned[1]->bounds)[0]);
        $this->assertSame('hidden', $owned[1]->style['overflow-x']);
    }

    public function testShadowPaintingPreservesTheLegendAdjustedBorderBox()
    {
        $result = new HtmlRenderer()->render('<!doctype html><style>html,body{margin:0;font-size:16px;line-height:20px}fieldset{margin:20px;padding:10px;border:2px solid;width:200px;box-sizing:border-box;box-shadow:3px 4px blue}legend{padding:0;width:60px;height:20px}div{width:40px;height:16px}</style><fieldset id="host"><legend></legend><div></div></fieldset>', new RenderingContext(400, 300));
        $operations = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'box-shadow' === $operation['type']));
        $this->assertCount(1, $operations);
        $this->assertSame([20.0, 29.0, 200.0, 49.0], [$operations[0]['x'], $operations[0]['y'], $operations[0]['width'], $operations[0]['height']]);
        $this->assertSame([3.0, 4.0], [$operations[0]['layers'][0]['x'], $operations[0]['layers'][0]['y']]);
        $layout = $result->getLayout();
        $visit = static function ($fragment) use (&$visit): void {
            if (null !== $fragment->fieldset) {
                self::assertNotNull($fragment->shadows);
            }
            foreach ($fragment->children as $child) {
                $visit($child);
            }
        };
        $visit($layout);
    }

    public function testScrollButtonIsOutsideTheUnchangedSemanticFieldset()
    {
        $session = (new HtmlRenderer())->createSession(
            '<!doctype html><style>html,body{margin:0;font-size:16px;line-height:20px}'
            .'fieldset{margin:20px;padding:10px;border:2px solid;width:200px;height:80px;box-sizing:border-box;'
            .'overflow:auto}legend{padding:0;width:60px;height:20px}#content{height:200px}'
            .'fieldset::scroll-button(down){content:"Down";width:20px;height:10px;padding:0;border:0;color:blue;'
            .'vertical-align:top}fieldset::scroll-button(down):disabled{color:red}</style><fieldset id="host">'
            .'<legend id="caption"></legend><div id="content"></div></fieldset>',
            new RenderingContext(400, 300),
        );
        $document = $session->getDocument();
        $host = $document->getElementById('host');
        $caption = $document->getElementById('caption');
        $source = $document->saveHtml();
        $result = $session->render();
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($host, $caption->parentElement);
        $this->assertSame(2, $host->childNodes->length);
        $bounds = $result->getBounds($host)[0];
        $this->assertSame([20.0, 20.0, 200.0, 80.0], [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
        $this->assertSame(20.0, $result->getBounds($caption)[0]->y);
        $scroll = $result->getScrollGeometry($host);
        $this->assertSame([22.0, 40.0, 196.0, 58.0], [$scroll->port->x, $scroll->port->y, $scroll->port->width, $scroll->port->height]);
        $this->assertSame(162.0, $scroll->maxY);
        $button = $result->getBounds($host, 'scroll-button(down)')[0];
        $this->assertSame([0.0, 120.0, 20.0, 10.0], [$button->x, $button->y, $button->width, $button->height]);
        $this->assertSame($host, $session->handlePointerAt(5, 121, true));
        // Like Chrome, 87.5% of the 58px port, rounded down
        $this->assertSame(50.0, $session->getScroll($host)[1]);
        $this->assertSame(20.0, $session->render()->getBounds($caption)[0]->y);
        $this->assertTrue($session->handleWheel(new \Symfony\Component\HtmlRenderer\Event\WheelEvent(40, 60, 0, 10)));
        $this->assertSame(60.0, $session->getScroll($host)[1]);
        $session->scroll($host, 0, 162);
        $text = array_values(array_filter($session->render()->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type'] && 'Down' === $operation['text']));
        $this->assertSame([[1.0, 0.0, 0.0], 1.0], \Symfony\Component\HtmlRenderer\Css\ColorValue::parse($text[0]['color']));
    }

    public function testSiblingControlPreservesTheOriginalFieldsetFlexItem()
    {
        $result = (new HtmlRenderer())->render(
            '<!doctype html><style>html,body{margin:0;font-size:16px;line-height:20px}'
            .'#row{display:flex;width:300px;align-items:flex-start}'
            .'fieldset{flex:1;min-width:0;margin:20px;padding:10px;border:2px solid;width:200px;height:80px;'
            .'box-sizing:border-box;overflow:auto}legend{padding:0;width:60px;height:20px}#content{height:200px}'
            .'#aside{width:50px;height:10px;flex-shrink:0}'
            .'fieldset::scroll-button(down){content:"Down";width:20px;height:10px;padding:0;border:0;'
            .'vertical-align:top}</style><section id="row"><fieldset id="host"><legend></legend><div id="content">'
            .'</div></fieldset><aside id="aside"></aside></section>',
            new RenderingContext(400, 300),
        );
        $document = $result->getDocument();
        $host = $document->getElementById('host');
        $this->assertSame(2, $document->getElementById('row')->childNodes->length);
        $this->assertSame($document->getElementById('row'), $host->parentElement);
        $this->assertSame(190.0, $result->getBounds($host)[0]->width);
        $this->assertSame(250.0, $result->getBounds($document->getElementById('aside'))[0]->x);
        $button = $result->getBounds($host, 'scroll-button(down)')[0];
        $this->assertSame([230.0, 0.0, 20.0], [$button->x, $button->y, $button->width]);
        $this->assertSame(162.0, $result->getScrollGeometry($host)->maxY);
    }

    public function testBaselineButtonDisplayCanBeReplacedByProfileAndAuthor()
    {
        foreach ([['', '', 32.0, 'inline-block'], ['::scroll-button(*){display:block}', '', 400.0, 'block'], ['::scroll-button(*){display:block}', 'fieldset::scroll-button(down){display:inline-block}', 32.0, 'inline-block']] as [$profile, $author, $expected, $expectedDisplay]) {
            $result = (new HtmlRenderer())->render(
                '<!doctype html><style>html,body{margin:0;font-size:16px;line-height:20px}'
                .'fieldset{margin:20px;padding:10px;border:2px solid;width:200px;height:80px;box-sizing:border-box;'
                .'overflow:auto}legend{padding:0;width:60px;height:20px}div{height:200px}'
                .'fieldset::scroll-button(down){content:"Down";height:10px}'
                .$author
                .'</style><fieldset id="host"><legend></legend><div></div></fieldset>',
                new RenderingContext(400, 300, null, null, null, null, [], $profile),
            );
            $this->assertSame($expected, $result->getBounds($result->getDocument()->getElementById('host'), 'scroll-button(down)')[0]->width);
            $display = null;
            $visit = static function ($fragment) use (&$visit, &$display): void {
                if (null === $display && 'scroll-button(down)' === $fragment->pseudoElement) {
                    $display = $fragment->style['display'];
                }
                foreach ($fragment->children as $child) {
                    $visit($child);
                }
            };
            $visit($result->getLayout());
            $this->assertSame($expectedDisplay, $display);
        }
    }

    public function testSiblingControlPreservesTheOriginalFieldsetGridItem()
    {
        $result = (new HtmlRenderer())->render(
            '<!doctype html><style>html,body{margin:0;font-size:16px;line-height:20px}'
            .'#row{display:grid;width:300px;grid-template-columns:230px 20px 50px;align-items:start}'
            .'fieldset{min-width:0;margin:20px;padding:10px;border:2px solid;width:auto;height:80px;'
            .'box-sizing:border-box;overflow:auto}legend{padding:0;width:60px;height:20px}#content{height:200px}'
            .'#aside{width:50px;height:10px}'
            .'fieldset::scroll-button(down){content:"Down";width:20px;height:10px;padding:0;border:0;'
            .'vertical-align:top}</style><section id="row"><fieldset id="host"><legend></legend><div id="content">'
            .'</div></fieldset><aside id="aside"></aside></section>',
            new RenderingContext(400, 300),
        );
        $document = $result->getDocument();
        $host = $document->getElementById('host');
        $this->assertSame(2, $document->getElementById('row')->childNodes->length);
        $this->assertSame(190.0, $result->getBounds($host)[0]->width);
        $this->assertSame(250.0, $result->getBounds($document->getElementById('aside'))[0]->x);
        $this->assertSame(230.0, $result->getBounds($host, 'scroll-button(down)')[0]->x);
        $this->assertSame(162.0, $result->getScrollGeometry($host)->maxY);
    }
}
