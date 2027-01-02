<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Css;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Event\PointerEvent;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class RetainedButtonLabelTest extends TestCase
{
    #[DataProvider('provideScenes')]
    public function testButtonTextFollowsItsActualAncestorHoverChain(string $html, int $width, int $height, int $resolution)
    {
        $session = new HtmlRenderer()->createSession($html, new RenderingContext($width, $height, null, null, null, null, ['resolution' => $resolution]));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $button = $document->getElementById('b');
        $this->assertInstanceOf(\Dom\HTMLElement::class, $button);
        $this->assertSame('button', $button->localName);
        $label = $button->querySelector('.label');
        foreach ([false, true, false] as $hover) {
            $before = $session->render();
            $bounds = $before->getBounds($button)[0];
            $session->handlePointer(new PointerEvent('move', $hover ? $bounds->x + 1 : -1, $hover ? $bounds->y + 1 : -1));
            $result = $session->render();
            $text = implode('', array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $op) => 'text' === $op['type']), 'text'));
            $this->assertSame($hover ? 'Text Edit it' : 'Text it', $text);
            $this->assertSame($hover ? 'inline' : 'none', $result->getComputedStyle($label)['display']);
            $this->assertSame($button, $document->getElementById('b'));
            $this->assertSame($source, $document->saveHtml());
            $this->assertNull($session->getFocusedElement());
        }
    }

    #[DataProvider('provideViewports')]
    public function testRemovingTheButtonReleasesItsLabelFromRenderingMetadata(int $width, int $height, int $resolution)
    {
        $html = '<style>.label { display: none } @media (min-width: 40ch) { .label { display: inline } }</style><div><button id="b"><span class="label">Edit </span>it</button></div><p>Other</p>';
        $session = new HtmlRenderer()->createSession($html, new RenderingContext($width, $height, null, null, null, null, ['resolution' => $resolution]));
        $document = $session->getDocument();
        $session->render();
        $button = $document->getElementById('b');
        $label = $button->querySelector('.label');
        $reference = \WeakReference::create($label);
        unset($label);
        $this->assertNotNull($reference->get());
        $button->remove();
        unset($button);
        $session->render();
        while (gc_collect_cycles() > 0) {
        }
        $this->assertNull($reference->get());
        $this->assertNull($document->getElementById('b'));
        $this->assertSame('Other', implode('', array_column(array_filter($session->render()->getDisplayList()->getOperations(), static fn (array $op) => 'text' === $op['type']), 'text')));
    }

    public static function provideScenes(): iterable
    {
        foreach ([
            'wrappers' => '<style>.label { display: none } .card:hover .label { display: inline }</style><div><div class="card" id="card"><div><p>Text <button id="b"><span class="label">Edit </span>it</button></p></div></div></div>',
            'direct ancestor' => '<style>.label { display: none } .card:hover .label { display: inline }</style><div class="card" id="card"><p>Text <button id="b"><span class="label">Edit </span>it</button></p></div>',
        ] as $name => $html) {
            foreach (self::provideViewports() as $viewport => [$width, $height, $resolution]) {
                yield $name.' '.$viewport => [$html, $width, $height, $resolution];
            }
        }
    }

    public static function provideViewports(): iterable
    {
        foreach ([[390, 844], [768, 1024], [1440, 900]] as [$width, $height]) {
            foreach ([1, 2] as $resolution) {
                yield $width.'x'.$height.'@'.$resolution => [$width, $height, $resolution];
            }
        }
    }
}
