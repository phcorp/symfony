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
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\Font\TextRunMeasurerInterface;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class EmphasisBudgetTest extends TestCase
{
    public function testOverBudgetDecorationsFailBeforeDetailedAllocationAndRecoverAfterMutation()
    {
        $provider = new class implements TextRunMeasurerInterface {
            public int $detailedCalls = 0;

            public function measure(string $text, FontStyle $font): TextMetrics
            {
                return new MonospaceTextMeasurer()->measure($text, $font);
            }

            public function measureRun(string $text, FontStyle $font): TextMetrics
            {
                ++$this->detailedCalls;
                if (preg_match_all('/\X/u', $text) > 100000) {
                    throw new \LogicException('Provider should not receive an over-budget run.');
                }

                return new MonospaceTextMeasurer()->measureRun($text, $font);
            }
        };
        $session = new HtmlRenderer()->createSession('<!doctype html><p style="text-emphasis:circle">'.str_repeat('a', 100001).'</p>', new RenderingContext(390, 844, $provider));
        try {
            $session->render();
            $this->fail('An excessive decoration run must be rejected.');
        } catch (\LengthException $exception) {
            $this->assertSame('Text emphasis exceeds the inline fragment limit.', $exception->getMessage());
        }
        $this->assertSame(0, $provider->detailedCalls);
        $text = $session->getDocument()->body->firstElementChild->firstChild;
        $this->assertInstanceOf(\Dom\Text::class, $text);
        $text->data = 'abc';
        $result = $session->render();
        $marks = array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type'] && '●' === $operation['text']);
        $this->assertCount(3, $marks);
        $this->assertSame(1, $provider->detailedCalls);
    }
}
