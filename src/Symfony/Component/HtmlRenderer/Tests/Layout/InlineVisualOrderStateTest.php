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
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\HtmlRenderer\Layout\InlineVisualOrder;

final class InlineVisualOrderStateTest extends TestCase
{
    public function testAnUnmappedOwnerDoesNotConsumeAnEarlierOwnersSource()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p>ab<span>x</span></p>');
        $first = $document->querySelector('p')->firstChild;
        $missing = $document->querySelector('span')->firstChild;
        $parts = [new Fragment($first, new Rect(0, 0, 8, 16), [], 'a'), new Fragment($missing, new Rect(8, 0, 8, 16), [], 'x')];
        $font = new FontStyle('monospace', 16, 16, 400, 'rtl');
        $context = ['characters' => 3, 'text' => 'abx', 'sources' => [spl_object_id($first) => [$first, 0, 'ab', 0, 0]]];
        $before = $context['sources'];
        $remaining = 100;
        $result = InlineVisualOrder::apply($parts, $font, new MonospaceTextMeasurer(), static fn (array $style): FontStyle => $font, static fn (Fragment $part, float $x, float $y): Fragment => $part, $remaining, $context);
        self::assertNull($result);
        self::assertSame($before, $context['sources']);
        self::assertSame(100, $remaining);
        self::assertSame('ab', $first->textContent);
    }

    public function testSeveralFragmentsFromOneOwnerAdvanceItsSourceInOrder()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p>ab</p>');
        $source = $document->querySelector('p')->firstChild;
        $parts = [new Fragment($source, new Rect(0, 0, 8, 16), [], 'a'), new Fragment($source, new Rect(8, 0, 8, 16), [], 'b')];
        $font = new FontStyle('monospace', 16, 16, 400, 'rtl');
        $context = ['characters' => 2, 'text' => 'ab', 'sources' => [spl_object_id($source) => [$source, 0, 'ab', 0, 0]]];
        $remaining = 100;
        $result = InlineVisualOrder::apply($parts, $font, new MonospaceTextMeasurer(), static fn (array $style): FontStyle => $font, static fn (Fragment $part, float $x, float $y): Fragment => $part, $remaining, $context);
        self::assertNotNull($result);
        self::assertSame(['a', 'b'], array_column($result, 'text'));
        self::assertSame([$source, 0, 'ab', 2, 2], $context['sources'][spl_object_id($source)]);
        self::assertSame([$source, $source], array_column($result, 'node'));
        self::assertSame('ab', $source->textContent);
    }
}
