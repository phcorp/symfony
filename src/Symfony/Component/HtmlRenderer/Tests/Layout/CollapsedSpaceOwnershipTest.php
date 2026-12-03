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

final class CollapsedSpaceOwnershipTest extends TestCase
{
    #[DataProvider('provideSpaceOwners')]
    public function testCollapsedSpaceKeepsItsPaintStyleAndSemanticOwner(string $source, int $weight, string $selector, float $fontSize)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body,div{margin:0;font:'.$fontSize.'px/'.$fontSize.'px monospace}</style><div>'.$source.'</div>');
        $before = $document->saveHtml();
        $owner = $document->querySelector($selector);
        $result = new HtmlRenderer()->render($document, new RenderingContext(200, 100));
        $x = .75 * $fontSize;
        $operations = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type'] && $operation['x'] <= $x && $x < $operation['x'] + $operation['width']));
        self::assertCount(1, $operations);
        self::assertSame($weight, $operations[0]['font-weight']);
        self::assertSame($owner, $result->hitTest($x, $fontSize / 2));
        self::assertSame('a b', implode('', array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']), 'text')));
        self::assertSame($before, $document->saveHtml());
    }

    public static function provideSpaceOwners(): iterable
    {
        foreach ([16.0, 19.5] as $fontSize) {
            yield 'inside bold '.$fontSize => ['a<b> b</b>', 700, 'b', $fontSize];
            yield 'before bold '.$fontSize => ['a <b> b</b>', 400, 'div', $fontSize];
        }
    }
}
