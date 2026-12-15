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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingFrame;
use Symfony\Component\HtmlRenderer\RenderingResult;

final class ScrollStyleReuseTest extends TestCase
{
    #[DataProvider('viewports')]
    public function testAStableScrollFrameReusesTypographyAndPreservesFreshCallbacksAndPaint(float $width, float $height, float $dpr)
    {
        [$session, $metrics, $callbacks] = $this->session($width, $height, $dpr);
        $document = $session->getDocument();
        $owner = $document->getElementById('s');
        $session->render();
        $session->scroll($owner, 0, 20);
        $session->render();
        $metrics->calls = [];
        $callbacks->calls = [];
        $session->scroll($owner, 0, 40.75);
        $actual = $session->render();
        $hotCalls = $metrics->calls;
        $actualCallbacks = $callbacks->calls;
        $callbacks->calls = [];
        $expected = (new RenderingFrame())->compute($document, $session->getContext(), [[$owner, ['scroll-x' => 0.0, 'scroll-y' => 40.75, 'scroll-direction' => ['bottom']]]]);
        $this->assertSame(iterator_to_array($document->querySelectorAll('html,body,#s,#s p'), false), array_column($actualCallbacks, 0));
        $this->assertSame($callbacks->calls, $actualCallbacks);
        $this->assertSame($expected->getDisplayList()->getOperations(), $actual->getDisplayList()->getOperations());
        foreach ($document->querySelectorAll('*') as $element) {
            $this->assertSame($expected->getComputedStyle($element), $actual->getComputedStyle($element));
            $this->assertEquals($expected->getBounds($element), $actual->getBounds($element));
        }
        $this->assertSame([], $hotCalls);
    }

    #[DataProvider('viewports')]
    public function testReplacingAnElementWithIdenticalMarkupRevokesOldComputedNodeOwnership(float $width, float $height, float $dpr)
    {
        [$session] = $this->session($width, $height, $dpr);
        $document = $session->getDocument();
        $owner = $document->getElementById('s');
        $first = $owner->firstElementChild;
        $style = $session->render()->getComputedStyle($first);
        $session->scroll($owner, 0, 20);
        $session->render();
        $session->scroll($owner, 0, 40);
        $source = $document->saveHtml();
        $replacement = $document->createElement('p');
        $replacement->textContent = $first->textContent;
        $first->replaceWith($replacement);
        $this->assertSame($source, $document->saveHtml());
        $result = $session->render();
        $this->assertSame($style, $result->getComputedStyle($replacement));
        $this->assertSame([], $result->getComputedStyle($first));
        $this->assertNotSame([], $result->getBounds($replacement));
    }

    public function testExplicitInvalidationRecomputesTypographyEvenWithoutSourceChanges()
    {
        [$session, $metrics] = $this->session(390, 844, 1);
        $this->warm($session);
        $metrics->calls = [];
        $session->invalidate();
        $session->render();
        $this->assertNotSame([], $metrics->calls);
    }

    public function testResettingTheSameContextRenewsTheStableMeasurementLifetime()
    {
        [$session, $metrics] = $this->session(390, 844, 1);
        $this->warm($session);
        $context = $session->getContext();
        $metrics->normalScale = 2;
        $session->setContext($context);
        $paragraph = $session->getDocument()->querySelector('p');
        $this->assertSame('38.4px', $session->render()->getComputedStyle($paragraph)['line-height']);
    }

    public function testMutableMeasurementsRemainFreshOnScrollWithoutALifetimePromise()
    {
        [$session, $metrics] = $this->session(390, 844, 1, false);
        $owner = $this->warm($session);
        $metrics->normalScale = 2;
        $metrics->calls = [];
        $session->scroll($owner, 0, 80);
        $result = $session->render();
        $this->assertNotSame([], $metrics->calls);
        $this->assertSame('38.4px', $result->getComputedStyle($owner->firstElementChild)['line-height']);
    }

    public function testSourceMutationsInTheScrollHandlerRequireFreshStyles()
    {
        [$session] = $this->session(390, 844, 1);
        $owner = $this->warm($session);
        $paragraph = $owner->firstElementChild;
        $session->on('scroll', static function () use ($paragraph): void { $paragraph->setAttribute('style', 'color:red'); });
        $session->scroll($owner, 0, 80);
        $this->assertSame('red', $session->render()->getComputedStyle($paragraph)['color']);
    }

