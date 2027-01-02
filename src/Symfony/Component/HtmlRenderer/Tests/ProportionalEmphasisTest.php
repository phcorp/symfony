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
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\Font\TextRunMeasurerInterface;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class ProportionalEmphasisTest extends TestCase
{
    public function testMeasuredFontExtentsAndProportionalClustersControlDecorations()
    {
        $provider = new class implements TextRunMeasurerInterface {
            public function measure(string $text, FontStyle $font): TextMetrics
            {
                if ($font->size < 16) {
                    return new TextMetrics('' === $text ? 0 : 3, 4, 2);
                }

                return new TextMetrics(match ($text) {
                    'Wi' => 17,
                    'W' => 14,
                    'i' => 4,
                    default => preg_match_all('/\X/u', $text) * 6,
                }, 9, 3);
            }

            public function measureRun(string $text, FontStyle $font): TextMetrics
            {
                if ('Wi' !== $text) {
                    throw new \LogicException('Unexpected source run.');
                }

                return new TextMetrics(17, 9, 3, null, [0, 1, 2], null, [
                    ['start' => 0, 'end' => 1, 'bounds' => new Rect(0, 0, 13, 16)],
                    ['start' => 1, 'end' => 2, 'bounds' => new Rect(13, 0, 4, 16)],
                ]);
            }
        };
        $session = new HtmlRenderer()->createSession('<!doctype html><style>*{margin:0}p{font:16px/16px test-font;text-emphasis:circle}</style><p id="p">Wi</p>', new RenderingContext(390, 844, $provider));
        $result = $session->render();
        $this->assertSame(20.0, $result->getBounds($session->getDocument()->getElementById('p'))[0]->height);
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        $marks = array_values(array_filter($text, static fn (array $operation): bool => '●' === $operation['text']));
        $this->assertCount(2, $marks);
        $this->assertSame([5.0, 13.5], array_column($marks, 'x'));
        $this->assertSame([0.0, 0.0], array_column($marks, 'y'));
        $this->assertSame([6.0, 6.0], array_column($marks, 'height'));
        $base = array_values(array_filter($text, static fn (array $operation): bool => 'Wi' === $operation['text']));
        $this->assertCount(1, $base);
        $this->assertSame(4.0, $base[0]['y']);
        $this->assertSame('Wi', $session->getDocument()->getElementById('p')->textContent);
    }
}
