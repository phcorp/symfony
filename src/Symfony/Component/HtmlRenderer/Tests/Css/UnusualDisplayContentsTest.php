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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;

final class UnusualDisplayContentsTest extends TestCase
{
    #[DataProvider('elements')]
    public function testUnusualHtmlElementsComputeContentsToNoneWithoutReplacingOrPaintingThem(string $tag, int $width, int $height, int $resolution)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body,p{margin:0;padding:0}#target{display:contents}#target::before{content:"Before"}#target::after{content:"After target"}body.shown #target{display:block}</style><main><p id="after">After</p></main>');
        $target = $document->createElement($tag);
        $target->id = 'target';
        $target->setAttribute('tabindex', '0');
        if ('select' === $tag) {
            $option = $document->createElement('option');
            $option->textContent = 'Value';
            $target->appendChild($option);
        } elseif (!\in_array($tag, ['br', 'wbr', 'embed', 'img', 'input'], true)) {
            $target->textContent = 'Value';
        }
        if ('img' === $tag) {
            $target->setAttribute('src', 'memory:target.png');
        }
        $after = $document->getElementById('after');
        $after->before($target);
        $loaded = $replaced = [];
        $loader = new ResourceLoader(static function (string $source) use (&$loaded): ?string {
            $loaded[] = $source;

            return null;
        });
        $context = new RenderingContext($width, $height, null, $loader, null, null, ['resolution' => $resolution], null, [], null, static function (\Dom\Element $element, array $style) use (&$replaced): null {
            if ('target' === $element->id) {
                $replaced[] = $element;
            }

            return null;
        });
        $session = (new HtmlRenderer())->createSession($document, $context);
        $source = $document->saveHtml();
        $result = $session->render();
        self::assertSame('none', $result->getComputedStyle($target)['display']);
        self::assertSame([], $result->getBounds($target));
        self::assertSame([], $result->getBounds($target, 'before'));
        self::assertSame([], $result->getBounds($target, 'after'));
        self::assertSame(['After'], array_values(array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']), 'text')));
        self::assertSame([], $loaded);
        self::assertSame([], $replaced);
        self::assertFalse($session->focusNext());
        self::assertSame($target, $document->getElementById('target'));
        self::assertSame($source, $document->saveHtml());
        $document->body->classList->add('shown');
        $session->invalidate();
        self::assertSame('block', $session->render()->getComputedStyle($target)['display']);
        self::assertContains($target, $replaced);
        $document->body->classList->remove('shown');
        $session->invalidate();
        $hidden = $session->render();
        self::assertSame('none', $hidden->getComputedStyle($target)['display']);
        self::assertSame([], $hidden->getBounds($target));
        self::assertSame($target, $document->getElementById('target'));
    }

    public function testVariablesAndAnimationSchedulingUseTheNormalizedPrincipalDisplay()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>@keyframes pulse{from{opacity:0}to{opacity:1}}#target{--mode:contents;display:var(--mode);animation:pulse 1s linear infinite}</style><input id="target" value="Value"><p>After</p>', new RenderingContext(390, 844));
        $target = $session->getDocument()->getElementById('target');
        self::assertSame('none', $session->render()->getComputedStyle($target)['display']);
        self::assertFalse($session->isAnimating());
        $target->setAttribute('style', '--mode:block');
        $session->invalidate();
        self::assertSame('block', $session->render()->getComputedStyle($target)['display']);
        self::assertTrue($session->isAnimating());
        $session->advance(.5);
        self::assertEqualsWithDelta(.5, (float) $session->render()->getComputedStyle($target)['opacity'], 1e-9);
        $target->setAttribute('style', '--mode:CoNtEnTs');
        $session->invalidate();
        self::assertSame('none', $session->render()->getComputedStyle($target)['display']);
        self::assertFalse($session->isAnimating());
        self::assertSame([], $session->render()->getBounds($target));
    }

    public function testAnimatedDisplayValuesAreNormalizedAfterTheTimelineRuns()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>@keyframes unbox{from,to{display:contents}}#target{display:block;animation:unbox 1s linear both}</style><select id="target"><option>Value</option></select><p>After</p>', new RenderingContext(390, 844));
        $target = $session->getDocument()->getElementById('target');
        $result = $session->render();
        self::assertSame('none', $result->getComputedStyle($target)['display']);
        self::assertSame([], $result->getBounds($target));
        $session->advance(.5);
        $animated = $session->render();
        self::assertSame('none', $animated->getComputedStyle($target)['display']);
        self::assertSame([], $animated->getBounds($target));
    }

    public function testOrdinaryHtmlAndForeignNamesDoNotTakeTheUnusualHtmlPolicy()
    {
        foreach (['button', 'fieldset', 'legend', 'div', 'span'] as $tag) {
            $session = (new HtmlRenderer())->createSession('<!doctype html><style>#target{display:contents}</style><'.$tag.' id="target"><span id="child">Visible</span></'.$tag.'><p>After</p>', new RenderingContext(768, 1024));
            $document = $session->getDocument();
            $result = $session->render();
            self::assertSame('contents', $result->getComputedStyle($document->getElementById('target'))['display'], $tag);
            self::assertNotEmpty($result->getBounds($document->getElementById('child')), $tag);
        }
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>#target{display:contents}</style><main></main>');
        $foreign = $document->createElementNS('urn:fixture', 'select');
        $foreign->setAttribute('id', 'target');
        $document->querySelector('main')->appendChild($foreign);
        $result = (new HtmlRenderer())->render($document, new RenderingContext(768, 1024));
        self::assertSame('contents', $result->getComputedStyle($foreign)['display']);
    }

    public static function elements(): iterable
    {
        foreach (['br', 'wbr', 'meter', 'progress', 'canvas', 'embed', 'object', 'audio', 'iframe', 'img', 'video', 'input', 'textarea', 'select'] as $tag) {
            foreach (['mobile' => [390, 844], 'tablet' => [768, 1024], 'desktop' => [1440, 900]] as $viewport => [$width, $height]) {
                foreach ([1, 2] as $resolution) {
                    yield $tag.' '.$viewport.' @'.$resolution => [$tag, $width, $height, $resolution];
                }
            }
        }
    }
}
