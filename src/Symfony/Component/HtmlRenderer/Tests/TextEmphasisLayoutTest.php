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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class TextEmphasisLayoutTest extends TestCase
{
    #[DataProvider('profiles')]
    public function testEmphasisReservesHalfTheFontSizeWithoutChangingTheBaseText(float $width, float $height, int $dpr, bool $under)
    {
        $html = '<!doctype html><style>*{margin:0}p{font:16px/16px monospace;text-emphasis:filled circle;text-emphasis-position:'.($under ? 'under' : 'over').';width:80px}</style><p id="p">abc</p>';
        $session = new HtmlRenderer()->createSession($html, new RenderingContext($width, $height, null, null, null, new FontStyle('monospace', 16, 16), ['resolution' => $dpr.'dppx']));
        $document = $session->getDocument();
        $paragraph = $document->getElementById('p');
        $text = $paragraph->firstChild;
        $source = $document->saveHtml();
        $result = $session->render();
        self::assertSame(24.0, $result->getBounds($paragraph)[0]->height);
        $operations = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        $base = array_values(array_filter($operations, static fn (array $operation): bool => 'abc' === $operation['text']));
        self::assertCount(1, $base);
        self::assertSame([0.0, $under ? 0.0 : 8.0, 24.0, 16.0], [$base[0]['x'], $base[0]['y'], $base[0]['width'], $base[0]['height']]);
        $marks = array_values(array_filter($operations, static fn (array $operation): bool => '●' === $operation['text']));
        self::assertCount(3, $marks);
        self::assertSame([2.0, 10.0, 18.0], array_column($marks, 'x'));
        self::assertSame(array_fill(0, 3, $under ? 16.0 : 0.0), array_column($marks, 'y'));
        self::assertSame([8.0, 8.0, 8.0], array_column($marks, 'font-size'));
        self::assertSame($source, $document->saveHtml());
        self::assertSame($text, $paragraph->firstChild);
        self::assertSame('abc', $paragraph->textContent);
    }

    public static function profiles(): iterable
    {
        foreach ([[390.0, 844.0], [768.0, 1024.0], [1440.0, 900.0]] as [$width, $height]) {
            foreach ([1, 2] as $dpr) {
                foreach ([false, true] as $under) {
                    yield $width.' '.$dpr.' '.($under ? 'under' : 'over') => [$width, $height, $dpr, $under];
                }
            }
        }
    }
}
