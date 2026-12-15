<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Event\KeyboardEvent;
use Symfony\Component\HtmlRenderer\Event\PointerEvent;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class ImageMapBehaviorTest extends TestCase
{
    public function testCoordinatesRemainCssPixelsAndFirstRegionIncludesItsBoundary()
    {
        $session = (new HtmlRenderer())->createSession(file_get_contents(__DIR__.'/Fixtures/ImageMap.html'), new RenderingContext(200, 100));
        $document = $session->getDocument();
        $image = $document->querySelector('img');
        $a = $document->querySelector('#a');
        $b = $document->querySelector('#b');
        self::assertSame($a, $session->render()->hitTest(32, 8));
        self::assertSame($b, $session->render()->hitTest(32.1, 8));
        $image->setAttribute('style', 'width:128px');
        self::assertSame($a, $session->render()->hitTest(24, 8));
        self::assertSame($b, $session->render()->hitTest(40, 8));
        self::assertSame($image, $session->render()->hitTest(80, 8));
    }

    public function testMapAndCoordinateMutationsKeepNativeIdentity()
    {
        $session = (new HtmlRenderer())->createSession(file_get_contents(__DIR__.'/Fixtures/ImageMap.html'), new RenderingContext(200, 100));
        $document = $session->getDocument();
        $image = $document->querySelector('img');
        $area = $document->querySelector('#a');
        self::assertSame($area, $session->render()->hitTest(8, 8));
        $area->setAttribute('coords', '16,0,32,32');
        self::assertSame($image, $session->render()->hitTest(8, 8));
        $area->setAttribute('coords', '0,0,32,32');
        self::assertSame($area, $session->render()->hitTest(8, 8));
        $image->setAttribute('usemap', '#missing');
        self::assertSame($image, $session->render()->hitTest(8, 8));
        $image->setAttribute('usemap', '#nav');
        self::assertSame($area, $session->render()->hitTest(8, 8));
        $area->remove();
        self::assertSame($image, $session->render()->hitTest(8, 8));
    }

    public function testDisplayListRetainsScalarRegionsAndTheirResolvedLinks()
    {
        $source = file_get_contents(__DIR__.'/Fixtures/ImageMap.html');
        $session = (new HtmlRenderer())->createSession($source, new RenderingContext(200, 100));
        $serialized = $session->getDocument()->saveHtml();
        $operations = $session->render()->getDisplayList()->getOperations();
        $images = array_values(array_filter($operations, static fn (array $operation) => isset($operation['image-map'])));
        self::assertCount(1, $images);
        self::assertSame([
            ['shape' => 'rect', 'coords' => [0.0, 0.0, 32.0, 32.0], 'href' => 'https://example.com/a'],
            ['shape' => 'rect', 'coords' => [32.0, 0.0, 64.0, 32.0], 'href' => 'https://example.com/b'],
        ], $images[0]['image-map']);
        self::assertSame($operations, unserialize(serialize($operations), ['allowed_classes' => false]));
        self::assertSame($serialized, $session->getDocument()->saveHtml());
        $image = $session->getDocument()->querySelector('img');
        $image->removeAttribute('usemap');
        self::assertSame([], array_values(array_filter($session->render()->getDisplayList()->getOperations(), static fn (array $operation) => isset($operation['image-map']))));
    }

    public function testImageTransformAndOverflowClippingUseTheExistingPaintWitness()
    {
        $source = file_get_contents(__DIR__.'/Fixtures/ImageMap.html');
        $session = (new HtmlRenderer())->createSession($source, new RenderingContext(200, 100));
        $document = $session->getDocument();
        $image = $document->querySelector('img');
        $a = $document->querySelector('#a');
        $image->setAttribute('style', 'transform:translate(10.5px,5.25px)');
        self::assertSame($a, $session->render()->hitTest(18.5, 13.25));
        self::assertNotSame($a, $session->render()->hitTest(8, 8));
        $image->removeAttribute('style');
        $port = $document->createElement('div');
        $port->setAttribute('style', 'width:20px;height:16px;overflow:hidden');
        $image->replaceWith($port);
        $port->appendChild($image);
        self::assertSame($a, $session->render()->hitTest(8, 8));
        self::assertNotSame($document->querySelector('#b'), $session->render()->hitTest(40, 8));
        self::assertNotSame($a, $session->render()->hitTest(8, 24));
    }

    public function testFiniteDistantCircleDoesNotMatchBecauseItsSquaresOverflow()
    {
        $session = (new HtmlRenderer())->createSession(file_get_contents(__DIR__.'/Fixtures/ImageMap.html'), new RenderingContext(200, 100));
        $document = $session->getDocument();
        $area = $document->querySelector('#a');
        $area->setAttribute('shape', 'circle');
        $area->setAttribute('coords', '1e308,1e308,1e307');
        self::assertSame($document->querySelector('img'), $session->render()->hitTest(8, 8));
    }

    public function testModalImageCanUseAreasOutsideTheDialogSemanticSubtree()
    {
        $session = (new HtmlRenderer())->createSession(file_get_contents(__DIR__.'/Fixtures/ImageMap.html'), new RenderingContext(200, 100));
        $document = $session->getDocument();
        $image = $document->querySelector('img');
        $dialog = $document->createElement('dialog');
        $dialog->setAttribute('style', 'width:64px;height:32px;padding:0;border:0');
        $image->replaceWith($dialog);
        $dialog->appendChild($image);
        $session->showModal($dialog);
        $area = $document->querySelector('#a');
        $links = [];
        $session->on('link', static function ($event) use (&$links) { $links[] = $event->target; });
        $bounds = $session->render()->getBounds($image)[0];
        $x = $bounds->x + 8;
        $y = $bounds->y + 8;
        self::assertSame($area, $session->render()->hitTest($x, $y));
        $session->handlePointer(new PointerEvent('down', $x, $y));
        $session->handlePointer(new PointerEvent('up', $x, $y));
        self::assertSame([$area], $links);
        self::assertSame($area, $session->getFocusedElement());
    }

    public function testPressedAreaIsActiveAndFocusRemainsInItsSemanticAncestors()
    {
        $session = (new HtmlRenderer())->createSession(file_get_contents(__DIR__.'/Fixtures/ImageMap.html').'<style>:active{opacity:.5}:focus-within{z-index:42}</style>', new RenderingContext(200, 100));
        $document = $session->getDocument();
        $area = $document->querySelector('#a');
        $session->handlePointer(new PointerEvent('down', 8, 8));
        $result = $session->render();
        foreach ([$document->documentElement, $document->body, $document->querySelector('map')] as $element) {
            self::assertSame(1.0, (float) ($result->getComputedStyle($element)['opacity'] ?? 1), $element->localName);
            self::assertSame('42', $result->getComputedStyle($element)['z-index'] ?? 'auto', $element->localName);
        }
        self::assertSame(0.5, (float) $result->getComputedStyle($area)['opacity']);
        self::assertSame($area, $session->getFocusedElement());
        self::assertSame('auto', $result->getComputedStyle($document->querySelector('img'))['z-index'] ?? 'auto');
    }

    public function testAreaDefaultsUseAPointerWithoutAnchorTextDecoration()
    {
        $session = (new HtmlRenderer())->createSession(file_get_contents(__DIR__.'/Fixtures/ImageMap.html'), new RenderingContext(200, 100));
        $document = $session->getDocument();
        $area = $document->querySelector('#a');
        $result = $session->render();
        self::assertSame('pointer', $result->getComputedStyle($area)['cursor'] ?? 'auto');
        self::assertSame($result->getComputedStyle($document->body)['color'], $result->getComputedStyle($area)['color']);
        self::assertSame('none', $result->getComputedStyle($area)['text-decoration-line'] ?? 'none');
        $area->removeAttribute('href');
        self::assertSame('auto', $session->render()->getComputedStyle($area)['cursor'] ?? 'auto');
        $area->setAttribute('href', '#top');
        $area->setAttribute('style', 'cursor:crosshair');
        self::assertSame('crosshair', $session->render()->getComputedStyle($area)['cursor']);
        $svg = $document->createElementNS('http://www.w3.org/2000/svg', 'svg');
        $foreign = $document->createElementNS('http://www.w3.org/2000/svg', 'area');
        $foreign->setAttribute('href', '#top');
        $svg->appendChild($foreign);
        $document->body->appendChild($svg);
        self::assertSame('auto', $session->render()->getComputedStyle($foreign)['cursor'] ?? 'auto');
        $explicit = (new HtmlRenderer())->createSession(file_get_contents(__DIR__.'/Fixtures/ImageMap.html'), new RenderingContext(200, 100, null, null, null, null, [], ''));
        self::assertSame('auto', $explicit->render()->getComputedStyle($explicit->getDocument()->querySelector('#a'))['cursor'] ?? 'auto');
    }

    public function testHoverBelongsToTheAreaInsteadOfItsSemanticAncestors()
    {
        $session = (new HtmlRenderer())->createSession(file_get_contents(__DIR__.'/Fixtures/ImageMap.html').'<style>:hover{opacity:.5}</style>', new RenderingContext(200, 100));
        $document = $session->getDocument();
        $session->handlePointer(new PointerEvent('move', 8, 8));
        $result = $session->render();
        foreach ([$document->documentElement, $document->body, $document->querySelector('map'), $document->querySelector('img')] as $element) {
            self::assertSame(1.0, (float) ($result->getComputedStyle($element)['opacity'] ?? 1), $element->localName);
        }
        self::assertSame(0.5, (float) $result->getComputedStyle($document->querySelector('#a'))['opacity']);
    }

    public function testShapeHitsMatchTheMeasuredChromeBoundaries()
    {
        foreach (json_decode(file_get_contents(__DIR__.'/Fixtures/ImageMapChrome.json'), true, 512, \JSON_THROW_ON_ERROR)['controls'] as $case) {
            $session = (new HtmlRenderer())->createSession(file_get_contents(__DIR__.'/Fixtures/ImageMap.html'), new RenderingContext(200, 100));
            $document = $session->getDocument();
            $document->querySelector('#b')->remove();
            $area = $document->querySelector('#a');
            $area->setAttribute('shape', $case['shape']);
            $area->setAttribute('coords', $case['coords']);
            foreach ($case['hits'] as [$x, $y, $id]) {
                self::assertSame($document->getElementById($id), $session->render()->hitTest($x, $y), $case['shape'].' '.$case['coords'].' '.$x.','.$y);
            }
        }
    }

    public function testImageAssociationControlsModalInertnessAndFocus()
    {
        foreach (['normal', 'map-inert', 'area-inert', 'image-inert', 'outside-first'] as $mode) {
            $session = (new HtmlRenderer())->createSession(file_get_contents(__DIR__.'/Fixtures/ImageMap.html'), new RenderingContext(200, 100));
            $document = $session->getDocument();
            $image = $document->querySelector('img');
            $area = $document->querySelector('#a');
            $dialog = $document->createElement('dialog');
            $dialog->setAttribute('style', 'width:64px;height:32px;padding:0;border:0');
            $image->replaceWith($dialog);
            $dialog->appendChild($image);
            if ('map-inert' === $mode) {
                $area->parentElement->setAttribute('inert', '');
            } elseif ('area-inert' === $mode) {
                $area->setAttribute('inert', '');
            } elseif ('image-inert' === $mode) {
                $image->setAttribute('inert', '');
            } elseif ('outside-first' === $mode) {
                $document->body->prepend($image->cloneNode());
            }
            $session->showModal($dialog);
            $links = [];
            $session->on('link', static function ($event) use (&$links) { $links[] = $event->target; });
            $bounds = $session->render()->getBounds($image)[0];
            $session->handlePointer(new PointerEvent('down', $bounds->x + 8, $bounds->y + 8));
            $session->handlePointer(new PointerEvent('up', $bounds->x + 8, $bounds->y + 8));
            self::assertSame('image-inert' === $mode ? [] : [$area], $links, $mode);
            self::assertSame(!\in_array($mode, ['image-inert', 'outside-first'], true), $area === $session->getFocusedElement(), $mode);
        }
    }

    public function testDefaultRegionIgnoresCoordinatesAndWinsInDocumentOrder()
    {
        $session = (new HtmlRenderer())->createSession(file_get_contents(__DIR__.'/Fixtures/ImageMap.html'), new RenderingContext(200, 100));
        $document = $session->getDocument();
        $area = $document->querySelector('#a');
        $area->setAttribute('shape', 'default');
        $area->setAttribute('coords', 'junk');
        self::assertSame($area, $session->render()->hitTest(40, 8));
    }

    public function testRegionsReceivePointerActivationAndKeyboardFocus()
    {
        $session = (new HtmlRenderer())->createSession(file_get_contents(__DIR__.'/Fixtures/ImageMap.html'), new RenderingContext(200, 100));
        $document = $session->getDocument();
        $a = $document->querySelector('#a');
        $b = $document->querySelector('#b');
        $links = [];
        $session->on('link', static function ($event) use (&$links) { $links[] = $event->target; });
        self::assertSame($a, $session->render()->hitTest(8, 8));
        self::assertSame($b, $session->render()->hitTest(40, 8));
        $session->handlePointer(new PointerEvent('down', 40, 8));
        $session->handlePointer(new PointerEvent('up', 40, 8));
        self::assertSame([$b], $links);
        $session->focus($a);
        $session->key(new KeyboardEvent('Enter'));
        self::assertSame([$b, $a], $links);
        $session->focusNext();
        self::assertSame($b, $session->getFocusedElement());
    }
}
