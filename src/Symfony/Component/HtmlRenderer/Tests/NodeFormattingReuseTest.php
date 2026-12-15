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
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class NodeFormattingReuseTest extends TestCase
{
    public function testTheSameFormatsSetAgainDoNotDrawItAgain()
    {
        $metrics = new MonospaceTextMeasurer();
        $counter = new class($metrics) implements TextMeasurerInterface {
            public int $calls = 0;

            public function __construct(private readonly MonospaceTextMeasurer $metrics)
            {
            }

            public function measure(string $text, FontStyle $font): TextMetrics
            {
                ++$this->calls;

                return $this->metrics->measure($text, $font);
            }
        };
        $session = new HtmlRenderer()->createSession('<main>a <b>bold</b></main>', new RenderingContext(160, 32, $counter, null, null, new FontStyle('monospace', 16, 16), [], 'main{display:block}'));
        $this->assertSame([160.0, 32.0], [$session->getContext()->width, $session->getContext()->height]);
        $owner = $session->getDocument()->querySelector('main');
        $bold = $session->getDocument()->querySelector('b');
        $source = $session->getDocument()->saveHtml();
        $session->setUserAgentStyle($owner, ['color' => 'red']);
        $session->setUserAgentStyle($bold, ['font-weight' => 'bold']);
        $events = new \SplQueue();
        $unsubscribe = $session->onInvalidation(static function () use ($events): void { $events->enqueue('invalidated'); });
        try {
            $first = $session->render();
            $this->assertSame(['red', '700'], [$first->getComputedStyle($owner)['color'], $first->getComputedStyle($bold)['font-weight']]);
            $this->assertGreaterThan(0, $counter->calls);
            $calls = $counter->calls;
            $session->setUserAgentStyle($owner, array_replace([], ['COLOR' => 'red']));
            $session->setUserAgentStyle($bold, array_replace([], ['FONT-WEIGHT' => 'bold']));
            $this->assertCount(0, $events);
            $this->assertSame($first, $session->render());
            $this->assertSame($calls, $counter->calls);
            $session->setUserAgentStyle($owner, ['color' => 'red', 'padding' => '1lh 1ch']);
            $this->assertCount(1, $events);
            $padded = $session->render();
            $this->assertNotSame($first, $padded);
            $this->assertGreaterThan($first->getBounds($owner)[0]->height, $padded->getBounds($owner)[0]->height);
            $calls = $counter->calls;
            $session->setUserAgentStyle($owner, array_replace([], ['COLOR' => 'red', 'PADDING' => '1lh 1ch']));
            $this->assertCount(1, $events);
            $this->assertSame($padded, $session->render());
            $this->assertSame($calls, $counter->calls);
            $session->setUserAgentStyle($bold, ['font-weight' => 'normal', 'font-style' => 'italic']);
            $this->assertCount(2, $events);
            $changed = $session->render();
            $this->assertNotSame($padded, $changed);
            $this->assertGreaterThan($calls, $counter->calls);
            $this->assertSame(['400', 'italic'], [$changed->getComputedStyle($bold)['font-weight'], $changed->getComputedStyle($bold)['font-style']]);
            $this->assertSame($source, $session->getDocument()->saveHtml());
        } finally {
            $unsubscribe();
        }
    }
}
