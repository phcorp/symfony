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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class SoftHyphenGrowthTest extends TestCase
{
    /**
     * Each line of a long text that breaks at the spaces after a soft hyphen shows the hyphen: whether the text goes on
     * after the break is known where the line breaks, without reading the text again for each of its parts.
     */
    public function testTheLinesOfALongTextBreakingAfterSoftHyphensAreLaidOutInLinearTime()
    {
        $bytes = [];
        foreach ([100, 200] as $words) {
            $measurer = new class implements TextMeasurerInterface {
                public int $bytes = 0;

                public function measure(string $text, FontStyle $font): TextMetrics
                {
                    $this->bytes += \strlen($text);

                    return new TextMetrics(8.0 * mb_strlen(str_replace("\u{AD}", '', $text)), 12.8, 3.2);
                }
            };
            $html = '<!doctype html><style>body,p{margin:0}p{font:16px/20px monospace;width:28px}</style><p>'.str_repeat('ab&shy; ', $words).'cd<b>x</b></p>';
            $result = (new HtmlRenderer())->render($html, new RenderingContext(240, 4100, $measurer, null, null, new FontStyle('monospace', 16, 20)));
            $lines = [];
            foreach ($result->getDisplayList() as $operation) {
                if ('text' === $operation['type']) {
                    $lines[(int) $operation['y']] = ($lines[(int) $operation['y']] ?? '').$operation['text'];
                }
            }
            $this->assertSame(array_merge(array_fill(0, $words, 'ab-'), ['cdx']), \array_map(rtrim(...), array_values($lines)));
            $bytes[] = $measurer->bytes;
        }

        $this->assertLessThan(2.5 * $bytes[0], $bytes[1], json_encode($bytes));
    }
}
