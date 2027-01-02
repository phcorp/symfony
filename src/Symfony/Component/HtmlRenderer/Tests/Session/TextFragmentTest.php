<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Session;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Content\ContentLayout;
use Symfony\Component\HtmlRenderer\Content\IntrinsicSize;
use Symfony\Component\HtmlRenderer\Content\ReplacedContentInterface;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderSession;

final class TextFragmentTest extends TestCase
{
    public function testOrdinaryFramesDoNotRetainTextSourceRecords()
    {
        $session = self::session('<p>target</p>');
        $this->assertSame([], $session->render()->getTextSources());
        $this->assertTrue($session->navigate(':~:text=target'));
        $this->assertNotSame([], $session->render()->getTextSources());
        $this->assertFalse($session->navigate(''));
        $this->assertSame([], $session->render()->getTextSources());
        $this->assertFalse($session->navigate(':~:text=missing'));
        $this->assertSame([], $session->render()->getTextSources());
    }

    public function testHiddenAndReplacedContentsAreNotNavigationTextSources()
    {
        $calls = new class implements \Countable {
            private int $recorded = 0;

            public function record(): void
            {
                ++$this->recorded;
            }

            public function count(): int
            {
                return $this->recorded;
            }
        };
        $provider = new class implements ReplacedContentInterface {
            public function getIntrinsicSize(): IntrinsicSize
            {
                return new IntrinsicSize(16, 16, 16);
            }

            public function layout(float $width, float $height): ContentLayout
            {
                return new ContentLayout(16, new DisplayList());
            }
        };
        $resolver = static function (\Dom\Element $element, array $style) use ($provider, $calls): ?ReplacedContentInterface {
            if ('x-native' !== $element->localName) {
                return null;
            }
            $calls->record();

            return $provider;
        };
        $context = new RenderingContext(480, 256, null, null, null, null, [], null, [], null, $resolver);
        $session = new HtmlRenderer()->createSession('<!doctype html><style>::target-text {color:red}</style><div style="display:none">secret</div><x-native>secret</x-native><p>visible</p>', $context);
        $session->render();
        $this->assertCount(1, $calls);
        $this->assertFalse($session->navigate(':~:text=secret'));
        $this->assertCount(3, $calls, 'Discovery and final paint each resolve the existing provider once; collection adds no callback.');
        $this->assertTrue($session->navigate(':~:text=visible'));
        $this->assertCount(5, $calls);
        $session->render();
        $this->assertCount(5, $calls);
    }

    public function testNativeShadowSourceIdentityIsPreservedAndReleasedWithItsRoot()
    {
        $session = self::session('<div><template shadowrootmode="open" id="shadow"><style>::target-text {color:red}</style><p>inside target</p></template></div>');
        $this->assertTrue($session->navigate(':~:text=target'));
        $this->assertSame(['target'], self::redText($session));
        $sources = $session->render()->getTextSources();
        $target = $sources[0][2][0][0];
        $this->assertFalse($target->isConnected);
        $reference = \WeakReference::create($target);
        unset($target, $sources);
        $session->getDocument()->getElementById('shadow')->innerHTML = '<p>new text</p>';
        $this->assertSame([], self::redText($session));
        $this->assertSame([], $session->render()->getTextSources());
        gc_collect_cycles();
        $this->assertNull($reference->get());
    }

    public function testPrefixSuffixAndRangeUseTheRetainedDirectiveGrammar()
    {
        $session = self::session('<p>before red middle blue after</p><p>red blue</p>');
        $this->assertTrue($session->navigate(':~:text=before-,red,blue,-after'));
        $this->assertSame(['red middle blue'], self::redText($session));
        $this->assertFalse($session->navigate(':~:text=red,,blue'));
        $this->assertSame([], self::redText($session));
    }

    public function testTheFirstMatchIsInActualSourceOrderAcrossInlineAndNestedBlocks()
    {
        $session = self::session('<div>same<p>same</p></div>');
        $this->assertTrue($session->navigate(':~:text=same'));
        $red = array_values(array_filter($session->render()->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type'] && '#ff0000' === ($op['color'] ?? null)));
        $this->assertCount(1, $red);
        $this->assertSame(8.0, $red[0]['y']);
    }

    public function testInvalidDirectivesDoNotRetainSourcesOrCreateRegexWarnings()
    {
        $session = self::session('<p>target</p>');
        foreach ([':~:text=%FF', ':~:text=target,,end', ':~:text=', ':~:other=target'] as $fragment) {
            $this->assertFalse($session->navigate($fragment));
            $this->assertSame([], $session->render()->getTextSources());
        }
    }

    public function testFragmentAllocationUsesTheExistingSessionTextLimit()
    {
        $session = new HtmlRenderer(128)->createSession('<!doctype html><p>target</p>', new RenderingContext(480, 256));
        $this->expectException(\LengthException::class);
        $session->navigate(':~:text='.str_repeat('x', 128));
    }

    public function testAMatchedTextDirectiveSupersedesTheIdWithoutTakingFocus()
    {
        $session = self::session('<button id="go">Go</button><p>target</p>');
        $this->assertTrue($session->navigate('go:~:text=target'));
        $this->assertSame($session->getDocument()->querySelector('p'), $session->getTarget());
        $this->assertNull($session->getFocusedElement());
        $this->assertSame(['target'], self::redText($session));
    }

    public function testFailedDiscoveryDoesNotEnableTextSourceCollectionForLaterFrames()
    {
        $fail = new class {
            public bool $enabled = false;
        };
        $resolver = static function (\Dom\Element $element, array $style) use ($fail): ?ReplacedContentInterface {
            if ($fail->enabled) {
                $fail->enabled = false;
                throw new \RuntimeException('Expected discovery failure.');
            }

            return null;
        };
        $session = new HtmlRenderer()->createSession('<!doctype html><p>target</p>', new RenderingContext(480, 256, null, null, null, null, [], null, [], null, $resolver));
        $this->assertSame([], $session->render()->getTextSources());
        $fail->enabled = true;
        try {
            $session->navigate(':~:text=target');
            $this->fail('The application callback must propagate its exception.');
        } catch (\RuntimeException $error) {
            $this->assertSame('Expected discovery failure.', $error->getMessage());
        }
        $this->assertSame([], $session->render()->getTextSources());
        $this->assertTrue($session->navigate(':~:text=target'));
    }

    public function testIdNavigationFindsTheCurrentNodeAfterSameIdReplacement()
    {
        $session = self::session('<div id="slot"><button id="go">Old</button></div>');
        $document = $session->getDocument();
        $old = $document->getElementById('go');
        $document->getElementById('slot')->innerHTML = '<button id="go">New</button>';
        $current = $document->querySelector('#go');
        $this->assertNotSame($old, $current);
        $this->assertTrue($session->navigate('go'));
        $this->assertSame($current, $session->getTarget());
        $this->assertSame($current, $session->getFocusedElement());
    }

    private static function session(string $body): RenderSession
    {
        return new HtmlRenderer()->createSession('<!doctype html><style>body {margin:0;padding:8px} p {margin:0} ::target-text {color:red}</style>'.$body, new RenderingContext(480, 256));
    }

    private static function redText(RenderSession $session): array
    {
        return array_values(\array_map(static fn (array $op): string => $op['text'], array_filter($session->render()->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type'] && '#ff0000' === ($op['color'] ?? null))));
    }
}
