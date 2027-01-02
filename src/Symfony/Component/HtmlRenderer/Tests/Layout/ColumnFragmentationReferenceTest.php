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
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class ColumnFragmentationReferenceTest extends TestCase
{
    #[DataProvider('cases')]
    public function testColumnFragmentsMatchNativeChrome(array $case)
    {
        [$width, $height, $dpr] = $case['viewport'];
        $context = new RenderingContext($width, $height, new MonospaceTextMeasurer(), null, null, new FontStyle('monospace', 16, 16), ['resolution' => $dpr]);
        $result = new HtmlRenderer()->render($case['html'], $context);
        $document = $result->getDocument();
        $root = $result->getBounds($document->getElementById('root'))[0];
        $actual = [];
        foreach ($case['boxes'] as $id => $boxes) {
            $actual[$id] = \array_map(static fn ($rect): array => [round($rect->x - $root->x, 2), round($rect->y - $root->y, 2), round($rect->width, 2), round($rect->height, 2)], $result->getBounds($document->getElementById($id)) ?? []);
        }
        $expected = \array_map(static fn (array $boxes): array => \array_map(static fn (array $rect): array => \array_map(static fn (float|int $value): float => round($value, 2), $rect), $boxes), $case['boxes']);
        $this->assertEquals($expected, $actual);
    }

    public static function cases(): iterable
    {
        $reference = json_decode(file_get_contents(__DIR__.'/ColumnFragmentationCases.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ($reference['cases'] as $case) {
            yield $case['name'].' '.implode('x', $case['viewport']) => [$case];
        }
    }
}
