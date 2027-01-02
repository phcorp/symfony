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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class InlineBidiLookAheadTest extends TestCase
{
    /**
     * A line reads its texts, also one holding a relatively positioned box that moved its content: the next line looks
     * ahead from where its own texts end. The punctuation ending that line lies between two Hebrew words of the
     * paragraph and is drawn right to left with them.
     */
    public function testALineKeptInOrderLeavesTheLookAheadOfTheNextLineInPlace()
    {
        $texts = static function (string $left): array {
            $html = '<!doctype html><body style="margin:0;font:16px monospace"><p style="width:96px;margin:0"><span style="position:relative;left:'.$left.'">q</span> abcdefgh ijklm אבג! דהו xyz</p>';
            $texts = [];
            foreach (new HtmlRenderer()->createSession($html, new RenderingContext(390, 200))->render()->getDisplayList()->getOperations() as $operation) {
                if ('text' === $operation['type'] && 'q' !== $operation['text']) {
                    $texts[] = [$operation['text'], $operation['x'], $operation['y'], $operation['direction']];
                }
            }

            return $texts;
        };

        $this->assertContains(['אבג!', 48.0, 19.203125, 'rtl'], $texts('0px'));
        $this->assertSame($texts('0px'), $texts('4px'));
    }

    /**
     * The gap of a tab is drawn as a space, where the paragraph has the tab: the look-ahead finds the texts after it
     * where they are. Like Chrome, the punctuation ending the first line lies between "abc" and the Hebrew letter that
     * starts the next line in a right-to-left paragraph: it is drawn right to left, left of "abc", not after it.
     */
    public function testATabLeavesTheLookAheadOfTheNextLineInPlace()
    {
        $html = '<!doctype html><body style="margin:0;font:16px monospace"><p dir=rtl style="white-space:pre-wrap;width:160px;margin:0">אבג'."\t".'x y abc ! וabcdefghijklmnopqrstuvwxyz</p>';
        $texts = [];
        foreach (new HtmlRenderer()->createSession($html, new RenderingContext(390, 200))->render()->getDisplayList()->getOperations() as $operation) {
            if ('text' === $operation['type'] && 0.0 === $operation['y']) {
                $texts[] = [$operation['text'], $operation['x'], $operation['direction']];
            }
        }

        $this->assertSame([['! ', 16.0, 'rtl'], [' ', 32.0, 'rtl'], ['x ', 40.0, 'ltr'], ['y ', 56.0, 'ltr'], ['abc', 72.0, 'ltr'], [' ', 96.0, 'rtl'], ['אבג', 136.0, 'rtl']], $texts);
    }
}
