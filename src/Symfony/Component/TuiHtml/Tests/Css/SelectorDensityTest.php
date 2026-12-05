<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Css;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\Selector;

final class SelectorDensityTest extends TestCase
{
    #[DataProvider('provideSelectors')]
    public function testParse(string $source, string $native, int $specificity, ?string $pseudoElement, bool $dynamic)
    {
        $selector = Selector::parse($source);
        $this->assertSame($native, $selector->native);
        $this->assertSame($specificity, $selector->specificity);
        $this->assertSame($pseudoElement, $selector->pseudoElement);
        $this->assertSame($dynamic, $selector->dynamic);
    }

    public static function provideSelectors(): iterable
    {
        yield 'condensed' => [':condensed', '[data-html-renderer-state~="condensed"]', 100, null, true];
    }
}
