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

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class PlainPageClassesTest extends TestCase
{
    /**
     * A cold process compiles every class it loads: a page of plain paragraphs does not load those of what it does not have.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testPlainParagraphsLoadNoClassOfWhatTheyDoNotHave()
    {
        (new HtmlRenderer())->render('<!doctype html><p style="color:#336">Plain <a href="#x">text</a> in <b>a</b> paragraph.</p>', new RenderingContext(480, 320));

        $unneeded = [
            'Animation\Animation',
            'Css\ColorFunction',
            'Css\ColorSpace',
            'Css\CounterStyles',
            'Html\ControlBoxes',
            'Layout\AnchorLayout',
            'Layout\FlexLayout',
            'Layout\FlowWitness',
            'Layout\GridLayout',
            'Layout\MulticolLayout',
            'Layout\TableLayout',
            'Paint\EllipsisPainter',
            'Vector\SvgStyle',
        ];
        $loaded = array_filter($unneeded, static fn (string $class): bool => class_exists('Symfony\Component\HtmlRenderer\\'.$class, false));

        $this->assertSame([], array_values($loaded));
    }
}
