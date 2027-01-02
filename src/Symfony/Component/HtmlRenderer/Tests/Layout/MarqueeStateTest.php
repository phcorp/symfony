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
use Symfony\Component\HtmlRenderer\Event\DocumentEvent;
use Symfony\Component\HtmlRenderer\Event\PointerEvent;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class MarqueeStateTest extends TestCase
{
    #[DataProvider('viewports')]
    public function testNewlyInsertedContentStartsAtItsOwnCreationTime(int $width, int $height, int $dpr)
    {
        $session = new HtmlRenderer()->createSession('<style>body{margin:0;font:16px/16px monospace}marquee{width:48px;height:16px}</style>', new RenderingContext($width, $height, null, null, null, null, ['resolution' => $dpr]));
        $session->render();
        $session->advance(5);
        $session->render();
        $element = $session->getDocument()->createElement('marquee');
        $element->textContent = 'Hi';
        $element->setAttribute('scrollamount', '8');
        $session->getDocument()->body->appendChild($element);
        $this->assertSame(48.0, $session->render()->getBounds($element->firstChild)[0]->x);
        $session->advance(.085);
        $this->assertEqualsWithDelta(40.0, $session->render()->getBounds($element->firstChild)[0]->x, .00001);
    }

    #[DataProvider('viewports')]
    public function testSlideRequestsFramesOnlyUntilItsMotionFinishes(int $width, int $height, int $dpr)
    {
        $session = new HtmlRenderer()->createSession('<style>body{margin:0;font:16px/16px monospace}marquee{width:48px;height:16px}</style><marquee behavior="slide" scrollamount="8">Hi</marquee>', new RenderingContext($width, $height, null, null, null, null, ['resolution' => $dpr]));
        $element = $session->getDocument()->querySelector('marquee');
        $session->render();
        $this->assertTrue($session->isAnimating());
        $session->advance(.51);
        $this->assertEqualsWithDelta(0.0, $session->render()->getBounds($element->firstChild)[0]->x, .00001);
        $this->assertFalse($session->isAnimating());
    }

    #[DataProvider('viewports')]
    public function testRemovedAndHiddenContentDoesNotKeepRequestingFrames(int $width, int $height, int $dpr)
    {
        $session = new HtmlRenderer()->createSession('<style>body{margin:0;font:16px/16px monospace}marquee{width:48px;height:16px}</style><marquee>Hi</marquee>', new RenderingContext($width, $height, null, null, null, null, ['resolution' => $dpr]));
        $element = $session->getDocument()->querySelector('marquee');
        $session->render();
        $this->assertTrue($session->isAnimating());
        $element->setAttribute('hidden', '');
        $session->render();
        $this->assertFalse($session->isAnimating());
        $session->advance(5);
        $element->removeAttribute('hidden');
        $this->assertSame(48.0, $session->render()->getBounds($element->firstChild)[0]->x);
        $this->assertTrue($session->isAnimating());
        $element->remove();
        $this->assertFalse($session->isAnimating());
        $session->render();
        $this->assertFalse($session->isAnimating());
    }

    #[DataProvider('viewports')]
    public function testFiniteElapsedTimeCannotProduceNonfiniteGeometry(int $width, int $height, int $dpr)
    {
        $session = new HtmlRenderer()->createSession('<style>body{margin:0;font:16px/16px monospace}marquee{width:48px;height:16px}</style><marquee scrollamount="8">Hi</marquee>', new RenderingContext($width, $height, null, null, null, null, ['resolution' => $dpr]));
        $element = $session->getDocument()->querySelector('marquee');
        $session->render();
        $session->advance(\PHP_FLOAT_MAX);
        foreach ($session->render()->getBounds($element->firstChild) as $rect) {
            $this->assertTrue(is_finite($rect->x));
            $this->assertGreaterThanOrEqual(-16.0, $rect->x);
            $this->assertLessThanOrEqual(48.0, $rect->x);
        }
    }

    #[DataProvider('viewports')]
    public function testHitTestingFollowsTheClippedMovingContent(int $width, int $height, int $dpr)
    {
        $session = new HtmlRenderer()->createSession('<style>body{margin:0;font:16px/16px monospace}marquee{width:48px;height:16px}</style><marquee scrollamount="8"><a href="https://example.test/next">Hi</a></marquee>', new RenderingContext($width, $height, null, null, null, null, ['resolution' => $dpr]));
        $link = $session->getDocument()->querySelector('a');
        $source = $session->getDocument()->saveHtml();
        $events = [];
        $session->on('link', static function (DocumentEvent $event) use (&$events): void { $events[] = $event->data['href']; });
        $this->assertNotSame($link, $session->render()->getElementAt(4, 8));
        $session->advance(.085);
        $result = $session->render();
        $this->assertEqualsWithDelta(40.0, $result->getBounds($link)[0]->x, .00001);
        $this->assertSame($link, $result->getElementAt(42, 8));
        $this->assertNotSame($link, $result->getElementAt(50, 8));
        $session->handlePointer(new PointerEvent('down', 42, 8));
        $session->handlePointer(new PointerEvent('up', 42, 8));
        $this->assertSame(['https://example.test/next'], $events);
        $this->assertSame($source, $session->getDocument()->saveHtml());
    }

    public static function viewports(): iterable
    {
        foreach ([[390, 844], [768, 1024], [1440, 900]] as [$width, $height]) {
            foreach ([1, 2] as $dpr) {
                yield $width.'x'.$height.'x'.$dpr => [$width, $height, $dpr];
            }
        }
    }
}