    public function testSemanticStateChangesKeepTheirStyleEffectDuringScrolling()
    {
        [$session] = $this->session(390, 844, 1);
        $owner = $this->warm($session);
        $paragraph = $owner->firstElementChild;
        $source = $session->getDocument()->saveHtml();
        $session->scroll($owner, 0, 80);
        $session->setState($paragraph, 'ready');
        $this->assertSame('blue', $session->render()->getComputedStyle($paragraph)['color']);
        $this->assertSame($source, $session->getDocument()->saveHtml());
    }

    public function testAliasedMediaValuesRemainFreshWithoutReplacingTheContext()
    {
        $scheme = 'light';
        $features = ['prefers-color-scheme' => &$scheme];
        $metrics = new ScrollStyleReuseMeasurer();
        $context = new RenderingContext(390, 844, $metrics, null, null, null, $features, null, [], null, null, null, false, true);
        $html = '<style>html,body{margin:0}#s{height:100px;overflow:auto}p{margin:0;color:red}@media(prefers-color-scheme:dark){p{color:blue}}</style><div id="s">'.str_repeat('<p>One two three</p>', 20).'</div>';
        $session = (new HtmlRenderer())->createSession($html, $context);
        $owner = $this->warm($session);
        $scheme = 'dark';
        $session->scroll($owner, 0, 80);
        $this->assertSame('blue', $session->render()->getComputedStyle($owner->firstElementChild)['color']);
    }

    public function testBoundedScalarHostStatesRetainTheirStylesInALargerDocument()
    {
        [$session, $metrics] = $this->session(390, 844, 1, true, 1000, true);
        foreach ($session->getDocument()->querySelectorAll('*') as $element) {
            $session->setState($element, 'ready');
        }
        $owner = $this->warm($session);
        $metrics->calls = [];
        $session->scroll($owner, 0, 80);
        $result = $session->render();
        $this->assertSame('blue', $result->getComputedStyle($owner->firstElementChild)['color']);
        $this->assertSame([], $metrics->calls);
    }

    public function testScrollStateQueriesKeepFollowingTheClampedScrollableSides()
    {
        $metrics = new ScrollStyleReuseMeasurer();
        $context = new RenderingContext(390, 844, $metrics, null, null, null, [], null, [], null, null, null, false, true);
        $session = (new HtmlRenderer())->createSession('<style>section{container-type:scroll-state;height:20px;overflow:auto}p{height:60px;margin:0}@container scroll-state(scrollable:bottom){p{color:red}}</style><section><p>Text</p></section>', $context);
        $paragraph = $session->getDocument()->querySelector('p');
        $owner = $paragraph->parentElement;
        $session->render();
        $session->scroll($owner, 0, 10);
        $this->assertSame('red', $session->render()->getComputedStyle($paragraph)['color']);
        $session->scroll($owner, 0, 999);
        $this->assertNotSame('red', $session->render()->getComputedStyle($paragraph)['color']);
        $session->scroll($owner, 0, 0);
        $this->assertSame('red', $session->render()->getComputedStyle($paragraph)['color']);
    }

    public function testARequiredReplacementCallbackStillThrowsAndCanRecoverAfterScroll()
    {
        $metrics = new ScrollStyleReuseMeasurer();
        $state = new class {
            public bool $fail = false;
        };
        $callback = static function (\Dom\Element $element) use ($state): null {
            if ($state->fail && 's' === $element->id) {
                throw new \RuntimeException('replacement failed');
            }

            return null;
        };
        $context = new RenderingContext(390, 844, $metrics, null, null, null, [], null, [], null, $callback, null, false, true);
        $session = (new HtmlRenderer())->createSession('<style>html,body{margin:0}#s{height:100px;overflow:auto}p{margin:0}</style><div id="s">'.str_repeat('<p>One two three</p>', 20).'</div>', $context);
        $owner = $this->warm($session);
        $state->fail = true;
        $session->scroll($owner, 0, 80);
        try {
            $session->render();
            $this->fail('The replacement callback must run on the scroll frame.');
        } catch (\RuntimeException $error) {
            $this->assertSame('replacement failed', $error->getMessage());
        }
        $state->fail = false;
        $metrics->calls = [];
        $result = $session->render();
        $this->assertNotSame([], $metrics->calls);
        $this->assertSame([0.0, 80.0], $session->getScroll($owner));
        $this->assertNotSame([], $result->getBounds($owner->firstElementChild));
    }

