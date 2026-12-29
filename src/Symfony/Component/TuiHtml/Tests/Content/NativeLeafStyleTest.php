<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Content;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Widget\TextWidget;
use Symfony\Component\TuiHtml\Content\NativeContentRegistry;

final class NativeLeafStyleTest extends TestCase
{
    public function testActualNativeTextPaddingAndMaximumContributeToIntrinsicSize()
    {
        $element = \Dom\HTMLDocument::createEmpty()->createElement('app-native');
        $native = new TextWidget('abcdef');
        $native->setStyle(new Style()->withPadding([0, 1])->withMaxColumns(5));
        $registry = new NativeContentRegistry();
        $registry->register($element, $native);
        $registry->prepare();
        $provider = $registry->resolve($element, []);
        $this->assertSame(40.0, $provider->getIntrinsicSize()->preferredWidth);
        $this->assertSame(32.0, $provider->getIntrinsicSize()->height);
        $this->assertSame(32.0, $provider->layout(40, 100)->height);
    }

    public function testBeforeRenderRemainsOncePerPreparationAndPostRenderRunsForActualNativeRender()
    {
        $element = \Dom\HTMLDocument::createEmpty()->createElement('app-native');
        $native = new class('X') extends TextWidget {
            public int $before = 0;
            public int $after = 0;

            public function beforeRender(): void
            {
                ++$this->before;
            }

            public function postRender(array $lines, \Symfony\Component\Tui\Render\RenderContext $context): array
            {
                ++$this->after;

                return $lines;
            }
        };
        $registry = new NativeContentRegistry();
        $registry->register($element, $native);
        $registry->prepare();
        $provider = $registry->resolve($element, []);
        $provider->getIntrinsicSize();
        $provider->layout(32, 100);
        $provider->layout(32, 100);
        $this->assertSame(1, $native->before);
        $this->assertSame(2, $native->after);
    }

    public function testOwnStyleMutationReplacesPreparedContent()
    {
        $element = \Dom\HTMLDocument::createEmpty()->createElement('app-native');
        $native = new TextWidget('abc');
        $registry = new NativeContentRegistry();
        $registry->register($element, $native);
        $registry->prepare();
        $before = $registry->resolve($element, []);
        $this->assertSame(24.0, $before->getIntrinsicSize()->preferredWidth);
        $native->setStyle(new Style()->withPadding([0, 1]));
        $this->assertTrue($registry->prepare());
        $after = $registry->resolve($element, []);
        $this->assertNotSame($before, $after);
        $this->assertSame(40.0, $after->getIntrinsicSize()->preferredWidth);
    }

    public function testBeforeRenderCannotPublishAReplacedRegistration()
    {
        $element = \Dom\HTMLDocument::createEmpty()->createElement('app-native');
        $registry = new NativeContentRegistry();
        $native = new class('old') extends TextWidget {
            public ?\Closure $prepare = null;

            public function beforeRender(): void
            {
                ($this->prepare)();
            }
        };
        $replacement = new TextWidget('new');
        $native->prepare = static fn () => $registry->register($element, $replacement);
        $registry->register($element, $native);
        try {
            $registry->prepare();
            $this->fail('Preparation must reject a stale registration.');
        } catch (\LogicException $error) {
            $this->assertSame('Native content registration changed during preparation.', $error->getMessage());
        }
        $this->assertSame($replacement, $registry->getWidget($element));
        $registry->prepare();
        $this->assertSame(24.0, $registry->resolve($element, [])->getIntrinsicSize()->preferredWidth);
    }
}
