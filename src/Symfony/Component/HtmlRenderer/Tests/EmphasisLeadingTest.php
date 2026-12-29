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

final class EmphasisLeadingTest extends TestCase
{
    #[DataProvider('lineHeights')]
    public function testLeadingAbsorbsMeasuredAnnotationExtent(float $lineHeight, bool $under, float $height, float $baseY, float $markY)
    {
        $html = '<!doctype html><style>*{margin:0}p{font:16px/'.$lineHeight.'px monospace;text-emphasis:circle;text-emphasis-position:'.($under ? 'under' : 'over').';width:80px}</style><p id="p">abc</p>';
        $session = new HtmlRenderer()->createSession($html, new RenderingContext(390, 844));
        $result = $session->render();
        $this->assertSame($height, $result->getBounds($session->getDocument()->getElementById('p'))[0]->height);
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        $base = array_values(array_filter($text, static fn (array $operation): bool => 'abc' === $operation['text']));
        $marks = array_values(array_filter($text, static fn (array $operation): bool => '●' === $operation['text']));
        $this->assertCount(1, $base);
        $this->assertCount(3, $marks);
        $this->assertSame($baseY, $base[0]['y']);
        $this->assertSame(array_fill(0, 3, $markY), array_column($marks, 'y'));
    }

    public static function lineHeights(): iterable
    {
        foreach ([[8.0, 20.0, 12.0, 0.0, 12.0], [16.0, 24.0, 8.0, 0.0, 16.0], [24.0, 28.0, 4.0, 0.0, 20.0], [32.0, 32.0, 0.0, 0.0, 24.0], [48.0, 48.0, 0.0, 8.0, 32.0]] as [$lineHeight, $height, $baseY, $overMark, $underMark]) {
            yield $lineHeight.' over' => [$lineHeight, false, $height, $baseY, $overMark];
            yield $lineHeight.' under' => [$lineHeight, true, $height, 0.0, $underMark];
        }
    }
}