    #[DataProvider('viewports')]
    public function testAttributeNamespaceChangesRevokeStylesEvenWhenHtmlAndElementsAreIdentical(float $width, float $height, float $dpr)
    {
        $html = '<style>#s{height:40px;width:100px;overflow:auto}p{height:200px}[xlink\:href]{color:red}</style><div id="s"><svg height="200"><use xlink:href="#shape"></use></svg><p>Hi</p></div>';
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext($width, $height, null, null, null, null, ['resolution' => $dpr]));
        $document = $session->getDocument();
        $scroller = $document->getElementById('s');
        $use = $document->querySelector('use');
        $before = $session->render();
        $this->assertNotSame('red', $before->getComputedStyle($use)['color']);
        $session->scroll($scroller, 0, 20);
        $session->render();
        $session->scroll($scroller, 0, 40);
        $source = $document->saveHtml();
        $attribute = $use->getAttributeNodeNS('http://www.w3.org/1999/xlink', 'href');
        $this->assertInstanceOf(\Dom\Attr::class, $attribute);
        $use->removeAttributeNS('http://www.w3.org/1999/xlink', 'href');
        $use->setAttribute('xlink:href', '#shape');
        $this->assertNotSame($attribute, $use->getAttributeNode('xlink:href'));
        $this->assertNull($use->getAttributeNode('xlink:href')->namespaceURI);
        $this->assertSame($source, $document->saveHtml());
        $actual = $session->render();
        $expected = (new RenderingFrame())->compute($document, $session->getContext(), [[$scroller, ['scroll-x' => 0.0, 'scroll-y' => 40.0, 'scroll-direction' => ['bottom']]]]);
        $this->assertSame('red', $expected->getComputedStyle($use)['color']);
        $this->assertSame('red', $actual->getComputedStyle($use)['color']);
        $this->assertSame($expected->getDisplayList()->getOperations(), $actual->getDisplayList()->getOperations());
        foreach ($document->querySelectorAll('*') as $element) {
            $this->assertSame($expected->getComputedStyle($element), $actual->getComputedStyle($element));
            $this->assertEquals($expected->getBounds($element), $actual->getBounds($element));
        }
        $this->assertSame([0.0, 40.0], $session->getScroll($scroller));
    }

    public function testScrollFramesOfAContainerQueryPageTakeTheStylesOfEachPassWhileWhatTheyReadHolds()
    {
        $html = '<style>body{container-type:inline-size;margin:0}#s{height:40px;line-height:10px;overflow:auto}#s::scroll-button(up){content:"^"}#s::scroll-button(up):disabled{color:red}@container (min-width:100px){p{color:blue;margin:0}}</style><aside>Card</aside><div id="s">'.str_repeat('<p>One two three</p>', 12).'</div>';
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(320, 240));
        $document = $session->getDocument();
        $owner = $document->getElementById('s');
        $session->render();
        $styles = new \ReflectionProperty(RenderingResult::class, 'styles');
        $results = [];
        $last = 0.0;
        foreach ([10.0, 20.0, 30.0, 0.0, 10.0, 20.0, 30.0] as $index => $y) {
            $session->scroll($owner, 0, $y);
            $results[$index] = $actual = $session->render();
            $scroll = $session->getScroll($owner);
            $expected = (new RenderingFrame())->compute($document, $session->getContext(), [[$owner, ['scroll-x' => 0.0, 'scroll-y' => $scroll[1], 'scroll-direction' => [$scroll[1] > $last ? 'bottom' : 'top']]]]);
            $last = $scroll[1];
            $this->assertSame($expected->getDisplayList()->getOperations(), $actual->getDisplayList()->getOperations(), 'Scrolled to '.$y);
            foreach ($document->querySelectorAll('*') as $element) {
                $this->assertSame($expected->getComputedStyle($element), $actual->getComputedStyle($element));
            }
            $this->assertSame($this->upButtonColor($expected), $this->upButtonColor($actual));
        }
        $this->assertSame('blue', $results[0]->getComputedStyle($owner->firstElementChild)['color']);
        $this->assertSame($styles->getValue($results[1]), $styles->getValue($results[2]), 'A pass reading the same containers takes the styles it gave');
        $this->assertNotSame($styles->getValue($results[2]), $styles->getValue($results[3]), 'A disabled scroll button is styled again');
        $this->assertNotSame('red', $this->upButtonColor($results[2]));
        $this->assertSame('red', $this->upButtonColor($results[3]));
        // The timeline a frame left is the one the next frame finds: the second frame after a change takes its styles
        $this->assertSame($styles->getValue($results[5]), $styles->getValue($results[6]));
    }

    public function testAPassTakingItsStylesAgainGivesTheBoxesWhatItsResolutionGaveThem()
    {
        // The passes never settle, so the frame draws the base pass, whose boxes read the pseudo-elements it resolved
        $html = '<style>html{container-type:scroll-state}body{margin:0}.x{height:400px}@container scroll-state(scrollable:bottom){.x{display:none}}@container scroll-state(scrollable:none){.y::before{content:"A"}}</style><p class="y">y</p><div class="x">x</div>';
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(320, 240));
        $document = $session->getDocument();
        $session->render();
        foreach ([5.0, 10.0, 15.0] as $y) {
            $session->scroll($document->documentElement, 0, $y);
            $expected = (new RenderingFrame())->compute($document, $session->getContext(), [[$document->documentElement, ['scroll-x' => 0.0, 'scroll-y' => $y, 'scroll-direction' => ['bottom']]]]);
            $this->assertSame($expected->getDisplayList()->getOperations(), $session->render()->getDisplayList()->getOperations(), 'Scrolled to '.$y);
        }
    }

    public function testOnlyThePassesFindingASettledTimelineTakeTheirStylesAgain()
    {
        // The base pass starts a transition toward the color the container pass gives again: the container pass is kept
        // while an animation keeps every pass styling again
        foreach (['p{transition:color 1s}' => true, 'p{animation:spin 10s}@keyframes spin{to{padding-left:9px}}' => false] as $css => $kept) {
            $html = '<style>body{container-type:inline-size;margin:0}#s{height:40px;overflow:auto}p{margin:0}'.$css.'@container (min-width:100px){p{color:blue}}</style><div id="s">'.str_repeat('<p>One two three</p>', 12).'</div>';
            $session = (new HtmlRenderer())->createSession($html, new RenderingContext(320, 240));
            $document = $session->getDocument();
            $owner = $document->getElementById('s');
            $session->render();
            $styles = new \ReflectionProperty(RenderingResult::class, 'styles');
            $results = [];
            foreach ([10.0, 20.0, 30.0] as $y) {
                $session->scroll($owner, 0, $y);
                $results[] = $actual = $session->render();
                $expected = (new RenderingFrame())->compute($document, $session->getContext(), [[$owner, ['scroll-x' => 0.0, 'scroll-y' => $y, 'scroll-direction' => ['bottom']]]]);
                $this->assertSame($expected->getDisplayList()->getOperations(), $actual->getDisplayList()->getOperations(), $css.' scrolled to '.$y);
                $this->assertSame('blue', $actual->getComputedStyle($owner->firstElementChild)['color']);
            }
            $this->assertSame($kept, $styles->getValue($results[1]) === $styles->getValue($results[2]), $css);
        }
    }

    #[DataProvider('callbackChanges')]
    public function testADocumentChangedByAReplacedContentCallbackDuringAFrameGetsFreshStylesInTheNextOne(string $css, \Closure $next)
    {
        $mutation = null;
        $resolver = static function (\Dom\Element $element) use (&$mutation): null {
            if (null !== $mutation) {
                [$mutation, $apply] = [null, $mutation];
                $apply();
            }

            return null;
        };
        $context = new RenderingContext(390, 844, new ScrollStyleReuseMeasurer(), null, null, null, [], null, [], null, $resolver, null, false, true);
        $session = (new HtmlRenderer())->createSession('<style>#s{height:100px;overflow:auto}p{margin:0}.hot{color:red}'.$css.'</style><div id="s">'.str_repeat('<p>One two three</p>', 20).'</div>', $context);
        $owner = $this->warm($session);
        $paragraph = $owner->firstElementChild;
        $next($session, $owner);
        $session->render();
        $mutation = static function () use ($paragraph): void { $paragraph->setAttribute('class', 'hot'); };
        $next($session, $owner);
        $session->render();
        $this->assertNull($mutation);
        $next($session, $owner);
        $result = $session->render();
        $this->assertSame('red', $result->getComputedStyle($paragraph)['color']);
        $fresh = (new HtmlRenderer())->createSession($session->getDocument()->saveHtml(), $context);
        $this->assertSame($fresh->render()->getComputedStyle($fresh->getDocument()->querySelector('p'))['color'], $result->getComputedStyle($paragraph)['color']);
    }

    public static function callbackChanges(): iterable
    {
        yield 'scroll' => ['', static function ($session, $owner): void { $session->scroll($owner, 0, $session->getScroll($owner)[1] + 10); }];
        yield 'animation tick' => ['p:last-child{animation:k 100s linear infinite}@keyframes k{to{color:blue}}', static function ($session): void { $session->advance(.1); }];
    }

    public function testFramesOfASmoothScrollReuseTheirStyles()
    {
        [$session, $metrics] = $this->session(390, 844, 1, true, 20, false, '#s{scroll-behavior:smooth;scroll-snap-type:y mandatory}p{scroll-snap-align:start}');
        $owner = $session->getDocument()->getElementById('s');
        $session->render();
        $session->scroll($owner, 0, 200);
        $session->advance(0.02);
        $session->render();
        $session->advance(0.02);
        $session->render();
        $metrics->calls = [];
        $session->advance(0.02);
        $result = $session->render();
        $y = $session->getScroll($owner)[1];
        $this->assertGreaterThan(0.0, $y);
        $this->assertLessThan(200.0, $y);
        $this->assertSame([], $metrics->calls);
        $expected = (new RenderingFrame())->compute($session->getDocument(), $session->getContext(), [[$owner, ['scroll-x' => 0.0, 'scroll-y' => $y]]]);
        $this->assertSame($expected->getComputedStyle($owner->firstElementChild), $result->getComputedStyle($owner->firstElementChild));
    }

    public static function viewports(): iterable
    {
        foreach ([[390.0, 844.0], [768.0, 1024.0], [1440.0, 900.0]] as [$width, $height]) {
            foreach ([1.0, 2.0] as $dpr) {
                yield $width.' '.$dpr => [$width, $height, $dpr];
            }
        }
    }

    private function upButtonColor(RenderingResult $result): ?string
    {
        $walk = static function ($fragment) use (&$walk): ?string {
            if ('scroll-button(up)' === $fragment->pseudoElement) {
                return $fragment->style['color'] ?? null;
            }
            foreach ($fragment->children as $child) {
                if (null !== $color = $walk($child)) {
                    return $color;
                }
            }

            return null;
        };

        return $walk($result->getLayout());
    }

    private function warm(\Symfony\Component\HtmlRenderer\RenderSession $session): \Dom\Element
    {
        $owner = $session->getDocument()->getElementById('s');
        $session->render();
        $session->scroll($owner, 0, 20);
        $session->render();
        $session->scroll($owner, 0, 40);
        $session->render();

        return $owner;
    }

    private function session(float $width, float $height, float $dpr, bool $stable = true, int $paragraphs = 20, bool $links = false, string $css = ''): array
    {
        $metrics = new ScrollStyleReuseMeasurer();
        $callbacks = new class {
            public array $calls = [];
        };
        $resolver = static function (\Dom\Element $element, array $style) use ($callbacks): null {
            $callbacks->calls[] = [$element, $style];

            return null;
        };
        $context = new RenderingContext($width, $height, $metrics, null, null, null, ['resolution' => $dpr], null, [], null, $resolver, null, false, $stable);
        $html = '<style>html,body{margin:0}#s{height:100px;overflow:auto}p{margin:0}p:ready{color:blue}@media(min-width:600px){p{font-size:20px}}'.$css.'</style><div id="s">'.str_repeat($links ? '<p>One two three<a href="#missing">link</a></p>' : '<p>One two three</p>', $paragraphs).'</div>';

        return [(new HtmlRenderer())->createSession($html, $context), $metrics, $callbacks];
    }
}

final class ScrollStyleReuseMeasurer implements TextMeasurerInterface
{
    public array $calls = [];
    public float $normalScale = 1.0;

    public function measure(string $text, FontStyle $font): TextMetrics
    {
        $this->calls[] = [$text, $font];

        $metrics = (new MonospaceTextMeasurer())->measure($text, $font);

        return new TextMetrics($metrics->width, $metrics->ascent, $metrics->descent, $metrics->caretPositions, $metrics->atomicClusterBoundaries, $font->size * 1.2 * $this->normalScale);
    }
}
