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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class RubyEmphasisTest extends TestCase
{
    #[DataProvider('positions')]
    public function testEmphasisRemainsOutsideTheRubyAnnotation(string $position, int $annotationSize)
    {
        $html = '<!doctype html><style>*{margin:0}p{font:16px/16px monospace;text-emphasis:circle;text-emphasis-position:'.$position.'}ruby{ruby-position:'.$position.'}rt{font-size:'.$annotationSize.'px;line-height:'.$annotationSize.'px}</style><p><ruby>漢<rt>kan</rt></ruby>字</p>';
        $session = new HtmlRenderer()->createSession($html, new RenderingContext(390, 844));
        $result = $session->render();
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        $base = array_values(array_filter($text, static fn (array $operation): bool => '漢' === $operation['text']));
        $annotation = array_values(array_filter($text, static fn (array $operation): bool => 'kan' === $operation['text']));
        $marks = array_values(array_filter($text, static fn (array $operation): bool => '●' === $operation['text']));
        self::assertCount(1, $base);
        self::assertCount(1, $annotation);
        self::assertCount(2, $marks);
        $adjacent = array_values(array_filter($text, static fn (array $operation): bool => '字' === $operation['text']));
        self::assertCount(1, $adjacent);
        self::assertEqualsWithDelta($base[0]['y'], $adjacent[0]['y'], 0.000000001);
        self::assertSame($base[0]['x'] + $base[0]['width'] / 2, $marks[0]['x'] + $marks[0]['width'] / 2);
        if ('over' === $position) {
            self::assertLessThanOrEqual($annotation[0]['y'], $marks[0]['y'] + $marks[0]['height']);
            self::assertLessThanOrEqual($base[0]['y'], $annotation[0]['y'] + $annotation[0]['height']);
        } else {
            self::assertGreaterThanOrEqual($annotation[0]['y'] + $annotation[0]['height'], $marks[0]['y']);
            self::assertGreaterThanOrEqual($base[0]['y'] + $base[0]['height'], $annotation[0]['y']);
        }
        self::assertSame('漢kan字', $session->getDocument()->body->textContent);
    }

    public static function positions(): iterable
    {
        yield ['over', 8];
        yield ['under', 8];
        yield ['over', 16];
        yield ['under', 16];
    }
}
