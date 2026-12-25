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
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class EmphasisFontSettingsTest extends TestCase
{
    public function testAnnotationMeasurementUsesTheInheritedFontSettings()
    {
        $provider = new class implements TextMeasurerInterface {
            public array $marks = [];

            public function measure(string $text, FontStyle $font): TextMetrics
            {
                if (8.0 === $font->size) {
                    $this->marks[] = [$text, $font->variantCaps, $font->variantNumeric, $font->variantPosition];

                    return 'small-caps' === $font->variantCaps ? new TextMetrics(4, 7, 3) : new TextMetrics(4, 4, 2);
                }

                return new TextMetrics(preg_match_all('/\X/u', $text) * 8, 12, 4);
            }
        };
        $session = new HtmlRenderer()->createSession('<!doctype html><style>*{margin:0}p{font:16px/16px serif;font-variant-caps:small-caps;font-variant-numeric:oldstyle-nums;font-variant-position:super;text-emphasis:"a"}</style><p id="p">x</p>', new RenderingContext(390, 844, $provider));
        $result = $session->render();
        $this->assertSame(26.0, $result->getBounds($session->getDocument()->getElementById('p'))[0]->height);
        $this->assertNotEmpty($provider->marks);
        foreach ($provider->marks as $mark) {
            $this->assertSame(['a', 'small-caps', 'oldstyle-nums', 'super'], $mark);
        }
        $marks = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type'] && 'a' === $operation['text']));
        $this->assertCount(1, $marks);
        $this->assertSame(10.0, $marks[0]['height']);
    }
}
