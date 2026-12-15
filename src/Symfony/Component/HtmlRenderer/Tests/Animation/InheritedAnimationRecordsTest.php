<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Animation;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Animation\Timeline;
use Symfony\Component\HtmlRenderer\Css\CssParser;
use Symfony\Component\HtmlRenderer\Css\ParsedStylesheet;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;

final class InheritedAnimationRecordsTest extends TestCase
{
    public function testPersistentTimeAndPreparedMatchingKeepEachOwnersFullRecords()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p><span>Child</span></p><aside>Unspecified</aside>');
        $source = $document->saveHtml();
        $element = $document->querySelector('p');
        $child = $document->querySelector('span');
        $aside = $document->querySelector('aside');
        $parser = new CssParser();
        $rules = $parser->parse('@keyframes fade{from{color:red;font-size:10px}to{color:blue;font-size:20px}}p{animation:fade 1s ease-in both}');
        $bundle = new ParsedStylesheet($rules, $parser->takeRegisteredProperties(), $parser->takeKeyframes());
        $full = new StyleResolver();
        $prepared = new StyleResolver();
        $fullTime = new Timeline();
        $preparedTime = new Timeline();
        $first = $full->resolve($document, 400, 300, [], $fullTime, 0, null, $bundle);
        $prepared->resolve($document, 400, 300, [], $preparedTime, 0, null, $bundle, null, [], null, true);
        $half = $full->resolve($document, 400, 300, [], $fullTime, .5, null, $bundle);
        $reused = $prepared->resolvePrepared($preparedTime, .5);
        self::assertSame($half[$element]['color'], $half[$child]['color']);
        self::assertSame($half[$element]['font-size'], $half[$child]['font-size']);
        self::assertNotSame($first[$element]['color'], $half[$element]['color']);
        self::assertGreaterThan(10.0, (float) $half[$element]['font-size']);
        self::assertLessThan(20.0, (float) $half[$element]['font-size']);
        self::assertSame('#000000', $half[$aside]['color']);
        foreach ([$element, $child, $aside] as $node) {
            self::assertSame($half[$node], $reused[$node]);
            self::assertSame($full->getCascadeRecord($node), $prepared->getCascadeRecord($node));
        }
        $last = $full->resolve($document, 400, 300, [], $fullTime, 1, null, $bundle);
        self::assertSame('blue', $last[$element]['color']);
        self::assertSame('20px', $last[$element]['font-size']);
        self::assertSame($source, $document->saveHtml());
    }
}
