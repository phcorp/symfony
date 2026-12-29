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
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\Paint\Painter;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingResult;
use Symfony\Component\HtmlRenderer\Resource\ImageResource;
use Symfony\Component\HtmlRenderer\Text\TextSelection;

final class RtlAtomicInlineTest extends TestCase
{
    #[DataProvider('supportedCases')]
    public function testCompleteContextsAndExistingPassingControls(string $html, array $expected)
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html>'.$html.'<style>p{letter-spacing:calc(8px - 1ch)}</style>', new RenderingContext(320, 240, new MonospaceTextMeasurer()));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $owners = [];
        foreach ($expected as $id => $x) {
            $owners[$id] = $document->querySelector('#'.$id);
        }
        $result = $session->render();
        foreach ($expected as $id => $x) {
            $this->assertSame((float) $x, $result->getBounds($owners[$id])[0]->x, $id);
            $this->assertSame($owners[$id], $document->querySelector('#'.$id));
        }
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($document, $result->getDocument());
    }

    public static function supportedCases(): iterable
    {
        $positions = [
            'ltr-image-latin' => ['a' => 0.0],
            'rtl-image-latin' => ['a' => 304.0],
            'ltr-latin-image' => ['a' => 16.0],
            'rtl-latin-image' => ['a' => 288.0],
            'rtl-image-hebrew' => ['a' => 304.0],
            'rtl-hebrew-image' => ['a' => 280.0],
            'rtl-latin-sandwich' => ['a' => 288.0],
            'rtl-images-only' => ['a' => 304.0, 'b' => 288.0],
            'ltr-images-only' => ['a' => 0.0, 'b' => 16.0],
            'rtl-image-hebrew-image' => ['a' => 304.0, 'b' => 256.0],
            'ltr-image-hebrew-image' => ['a' => 0.0, 'b' => 48.0],
            'rtl-linked' => ['a' => 304.0],
            'rtl-nested' => ['a' => 304.0],
            'rtl-ltr-span' => ['a' => 288.0],
            'rtl-bdi' => ['a' => 288.0],
            'rtl-plaintext' => ['a' => 0.0],
            'rtl-float-left' => ['a' => 0.0],
            'rtl-float-right' => ['a' => 304.0],
            'rtl-absolute' => ['a' => 10.0],
            'rtl-inline-block' => ['a' => 304.0],
            'rtl-wrapped' => ['a' => 24.0, 'b' => 0.0],
            'ltr-wrapped' => ['a' => 0.0, 'b' => 0.0],
        ];
        foreach (json_decode(file_get_contents(__DIR__.'/../Fixtures/rtl-atomic-inline.json'), true) as $case) {
            if (isset($positions[$case['name']])) {
                yield $case['name'] => [$case['html'], $positions[$case['name']]];
            }
        }
    }

    public function testAllOriginalInputsKeepTheirSourceAndComputedDirection()
    {
        foreach (json_decode(file_get_contents(__DIR__.'/../Fixtures/rtl-atomic-inline.json'), true) as $case) {
            $session = (new HtmlRenderer())->createSession('<!doctype html>'.$case['html'].'<style>p{letter-spacing:calc(8px - 1ch)}</style>', new RenderingContext(320, 240));
            $document = $session->getDocument();
            $source = $document->saveHtml();
            $owner = $document->querySelector('#p');
            $result = $session->render();
            $this->assertSame($case['direction'], $result->getComputedStyle($owner)['direction']);
            $this->assertSame($source, $document->saveHtml());
            $this->assertSame($owner, $document->querySelector('#p'));
        }
    }

    public function testUnequalNeutralWidthsKeepFractionalStartCenterAndEndAlignment()
    {
        foreach (['start' => 289.25, 'center' => 144.625, 'end' => 0.0] as $align => $left) {
            $html = '<style>body,p{margin:0}p{direction:rtl;text-align:'.$align.'}span{display:inline-block;height:16px}#a{width:10.25px}#b{width:20.5px}</style><p><span id="a"></span><span id="b"></span></p>';
            $session = (new HtmlRenderer())->createSession($html, new RenderingContext(320, 160));
            $result = $session->render();
            $a = $result->getBounds($session->getDocument()->querySelector('#a'))[0];
            $b = $result->getBounds($session->getDocument()->querySelector('#b'))[0];
            $this->assertSame([$left + 20.5, 10.25], [$a->x, $a->width]);
            $this->assertSame([$left, 20.5], [$b->x, $b->width]);
        }
    }

    public function testTransparentLinkCarrierKeepsItsHitAndDisplayListOwner()
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"><rect width="16" height="16" fill="red"/></svg>';
        $html = '<style>body,p{margin:0;font:16px/16px monospace}</style><p dir="rtl"><a id="link" href="/image"><span><img id="image" src="data:image/svg+xml,'.rawurlencode($svg).'"></span> X</a></p>';
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(320, 160));
        $document = $session->getDocument();
        $owner = $document->querySelector('#image');
        $link = $document->querySelector('#link');
        $source = $document->saveHtml();
        $result = $session->render();
        $this->assertSame(304.0, $result->getBounds($owner)[0]->x);
        $this->assertSame($owner, $result->getElementAt(312, 8));
        $this->assertSame($link, $owner->parentElement->parentElement);
        $images = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'svg' === $op['type']));
        $this->assertCount(1, $images);
        $this->assertSame('/image', $images[0]['href']);
        $this->assertSame($source, $document->saveHtml());
    }

    public function testAsymmetricCarrierPaddingKeepsItsPhysicalSides()
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"><rect width="16" height="16"/></svg>';
        $html = '<style>body,p{margin:0;font:16px/16px monospace}#carrier{padding-left:4px;padding-right:8px}</style><p dir="rtl"><span id="carrier"><img src="data:image/svg+xml,'.rawurlencode($svg).'"> X</span></p>';
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(320, 160));
        $result = $session->render();
        $carrier = $result->getBounds($session->getDocument()->querySelector('#carrier'))[0];
        $parts = [];
        $walk = static function ($fragment) use (&$walk, &$parts): void {
            if (null !== $fragment->image || null !== $fragment->text && '' !== $fragment->text) {
                $parts[] = $fragment->bounds;
            } else {
                foreach ($fragment->children as $child) {
                    $walk($child);
                }
            }
        };
        $walk($result->getLayout());
        $this->assertSame(4.0, min(\array_map(static fn ($bounds): float => $bounds->x - $carrier->x, $parts)));
        $this->assertSame(8.0, $carrier->width - max(\array_map(static fn ($bounds): float => $bounds->x - $carrier->x + $bounds->width, $parts)));
    }

    public function testAtomicDescendantKeepsItsOriginalAbsoluteContainingBlock()
    {
        $html = '<style>body,p{margin:0;font:16px/16px monospace}p{position:relative}#atom{display:inline-block;width:16px;height:16px}#badge{position:absolute;left:0;top:0;width:4px;height:4px;background:red}</style><p dir="rtl"><span id="atom"><i id="badge"></i></span> X</p>';
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(320, 160));
        $document = $session->getDocument();
        $result = $session->render();
        $this->assertSame(304.0, $result->getBounds($document->querySelector('#atom'))[0]->x);
        $badge = $result->getBounds($document->querySelector('#badge'))[0];
        $this->assertSame([0.0, 0.0, 4.0, 4.0], [$badge->x, $badge->y, $badge->width, $badge->height]);
        $this->assertSame($document->querySelector('#badge'), $result->getElementAt(2, 2));
    }

    public function testCaretMapAndSelectionStayLocalToTheMovedShapedRun()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p id="p"><img id="a"> X</p>');
        $owner = $document->querySelector('#p');
        $imageOwner = $document->querySelector('#a');
        $textOwner = $owner->lastChild;
        $selection = new TextSelection(1, 1);
        $measurer = new class implements TextMeasurerInterface {
            public function measure(string $text, FontStyle $font): TextMetrics
            {
                $metrics = (new MonospaceTextMeasurer())->measure($text, $font);

                return ' X' === $text ? new TextMetrics($metrics->width, $metrics->ascent, $metrics->descent, [8, 0, 16], [0, 1, 2]) : $metrics;
            }
        };
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"><rect width="16" height="16"/></svg>';
        $box = new Box($owner, 'block', ['direction' => 'rtl', 'font-size' => '16px', 'line-height' => '16px'], [new Box($imageOwner, 'inline', [], [], null, ImageResource::fromString($svg)), new Box($textOwner, 'inline', ['direction' => 'rtl', 'text-shadow' => '0 0 transparent'], [], ' X', null, $selection)]);
        $fragment = (new LayoutEngine($measurer))->layout($box, 320, 160);
        $displayList = (new Painter($measurer))->paint($fragment);
        $result = new RenderingResult($document, new \SplObjectStorage(), $fragment, $displayList, $measurer);
        $carets = array_values(array_filter($displayList->getOperations(), static fn (array $op): bool => 'caret' === $op['type']));
        $this->assertCount(1, $carets);
        $this->assertSame(288.0, $carets[0]['x']);
        $this->assertSame(1, $result->getTextPosition($owner, 288, 8));
        $this->assertSame(0, $result->getTextPosition($owner, 296, 8));
        $this->assertSame(2, $result->getTextPosition($owner, 303, 8));
        $this->assertSame($imageOwner, $result->getElementAt(312, 8));
        $runs = [];
        $walk = static function ($part) use (&$walk, &$runs): void {
            if (null !== $part->run) {
                $runs[] = $part->run;
            }
            foreach ($part->children as $child) {
                $walk($child);
            }
        };
        $walk($fragment);
        $this->assertCount(1, $runs);
        $this->assertSame($selection, $runs[0]->selection);
        $this->assertSame([8, 0, 16], $runs[0]->caretPositions);
    }

    public function testAnIsolatedMarkerKeepsItsOwnCompleteNeutralContext()
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"><rect width="16" height="16" fill="red"/></svg>';
        $html = '<style>body,ul{margin:0}li::marker{content:url("data:image/svg+xml,'.rawurlencode($svg).'") " "}</style><ul dir="rtl"><li id="item">item</li></ul>';
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(320, 160));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $owner = $document->querySelector('#item');
        $result = $session->render();
        $markers = $result->getBounds($owner, 'marker');
        $this->assertSame([280.0, 24.0], [$markers[0]->x, $markers[0]->width]);
        $images = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'svg' === $op['type']));
        $this->assertCount(1, $images);
        $this->assertSame([288.0, 16.0], [$images[0]['x'], $images[0]['width']]);
        $this->assertSame('rtl', $result->getComputedStyle($owner)['direction']);
        $this->assertSame($source, $document->saveHtml());
    }

    public function testAnExactlyFittingNeutralRowIsStillOneCompleteContext()
    {
        $html = '<style>body,p{margin:0}p{direction:rtl;width:32px}span{display:inline-block;height:16px}#a{width:10.25px}#b{width:21.75px}</style><p><span id="a"></span><span id="b"></span></p>';
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(320, 160));
        $result = $session->render();
        $a = $result->getBounds($session->getDocument()->querySelector('#a'))[0];
        $b = $result->getBounds($session->getDocument()->querySelector('#b'))[0];
        $this->assertSame([21.75, 10.25], [$a->x, $a->width]);
        $this->assertSame([0.0, 21.75], [$b->x, $b->width]);
    }

    #[DataProvider('individualTransformCases')]
    public function testIndividualTransformsKeepTheSameGeneralFallbackAsAnEquivalentContext(string $role, string $property, string $value)
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"><rect width="16" height="16" fill="red"/></svg>';
        $image = '<img id="image" src="data:image/svg+xml,'.rawurlencode($svg).'">';
        $content = 'atomic' === $role ? str_replace('id="image"', 'id="image" style="'.$property.':'.$value.'"', $image).' X' : '<span id="carrier" style="'.$property.':'.$value.'">'.$image.' X</span>';
        $css = '<style>body{margin:0;font:16px/16px monospace}#context{margin:0;position:relative;width:320px}i.empty{display:block;height:0}</style>';
        $frames = [];
        foreach (['', '<i class="empty"></i>'] as $before) {
            $session = (new HtmlRenderer())->createSession($css.'<div id="context" dir="rtl">'.$before.$content.'</div>', new RenderingContext(320, 240));
            $document = $session->getDocument();
            $owner = $document->querySelector('#image');
            $source = $document->saveHtml();
            $result = $session->render();
            $bounds = $result->getBounds($owner)[0];
            $frames[] = [[$bounds->x, $bounds->y, $bounds->width, $bounds->height], array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => \in_array($op['type'], ['svg', 'push-transform', 'pop-transform'], true)))];
            $actor = 'atomic' === $role ? $owner : $document->querySelector('#carrier');
            $this->assertSame($value, $result->getComputedStyle($actor)[$property]);
            $this->assertSame($owner, $document->querySelector('#image'));
            $this->assertSame($source, $document->saveHtml());
            if ('carrier' === $role) {
                // Like Chrome, an inline box ignores its transforms: it is laid out and painted as without them
                $plain = (new HtmlRenderer())->createSession($css.'<div id="context" dir="rtl">'.$before.str_replace(' style="'.$property.':'.$value.'"', '', $content).'</div>', new RenderingContext(320, 240));
                $plainResult = $plain->render();
                $plainBounds = $plainResult->getBounds($plain->getDocument()->querySelector('#image'))[0];
                $this->assertSame([[$plainBounds->x, $plainBounds->y, $plainBounds->width, $plainBounds->height], array_values(array_filter($plainResult->getDisplayList()->getOperations(), static fn (array $op): bool => \in_array($op['type'], ['svg', 'push-transform', 'pop-transform'], true)))], $frames[array_key_last($frames)]);
            }
        }
        $this->assertSame($frames[1], $frames[0]);
    }

    public static function individualTransformCases(): iterable
    {
        $fixture = json_decode(file_get_contents(__DIR__.'/../Fixtures/rtl-atomic-boundaries.json'), true);
        foreach ($fixture['transforms'] as $case) {
            yield $case['role'].' '.$case['property'] => [$case['role'], $case['property'], $case['value']];
        }
    }

    public function testOneCompleteLeafKeepsItsMixedDirectionShapingAndCaretMap()
    {
        $fixture = json_decode(file_get_contents(__DIR__.'/../Fixtures/rtl-atomic-boundaries.json'), true);
        $runs = [];
        foreach ($fixture['shapedRuns'] as $run) {
            $runs[$run['text']] = $run;
        }
        $measurer = new class($runs) implements TextMeasurerInterface {
            public array $directions = [];

            public function __construct(private readonly array $runs)
            {
            }

            public function measure(string $text, FontStyle $font): TextMetrics
            {
                $metrics = (new MonospaceTextMeasurer())->measure($text, $font);
                if (!isset($this->runs[$text])) {
                    return $metrics;
                }
                $this->directions[] = $font->direction;
                $run = $this->runs[$text];

                return new TextMetrics($run['width'], $metrics->ascent, $metrics->descent, $run['carets'], range(0, \count($run['carets']) - 1));
            }
        };
        foreach ($fixture['shapedRuns'] as $case) {
            $session = (new HtmlRenderer())->createSession('<!doctype html>'.$case['html'].'<style>p{letter-spacing:calc(8px - 1ch);text-shadow:0 0 transparent}</style>', new RenderingContext(320, 240, $measurer));
            $document = $session->getDocument();
            $source = $document->saveHtml();
            $owner = $document->querySelector('#p');
            $result = $session->render();
            foreach ($case['atoms'] as $id => $x) {
                $this->assertSame((float) $x, $result->getBounds($document->querySelector('#'.$id))[0]->x);
            }
            $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']));
            $this->assertCount(1, $text);
            $this->assertSame($case['text'], $text[0]['text']);
            $this->assertSame([$case['textX'], $case['width'], 'rtl'], [$text[0]['x'], $text[0]['width'], $text[0]['direction']]);
            $maps = [];
            $walk = static function ($part) use (&$walk, &$maps): void {
                if (null !== $part->run) {
                    $maps[] = $part->run->caretPositions;
                }
                foreach ($part->children as $child) {
                    $walk($child);
                }
            };
            $walk($result->getLayout());
            $this->assertSame([$case['carets']], $maps);
            $unique = array_count_values(\array_map(\strval(...), $case['carets']));
            foreach ($case['carets'] as $offset => $advance) {
                if (1 === $unique[(string) $advance]) {
                    $this->assertSame($offset, $result->getTextPosition($owner, $case['textX'] + $advance, 8));
                }
            }
            $this->assertSame('rtl', $result->getComputedStyle($owner)['direction']);
            $this->assertSame($source, $document->saveHtml());
        }
        $this->assertNotEmpty($measurer->directions);
        $this->assertSame(['rtl'], array_values(array_unique($measurer->directions)));
    }
}
