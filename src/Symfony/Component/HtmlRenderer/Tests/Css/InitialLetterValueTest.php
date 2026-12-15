<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Css;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\Text\InitialLetter;

final class InitialLetterValueTest extends TestCase
{
    #[DataProvider('values')]
    public function testNumericGrammarAndSinkResolution(string $value, ?array $expected)
    {
        $this->assertSame($expected, InitialLetter::parameters($value));
    }

    public function testAnInvalidLaterDeclarationDoesNotReplaceAValidInitial()
    {
        $result = new HtmlRenderer()->render('<!doctype html><style>p::first-letter{initial-letter:2;initial-letter:broken;initial-letter:2 3.0}</style><p>Ruby letters</p>', new RenderingContext(390, 844));
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        $this->assertEqualsWithDelta(40.00390625, $text[0]['font-size'], 1e-9);
    }

    public static function values(): iterable
    {
        foreach (['+2', '2e0', '2.0', 'calc(2)', 'calc(1 + 1)', 'min(2,3)'] as $value) {
            yield $value => [$value, [2.0, 2.0]];
        }
        foreach (['2 03', '2 +3', '2e0 3', '2 calc(2.5)'] as $value) {
            yield $value => [$value, [2.0, 3.0]];
        }
        foreach (['2 calc(1 + 1)', '2 calc(2.4)'] as $value) {
            yield $value => [$value, [2.0, 2.0]];
        }
        foreach (['2 Raise', '2 calc(-1)', '2 min(1,2)'] as $value) {
            yield $value => [$value, [2.0, 1.0]];
        }
        yield '2 DROP' => ['2 DROP', [2.0, 2.0]];
        yield '2.5' => ['2.5', [2.5, 2.0]];
        yield '2.5 1' => ['2.5 1', [2.5, 1.0]];
        foreach (['normal', 'broken', '2 3.0', '2 0', '2 -1', 'NaN', 'infinity', '.5', '2 calc(1px)', 'calc(2px)', '2 2e0', '2.', 'calc(2.)', '1e999'] as $value) {
            yield $value => [$value, null];
        }
    }
}
