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

final class RectClipMathTest extends TestCase
{
    #[DataProvider('browserMathTypes')]
    public function testClipMathRetainsItsLengthType(string $expression, bool $accepted)
    {
        $html = '<!doctype html><div id="box" style="position:absolute;width:40px;height:30px;clip:rect(1px,10px,10px,1px);clip:rect('.$expression.',auto,auto,auto)">Text</div>';
        $result = (new HtmlRenderer())->render($html, new RenderingContext(200, 200));
        $clip = $result->getComputedStyle($result->getDocument()->getElementById('box'))['clip'];
        $this->assertSame($accepted ? 'rect(2px, auto, auto, auto)' : 'rect(1px, 10px, 10px, 1px)', $clip);
    }

    #[DataProvider('browserFunctions')]
    public function testBrowserFunctionsRetainTheirDimensions(string $expression, bool $accepted, string $expected)
    {
        $html = '<!doctype html><div id="box" style="position:absolute;font-size:16px;width:40px;height:30px;clip:rect(1px,10px,10px,1px);clip:rect('.$expression.',auto,auto,auto)">Text</div>';
        $result = (new HtmlRenderer())->render($html, new RenderingContext(200, 200));
        $clip = $result->getComputedStyle($result->getDocument()->getElementById('box'))['clip'];
        if (!$accepted) {
            $this->assertSame($expected, $clip);
        } else {
            $this->assertMatchesRegularExpression('/^rect\(([-+0-9.eE]+)px, auto, auto, auto\)$/D', $clip);
            $this->assertEqualsWithDelta((float) substr($expected, 5), (float) substr($clip, 5), 1e-9);
        }
    }

    public function testUnsupportedInfiniteClipRangeRetainsTheEarlierSupportedClip()
    {
        $result = (new HtmlRenderer())->render('<!doctype html><div id="box" style="position:absolute;clip:rect(1px,10px,10px,1px);clip:rect(calc(1e308px * 1e308),auto,auto,auto)">Text</div>', new RenderingContext(200, 200));
        $this->assertSame('rect(1px, 10px, 10px, 1px)', $result->getComputedStyle($result->getDocument()->getElementById('box'))['clip']);
    }

    public static function browserFunctions(): iterable
    {
        yield 'calc(sin(asin(.5))*2px)' => ['calc(sin(asin(.5))*2px)', true, 'rect(1px, auto, auto, auto)'];
        yield 'calc(cos(acos(.5))*2px)' => ['calc(cos(acos(.5))*2px)', true, 'rect(1px, auto, auto, auto)'];
        yield 'calc(tan(atan(1))*2px)' => ['calc(tan(atan(1))*2px)', true, 'rect(2px, auto, auto, auto)'];
        yield 'calc(asin(.5)*1px)' => ['calc(asin(.5)*1px)', false, 'rect(1px, 10px, 10px, 1px)'];
        yield 'calc(min(1deg,2deg)/1deg*1px)' => ['calc(min(1deg,2deg)/1deg*1px)', true, 'rect(1px, auto, auto, auto)'];
        yield 'calc(sin(abs(90deg))*2px)' => ['calc(sin(abs(90deg))*2px)', true, 'rect(2px, auto, auto, auto)'];
        yield 'calc(sin(min(90deg,180deg))*2px)' => ['calc(sin(min(90deg,180deg))*2px)', true, 'rect(2px, auto, auto, auto)'];
        yield 'reverse mixed sum' => ['calc(1 + 2px)', false, 'rect(1px, 10px, 10px, 1px)'];
        yield 'unitful pow input cannot become a scalar' => ['calc(pow(2px,3) * 1px)', false, 'rect(1px, 10px, 10px, 1px)'];
        yield 'calc(2px*3px/1px)' => ['calc(2px*3px/1px)', true, 'rect(6px, auto, auto, auto)'];
        yield 'calc(2px*3px)' => ['calc(2px*3px)', false, 'rect(1px, 10px, 10px, 1px)'];
        yield 'calc(2px + 1em)' => ['calc(2px + 1em)', true, 'rect(18px, auto, auto, auto)'];
        yield 'calc(2px + 1)' => ['calc(2px + 1)', false, 'rect(1px, 10px, 10px, 1px)'];
        yield 'min(2px,3px)' => ['min(2px,3px)', true, 'rect(2px, auto, auto, auto)'];
        yield 'min(2px,3)' => ['min(2px,3)', false, 'rect(1px, 10px, 10px, 1px)'];
        yield 'clamp(1px,2px,3px)' => ['clamp(1px,2px,3px)', true, 'rect(2px, auto, auto, auto)'];
        yield 'clamp(1,2px,3px)' => ['clamp(1,2px,3px)', false, 'rect(1px, 10px, 10px, 1px)'];
        yield 'abs(-2px)' => ['abs(-2px)', true, 'rect(2px, auto, auto, auto)'];
        yield 'sign(-2px)' => ['sign(-2px)', false, 'rect(1px, 10px, 10px, 1px)'];
        yield 'calc(sign(-2px)*-2px)' => ['calc(sign(-2px)*-2px)', true, 'rect(2px, auto, auto, auto)'];
        yield 'calc(sin(90deg)*2px)' => ['calc(sin(90deg)*2px)', true, 'rect(2px, auto, auto, auto)'];
        yield 'sin(2px)' => ['sin(2px)', false, 'rect(1px, 10px, 10px, 1px)'];
        yield 'calc(atan2(2px,2px)/1deg*1px)' => ['calc(atan2(2px,2px)/1deg*1px)', true, 'rect(45px, auto, auto, auto)'];
        yield 'calc(asin(.5)/1deg*1px)' => ['calc(asin(.5)/1deg*1px)', true, 'rect(30px, auto, auto, auto)'];
        yield 'pow(2px,3)' => ['pow(2px,3)', false, 'rect(1px, 10px, 10px, 1px)'];
        yield 'calc(pow(2,3)*1px)' => ['calc(pow(2,3)*1px)', true, 'rect(8px, auto, auto, auto)'];
        yield 'sqrt(4px)' => ['sqrt(4px)', false, 'rect(1px, 10px, 10px, 1px)'];
        yield 'calc(sqrt(4)*1px)' => ['calc(sqrt(4)*1px)', true, 'rect(2px, auto, auto, auto)'];
        yield 'hypot(3px,4px)' => ['hypot(3px,4px)', true, 'rect(5px, auto, auto, auto)'];
        yield 'hypot(3px,4)' => ['hypot(3px,4)', false, 'rect(1px, 10px, 10px, 1px)'];
        yield 'round(1.6px,1px)' => ['round(1.6px,1px)', true, 'rect(2px, auto, auto, auto)'];
        yield 'round(1.6px)' => ['round(1.6px)', false, 'rect(1px, 10px, 10px, 1px)'];
        yield 'mod(5px,3px)' => ['mod(5px,3px)', true, 'rect(2px, auto, auto, auto)'];
        yield 'mod(5px,3)' => ['mod(5px,3)', false, 'rect(1px, 10px, 10px, 1px)'];
    }

    public static function browserMathTypes(): iterable
    {
        yield 'dimensionless calc' => ['calc(2)', false];
        yield 'dimensionless zero calc' => ['calc(0)', false];
        yield 'length ratio is a number' => ['calc(2px / 1px)', false];
        yield 'single length calc' => ['calc(2px)', true];
        yield 'number times length' => ['calc(2 * 1px)', true];
    }
}
