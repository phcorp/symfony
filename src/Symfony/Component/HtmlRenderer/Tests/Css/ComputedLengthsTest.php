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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\ColorResolver;
use Symfony\Component\HtmlRenderer\Css\ComputedLengths;
use Symfony\Component\HtmlRenderer\Css\TypographyResolver;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;

final class ComputedLengthsTest extends TestCase
{
    public function testShadowLengthsFollowTheFontSize()
    {
        $values = $this->lengths()->shadowValues(['box-shadow' => '1em 2px 3px red', 'text-shadow' => 'none'], ['font-size' => '10px'], [], 'light', 800, 600);

        $this->assertSame('10px 2px 3px 0px red', $values['box-shadow']);
        $this->assertSame('none', $values['text-shadow']);
    }

    public function testInvalidShadowsAreDropped()
    {
        $this->assertSame(['color' => 'red'], $this->lengths()->shadowValues(['color' => 'red', 'box-shadow' => '1px nope'], [], [], 'light', 800, 600));
    }

    public function testClipRectanglesAreComputed()
    {
        $lengths = $this->lengths();

        $this->assertSame('rect(20px, auto, 4px, 0px)', $lengths->clipValues(['clip' => 'rect(2em, auto, 4px, 0)'], ['font-size' => '10px'], [], 800, 600)['clip']);
        $this->assertSame(['clip' => 'auto'], $lengths->clipValues(['clip' => 'auto'], [], [], 800, 600));
        $this->assertSame([], $lengths->clipValues(['clip' => 'rect(1px)'], [], [], 800, 600));
    }

    public function testOversizedDropShadowFiltersAreDropped()
    {
        $lengths = $this->lengths();
        $values = ['filter' => 'drop-shadow(1px 1px red)'];
        $this->assertTrue($lengths->prepareDropShadow($values));

        $values = ['filter' => str_repeat('blur(1px) ', 129).'drop-shadow(1px 1px red)'];
        $this->assertFalse($lengths->prepareDropShadow($values));
        $this->assertSame([], $values);

        $values = ['filter' => 'blur(1px)'];
        $this->assertFalse($lengths->prepareDropShadow($values));
        $this->assertSame(['filter' => 'blur(1px)'], $values);
    }

    public function testInheritedFontRelativeLengthsAreComputedOnceForTheirOwner()
    {
        $lengths = $this->lengths();
        $owner = \Dom\HTMLDocument::createEmpty()->createElement('div');
        $cache = null;

        $this->assertSame('20px', $lengths->inheritedLength($owner, 'margin-top', '2em', ['font-size' => '10px'], 800, 600, $cache));
        $this->assertInstanceOf(\SplObjectStorage::class, $cache);
        $this->assertSame('20px', $lengths->inheritedLength($owner, 'margin-top', '2em', ['font-size' => '10px'], 800, 600, $cache));
        $this->assertSame('2em', $lengths->inheritedLength($owner, 'color', '2em', ['font-size' => '10px'], 800, 600, $cache));
        $this->assertSame('2em', $lengths->inheritedLength(null, 'margin-top', '2em', ['font-size' => '10px'], 800, 600, $cache));
        $this->assertSame('5px', $lengths->inheritedLength($owner, 'width', '5px', ['font-size' => '10px'], 800, 600, $cache));
    }

    private function lengths(): ComputedLengths
    {
        return new ComputedLengths(new TypographyResolver(new FontStyle(), new MonospaceTextMeasurer(), null), new ColorResolver([], null, 'light'), false, null);
    }
}
