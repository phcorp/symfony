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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class InlineNeighborWhitespaceTest extends TestCase
{
    #[DataProvider('provideNeighbors')]
    public function testSpacesRemainBesideInlineLevelBoxes(string $before, string $middle, string $after, float $fontSize, string $expectedSource)
    {
        $html = '<!doctype html><style>html,body,div{margin:0;font:'.$fontSize.'px/'.$fontSize.'px monospace}rt{font:inherit}table{border-spacing:0}td{padding:0}</style><div>'.$before.$middle.$after.'</div>';
        $result = new HtmlRenderer()->render($html, new RenderingContext(400, 200));
        $middle = $result->getDocument()->getElementById('middle');
        $bounds = $result->getBounds($middle)[0];
        $this->assertSame($fontSize, $bounds->x);
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        $b = array_values(array_filter($text, static fn (array $operation): bool => str_contains($operation['text'], 'b')));
        $this->assertCount(1, $b);
        $leading = \strlen($b[0]['text']) - \strlen(ltrim($b[0]['text']));
        $this->assertSame(2.5 * $fontSize, $b[0]['x'] + $leading * $fontSize / 2);
        $this->assertSame($expectedSource, $result->getDocument()->querySelector('div')->textContent);
    }

    public function testBlockBoundariesStillRemoveSurroundingWhitespace()
    {
        $result = new HtmlRenderer()->render('<!doctype html><style>body,div{margin:0;font:16px/16px monospace}</style><div>a <div id="middle">AB</div> b</div>', new RenderingContext(400, 200));
        $middle = $result->getDocument()->getElementById('middle');
        $this->assertSame(0.0, $result->getBounds($middle)[0]->x);
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        $this->assertSame(['a', 'AB', 'b'], array_column($text, 'text'));
    }

    public static function provideNeighbors(): iterable
    {
        foreach ([16.0, 19.5] as $fontSize) {
            foreach ([false, true] as $wrapped) {
                $before = $wrapped ? '<span>a </span>' : 'a ';
                $after = $wrapped ? '<span> b</span>' : ' b';
                yield 'ruby '.$fontSize.' '.$wrapped => [$before, '<ruby id="middle">AB<rt>to</rt></ruby>', $after, $fontSize, 'a ABto b'];
                yield 'inline table '.$fontSize.' '.$wrapped => [$before, '<table id="middle" style="display:inline-table"><tr><td>AB</td></tr></table>', $after, $fontSize, 'a AB b'];
            }
        }
    }
}
