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
use Symfony\Component\HtmlRenderer\Css\BackgroundParser;
use Symfony\Component\HtmlRenderer\Css\ColorValue;
use Symfony\Component\HtmlRenderer\Css\CssParser;
use Symfony\Component\HtmlRenderer\Css\GradientParser;
use Symfony\Component\HtmlRenderer\Css\PositionArea;
use Symfony\Component\HtmlRenderer\Css\ValueTokenizer;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class DeclarationComputedValuesTest extends TestCase
{
    public function testColors()
    {
        $style = self::mappingStyle('color:red;background-color:#112233');
        $this->assertSame([[1.0, 0.0, 0.0], 1.0], ColorValue::parse($style['color']));
        $this->assertSame('#112233', $style['background-color']);
    }

    public function testBackgroundShorthandUsesTheColor()
    {
        $this->assertSame('#112233', self::mappingStyle('background:url(x.png) #112233 no-repeat')['background-color']);
        $this->assertSame('transparent', self::mappingStyle('background:transparent')['background-color']);
    }

    #[DataProvider('provideBackgroundResets')]
    public function testBackgroundShorthandResetsEarlierLayers(string $value, string $color)
    {
        $style = self::mappingStyle('background-color:red;background-image:linear-gradient(red, blue);background:'.$value);
        $this->assertSame($color, $style['background-color']);
        $this->assertSame('none', $style['background-image']);
    }

    public static function provideBackgroundResets(): iterable
    {
        yield ['0 0', 'transparent'];
        yield ['none', 'transparent'];
        yield ['no-repeat center', 'transparent'];
        yield ['#0000ff', '#0000ff'];
    }

    public function testCurrentColorResolvesForBordersAndBackground()
    {
        $style = self::mappingStyle('color:cyan;border:1px solid currentColor;background-color:currentcolor');
        foreach (['color', 'border-top-color', 'border-right-color', 'border-bottom-color', 'border-left-color', 'background-color'] as $property) {
            $this->assertSame('cyan', $style[$property]);
        }
        $style = self::mappingStyle('border-color:currentcolor;color:currentcolor');
        $this->assertSame('#000000', $style['color']);
        $this->assertSame('#000000', $style['border-top-color']);
    }

    public function testFontShorthand()
    {
        $style = self::mappingStyle('font:italic bold 12px/30px Georgia, serif');
        $this->assertSame('700', $style['font-weight']);
        $this->assertSame('italic', $style['font-style']);
        $this->assertSame('12px', $style['font-size']);
        $this->assertSame('30px', $style['line-height']);
        $this->assertSame('Georgia, serif', $style['font-family']);
        $style = self::mappingStyle('font-weight:bold;font:16px monospace');
        $this->assertSame('400', $style['font-weight']);
        $this->assertSame('normal', $style['font-style']);
        $this->assertSame('700', self::mappingStyle('font:700 1rem sans-serif')['font-weight']);
    }

    #[DataProvider('provideComputedDeclarations')]
    public function testComputedDeclarations(string $css, array $expected)
    {
        $style = self::mappingStyle($css);
        foreach ($expected as $property => $value) {
            $this->assertSame($value, $style[$property] ?? null, $property);
        }
    }

    public static function provideComputedDeclarations(): iterable
    {
        yield 'testFlexFlow 1' => ['display:flex;flex-flow:column wrap', ['flex-direction' => 'column', 'flex-wrap' => 'wrap']];
        yield 'testFlexFlow 2' => ['display:flex;flex-flow:wrap row', ['flex-direction' => 'row', 'flex-wrap' => 'wrap']];
        yield 'testFlexFlow 3' => ['display:flex;flex-flow:wrap', ['flex-direction' => 'row', 'flex-wrap' => 'wrap']];
        yield 'testPlaceShorthands 1' => ['display:flex;place-items:end;place-content:stretch center', ['align-items' => 'end', 'align-content' => 'stretch', 'justify-content' => 'center']];
        yield 'testPlaceShorthands 2' => ['display:flex;flex-direction:column;place-content:end;place-items:center', ['align-content' => 'end', 'justify-content' => 'end', 'align-items' => 'center']];
        yield 'testPlaceShorthands 3' => ['display:flex;justify-content:start;place-content:end', ['justify-content' => 'end']];
        yield 'testFlexWrapAndAlignSelf 1' => ['display:flex;flex-wrap:wrap;gap:2 3ch', ['flex-wrap' => 'wrap', 'row-gap' => '2', 'column-gap' => '3ch']];
        yield 'testFlexWrapAndAlignSelf 2' => ['display:flex;flex-flow:row wrap', ['flex-direction' => 'row', 'flex-wrap' => 'wrap']];
        yield 'testFlexWrapAndAlignSelf 3' => ['display:flex;flex-flow:row nowrap', ['flex-wrap' => 'nowrap']];
        yield 'testFlexWrapAndAlignSelf 4' => ['display:flex;flex-flow:column wrap', ['flex-direction' => 'column', 'flex-wrap' => 'wrap']];
        yield 'testFlexWrapAndAlignSelf 5' => ['display:flex;flex-direction:row-reverse', ['flex-direction' => 'row-reverse']];
        yield 'testFlexWrapAndAlignSelf 6' => ['display:flex;flex-direction:column-reverse', ['flex-direction' => 'column-reverse']];
        yield 'testFlexWrapAndAlignSelf 7' => ['display:flex;flex-direction:row', ['flex-direction' => 'row']];
        yield 'testFlexWrapAndAlignSelf 8' => ['align-self:flex-end', ['align-self' => 'flex-end']];
        yield 'testFlexWrapAndAlignSelf 9' => ['align-self:stretch', ['align-self' => 'stretch']];
        yield 'testFlexWrapAndAlignSelf 10' => ['align-self:auto', ['align-self' => 'auto']];
        yield 'testPercentageHeights 1' => ['height:50%', ['height' => '50%']];
        yield 'testPercentageHeights 2' => ['min-height:25%;max-height:8', ['min-height' => '25%', 'max-height' => '8']];
        yield 'testPercentageHeights 3' => ['height:150%', ['height' => '150%']];
        yield 'testPercentageHeights 4' => ['height:50%;max-height:none', ['height' => '50%', 'max-height' => 'none']];
        yield 'testOrderAndMinWidth 1' => ['order:-2', ['order' => '-2']];
        yield 'testOrderAndMinWidth 2' => ['min-width:12ch', ['min-width' => '12ch']];
        yield 'testOrderAndMinWidth 3' => ['min-width:auto', ['min-width' => 'auto']];
        yield 'testText 1' => ['font-weight:700;font-style:oblique;text-decoration:underline line-through', ['font-weight' => '700', 'font-style' => 'oblique', 'text-decoration-line' => 'underline line-through']];
        yield 'testText 2' => ['font-weight:normal;font-style:normal;text-decoration-line:none', ['font-weight' => '400', 'font-style' => 'normal', 'text-decoration-line' => 'none']];
        yield 'testText 3' => ['font-weight:400', ['font-weight' => '400']];
        yield 'testText 4' => ['font-weight:bolder', ['font-weight' => '700']];
        yield 'testText 5' => ['text-decoration:overline', ['text-decoration-line' => 'overline']];
        yield 'testOpacityAndFilter 1' => ['opacity:0.5', ['opacity' => '0.5']];
        yield 'testOpacityAndFilter 2' => ['opacity:50%', ['opacity' => '0.5']];
        yield 'testOpacityAndFilter 3' => ['opacity:1', ['opacity' => '1']];
        yield 'testOpacityAndFilter 4' => ['filter:invert(1)', ['filter' => 'invert(1)']];
        yield 'testOpacityAndFilter 5' => ['filter:invert()', ['filter' => 'invert()']];
        yield 'testOpacityAndFilter 6' => ['filter:none', ['filter' => 'none']];
        yield 'testOpacityAndFilter 7' => ['filter:blur(2px)', ['filter' => 'blur(2px)']];
        yield 'testDisplayAndVisibility 1' => ['display:none', ['display' => 'none']];
        yield 'testDisplayAndVisibility 2' => ['display:block', ['display' => 'block']];
        yield 'testDisplayAndVisibility 3' => ['visibility:hidden', ['visibility' => 'hidden']];
        yield 'testDisplayAndVisibility 4' => ['visibility:collapse', ['visibility' => 'collapse']];
        yield 'testDisplayAndVisibility 5' => ['visibility:visible', ['visibility' => 'visible']];
        yield 'testFlexbox 1' => ['display:flex', ['display' => 'flex']];
        yield 'testFlexbox 3' => ['display:flex;flex-direction:row-reverse', ['flex-direction' => 'row-reverse']];
        yield 'testFlexbox 4' => ['display:block', ['display' => 'block']];
        yield 'testFlexbox 5' => ['flex:2 1 0', ['flex-grow' => '2', 'flex-shrink' => '1', 'flex-basis' => '0']];
        yield 'testFlexbox 6' => ['flex:none', ['flex-grow' => '0', 'flex-shrink' => '0', 'flex-basis' => 'auto']];
        yield 'testFlexbox 7' => ['flex:auto', ['flex-grow' => '1', 'flex-shrink' => '1', 'flex-basis' => 'auto']];
        yield 'testFlexbox 8' => ['flex-grow:2.6', ['flex-grow' => '2.6']];
        yield 'testFlexbox 9' => ['flex-grow:2.0', ['flex-grow' => '2.0']];
        yield 'testFlexbox 10' => ['flex:0.5 0.25', ['flex-grow' => '0.5', 'flex-shrink' => '0.25']];
        yield 'testFlexbox 11' => ['flex:1', ['flex-grow' => '1', 'flex-shrink' => '1', 'flex-basis' => '0']];
        yield 'testFlexbox 12' => ['flex:10ch', ['flex-grow' => '1', 'flex-shrink' => '1', 'flex-basis' => '10ch']];
        yield 'testFlexbox 13' => ['flex:0 0 12ch', ['flex-grow' => '0', 'flex-shrink' => '0', 'flex-basis' => '12ch']];
        yield 'testFlexbox 14' => ['flex-basis:content', ['flex-basis' => 'content']];
        yield 'testFlexbox 15' => ['flex-basis:30%', ['flex-basis' => '30%']];
        yield 'testFlexbox 16' => ['flex:1 1 30%', ['flex-basis' => '30%']];
        yield 'testFlexbox 17' => ['flex-basis:130%', ['flex-basis' => '130%']];
        yield 'testFlexbox 18' => ['flex-basis:30%;flex:1 1 4ch', ['flex-basis' => '4ch']];
        yield 'testTextAlign 1' => ['text-align:justify', ['text-align' => 'justify']];
        yield 'testTextAlign 2' => ['text-align:center', ['text-align' => 'center']];
        yield 'testTextAlign 3' => ['text-align:end', ['text-align' => 'end']];
        yield 'testWidth 1' => ['max-width:40ch', ['max-width' => '40ch']];
        yield 'testWidth 2' => ['width:80px', ['width' => '80px']];
        yield 'testWidth 3' => ['max-width:0', ['max-width' => '0']];
        yield 'testWidth 4' => ['max-width:50%', ['max-width' => '50%']];
        yield 'testCaretShape 1' => ['caret-shape:auto', ['caret-shape' => 'auto']];
        yield 'testCaretShape 2' => ['caret-shape:block', ['caret-shape' => 'block']];
        yield 'testCaretShape 3' => ['caret-shape:underscore', ['caret-shape' => 'underscore']];
        yield 'testCaretShape 4' => ['caret-shape:underscore;caret-animation:manual', ['caret-shape' => 'underscore', 'caret-animation' => 'manual']];
        yield 'testCaretShape 5' => ['caret-animation:manual', ['caret-animation' => 'manual']];
        yield 'testCaretColor 1' => ['caret-color:red', ['caret-color' => 'red']];
        yield 'testCaretColor 2' => ['caret-color:#102030', ['caret-color' => '#102030']];
        yield 'testCaretColor 3' => ['caret-color:auto', ['caret-color' => null]];
        yield 'testCaretColor 4' => ['caret-color:transparent', ['caret-color' => 'transparent']];
        yield 'testCaretColor 6' => ['caret:auto', ['caret-color' => null]];
    }

    #[DataProvider('provideDeclarationSupport')]
    public function testDeclarationSupport(string $property, string $value, bool $expected)
    {
        $this->assertSame($expected, (new CssParser())->supports('('.$property.': '.$value.')'));
    }

    public static function provideDeclarationSupport(): iterable
    {
        yield 'testSupports 1' => ['color', 'rebeccapurple', true];
        yield 'testSupports 2' => ['COLOR', ' red ', true];
        yield 'testSupports 3' => ['color', 'nope', false];
        yield 'testSupports 4' => ['color', 'inherit', true];
        yield 'testSupports 5' => ['--brand', 'anything', true];
        yield 'testSupports exact custom property' => ['--anything', 'x', true];
        yield 'testSupports exact ignored zoom' => ['zoom', '2', false];
        yield 'testSupports exact unknown property' => ['nope', '0', false];
        yield 'testSupports 6' => ['tui-nonsense', 'none', false];
        yield 'testSupports 8' => ['gap', '5%', true];
        yield 'testSupports 10' => ['justify-content', 'diagonal', false];
        yield 'testFlexFlow 1' => ['flex-flow', 'diagonal', false];
        yield 'testFlexWrapAndAlignSelf 1' => ['flex-wrap', 'sideways', false];
        yield 'testOrderAndMinWidth 1' => ['order', '1.5', false];
        yield 'testOrderAndMinWidth 2' => ['min-width', '96px', true];
        yield 'testOrderAndMinWidth 3' => ['min-width', '50%', true];
        yield 'testOrderAndMinWidth 4' => ['min-width', 'wide', false];
        yield 'testDecorationStyleAndColor 1' => ['text-decoration-style', 'zigzag', false];
        yield 'testDecorationStyleAndColor 2' => ['text-decoration', 'underline sparkly', false];
        yield 'testInvalidColorIsReported 1' => ['color', 'nope', false];
        yield 'testPadding 1' => ['padding', '1px 2px 3px 4px 5px', false];
        yield 'testPaddingSides 1' => ['padding-top', 'auto', false];
        yield 'testObjectPosition 1' => ['object-position', 'left right', false];
        yield 'testObjectPosition 2' => ['object-position', 'top top', false];
        yield 'testObjectPosition 3' => ['object-position', 'left 2ch right', false];
        yield 'testObjectPosition 4' => ['object-position', '2ch 1px 3px', false];
        yield 'testBorderShorthand 1' => ['border', '1px wavy', false];
        yield 'testBorderLonghands 1' => ['border-style', 'wavy', false];
        yield 'testBorderLonghands 2' => ['border-width', 'auto', false];
        yield 'testBorderLonghands 3' => ['border-top', 'nope', false];
        yield 'testBorderLonghands 4' => ['border-color', 'nope', false];
        yield 'testBorderRadiusRoundsSolidBordersWhateverTheOrder 1' => ['border-radius', 'big', false];
        yield 'testText 1' => ['font-weight', 'heavy', false];
        yield 'testText 2' => ['font-style', 'slanted', false];
        yield 'testOpacityAndFilter 1' => ['opacity', 'half', false];
        yield 'testFlexbox 1' => ['flex-direction', 'diagonal', false];
        yield 'testFlexbox 3' => ['flex-grow', 'big', false];
        yield 'testFlexbox 4' => ['flex', '1 2 3 4', false];
        yield 'testGapFollowsTheDirection 1' => ['gap', 'wide', false];
        yield 'testTextAlign 1' => ['text-align', 'middle', false];
        yield 'testCaretShape 1' => ['caret-shape', 'heart', false];
        yield 'testCaretColor 1' => ['caret-color', 'nope', false];
        yield 'testFontSize 1' => ['font-size', '12', false];
        yield 'testFontSize 2' => ['font-size', '2em', true];
        yield 'testFontSize 3' => ['font-size', 'big', false];
        yield 'testVerticalWritingModes 1' => ['writing-mode', 'diagonal', false];
        yield 'testBoxSizing 1' => ['box-sizing', 'padding-box', false];
        yield 'testBackgroundLayout 1' => ['background-position', 'top 2ch', false];
        yield 'testBackgroundLayout 2' => ['background-position', 'left right', false];
        yield 'testBackgroundLayout 3' => ['background-position', 'center 1px top', false];
        yield 'testBackgroundLayout 4' => ['background-position', '1px 2px 3px 4px 5px', false];
        yield 'testBackgroundLayout 5' => ['background-size', '-1ch', false];
        yield 'testBackgroundLayout 6' => ['background-size', '1px 2px 3px', false];
        yield 'testBackgroundLayout 7' => ['background-repeat', 'repeat-x repeat', false];
        yield 'testBackgroundLayout 8' => ['background-origin', 'text', false];
        yield 'testBackgroundLayout original scalar invalid1' => ['background-position', 'center 1 top', false];
        yield 'testBackgroundLayout original scalar invalid2' => ['background-position', '1 2 3 4 5', false];
        yield 'testBackgroundLayout original scalar invalid3' => ['background-size', '1 2 3', false];
        yield 'testBackgroundLayout valid centered top' => ['background-position', 'center top', true];
        yield 'testBackgroundLayout valid edge percentage' => ['background-position', 'bottom 10% right', true];
        yield 'testFlexWrapAndAlignSelf exact align-self invalid' => ['align-self', 'sideways', false];
        yield 'testTranslationsAndOverline supported percent' => ['transform', 'translate(-50%, -50%)', true];
        yield 'testTranslationsAndOverline 3D functions' => ['transform', 'scale(1.05) rotate(45deg) skewX(10deg) matrix(1, 0, 0, 1, 0, 0) perspective(100px) rotateY(1turn) translateZ(1em)', true];
        yield 'testTranslationsAndOverline 3D function of a length angle' => ['transform', 'rotateX(10px)', false];
        yield 'testTranslationsAndOverline negative perspective' => ['transform', 'perspective(-1px)', false];
        yield 'testTranslationsAndOverline 1' => ['transform', 'bogus(1)', false];
    }

    public function testOriginalBackgroundSizeResetAndAxisOverride()
    {
        $style = self::mappingStyle('background-size:4ch;background:blue;background-position-x:25%');
        $this->assertSame('auto', $style['background-size']);
        $this->assertSame('25%', $style['background-position-x']);
    }

    public function testFontFamilyListsRemainCssListsWithoutTerminalRewriting()
    {
        foreach ([['"big", monospace', '"big", monospace'], ['monospace', 'monospace'], ['""', '""'], ['ui-sans-serif, system-ui, Inter', 'ui-sans-serif, system-ui, Inter'], ['Inter, "slant", sans-serif', 'Inter, "slant", sans-serif'], ['Inter', 'Inter']] as [$value, $expected]) {
            $this->assertSame($expected, self::mappingStyle('font-family:'.$value)['font-family']);
        }
    }

    public function testKeywordsAndCustomPropertiesParticipateInTheCascade()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><main style="color:cyan"><h1 id="p" style="--accent:red;color:inherit;font-weight:initial;text-shadow:1px red;transition:all 1s">X</h1></main>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 100));
        $style = $result->getComputedStyle($document->getElementById('p'));
        $this->assertSame('cyan', $style['color']);
        $this->assertSame('400', $style['font-weight']);
        $this->assertSame('red', $style['--accent']);
        $this->assertSame('#000000', self::mappingStyle('color:initial')['color']);
    }

    public function testInvalidColorsDoNotReplaceThePriorValidValue()
    {
        $this->assertSame('cyan', self::mappingStyle('color:cyan;color:nope')['color']);
        $this->assertSame('#000000', self::mappingStyle('color:nope')['color']);
    }

    public function testVerticalWritingModesResolveLogicalPropertiesWithoutRotatingCssFacts()
    {
        $style = self::mappingStyle('writing-mode:vertical-rl;padding-inline-start:1;padding-block:2 3;inline-size:4');
        $this->assertSame('vertical-rl', $style['writing-mode']);
        $this->assertSame('1', $style['padding-top']);
        $this->assertSame('2', $style['padding-right']);
        $this->assertSame('3', $style['padding-left']);
        $this->assertSame('4', $style['height']);
        $this->assertSame('4', self::mappingStyle('writing-mode:vertical-rl;inline-size:4')['height']);
        $this->assertSame('10ch', self::mappingStyle('writing-mode:vertical-rl;block-size:10ch')['width']);
        $this->assertSame('2', self::mappingStyle('writing-mode:vertical-lr;margin-block-start:2')['margin-left']);
        $this->assertSame('3', self::mappingStyle('writing-mode:vertical-rl;direction:rtl;padding-inline-start:3')['padding-bottom']);
        $this->assertSame('horizontal-tb', self::mappingStyle('writing-mode:horizontal-tb')['writing-mode']);
        $this->assertSame('vertical-rl', self::mappingStyle('writing-mode:tb-rl')['writing-mode']);
    }

    public function testRightToLeftResolvesLogicalEdgesAndRetainsLogicalAlignment()
    {
        $style = self::mappingStyle('direction:rtl;padding-inline-start:2;margin-inline:1 3');
        $this->assertSame('2', $style['padding-right']);
        $this->assertSame('1', $style['margin-right']);
        $this->assertSame('3', $style['margin-left']);
        $this->assertSame('end', self::mappingStyle('direction:rtl;text-align:end')['text-align']);
        $style = self::mappingStyle('padding-inline-start:2;position:absolute;inset-inline-start:3;inset-block:1 2');
        $this->assertSame('2', $style['padding-left']);
        $this->assertSame('1', $style['top']);
        $this->assertSame('2', $style['bottom']);
        $this->assertSame('3', $style['left']);
    }

    public function testDisplayTableRolesRemainDistinctCssRoles()
    {
        foreach (['table', 'table-row-group', 'table-header-group', 'table-cell', 'table-row', 'table-caption'] as $display) {
            $this->assertSame($display, self::mappingStyle('display:'.$display)['display']);
        }
    }

    public function testWhitespaceValidationIsOwnedByTheCssEngine()
    {
        $this->assertTrue((new CssParser())->supports('(white-space:nowrap)'));
        $this->assertFalse((new CssParser())->supports('(white-space:sideways)'));
        $this->assertSame('pre', self::mappingStyle('white-space:pre;white-space:sideways')['white-space']);
    }

    public function testVendorPrefixesDoNotAliasUnrelatedStandardProperties()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div id="p" style="width:100px;-o-object-fit:cover;-moz-user-select:none;-webkit-mask-image:none;-ms-text-align:center">X</div>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 100, null, null, null, null, [], ''));
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        $this->assertSame(0.0, $text[0]['x']);
        $this->assertFalse((new CssParser())->supports('(-webkit-text-align:center)'));
        $this->assertFalse((new CssParser())->supports('(-webkit-nonsense:yes)'));
        $document->getElementById('p')->setAttribute('style', 'width:100px;text-align:center');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 100, null, null, null, null, [], ''));
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        $this->assertSame(46.0, $text[0]['x']);
    }

    #[DataProvider('provideInvalidLaterDeclarations')]
    public function testInvalidLaterDeclarationsPreserveThePriorImplementedValues(string $css, string $property, string $expected)
    {
        $this->assertSame($expected, self::mappingStyle($css)[$property]);
    }

    public static function provideInvalidLaterDeclarations(): iterable
    {
        yield 'testFlexFlow invalid' => ['flex-flow:column wrap;flex-flow:diagonal', 'flex-direction', 'column'];
        yield 'testOrderAndMinWidth invalid fractional' => ['order:-2;order:1.5', 'order', '-2'];
        yield 'testText invalid weight' => ['font-weight:700;font-weight:heavy', 'font-weight', '700'];
        yield 'testText invalid style' => ['font-style:italic;font-style:slanted', 'font-style', 'italic'];
        yield 'testFlexbox invalid direction' => ['flex-direction:column;flex-direction:diagonal', 'flex-direction', 'column'];
        yield 'testFlexbox invalid keyword' => ['flex:1 1 4ch;flex:big', 'flex-basis', '4ch'];
        yield 'testFlexbox invalid four values' => ['flex:1 1 4ch;flex:1 2 3 4', 'flex-basis', '4ch'];
        yield 'testCaretColor invalid color' => ['caret-color:red;caret-color:nope', 'caret-color', 'red'];
    }

    public function testFlexFlowAndBasisKeepTheOriginalLonghandInputs()
    {
        $this->assertSame('wrap', self::mappingStyle('display:flex;flex-wrap:wrap;flex-direction:column')['flex-wrap']);
        $style = self::mappingStyle('flex-flow:column-reverse wrap');
        $this->assertSame('column-reverse', $style['flex-direction']);
        $this->assertSame('wrap', $style['flex-wrap']);
        $this->assertSame('8', self::mappingStyle('flex-basis:8')['flex-basis']);
    }

    #[DataProvider('provideObjectPositions')]
    public function testObjectPositionParsingRetainsPercentagesAndEdgeOffsets(string $value, ?array $expected)
    {
        $actual = GradientParser::position(ValueTokenizer::split($value), static fn (string $value, bool $vertical): ?float => match ($value) {
            '0' => 0.0,
            '2ch' => 16.0,
            '-2ch' => -16.0,
            '1' => 1.0,
            '3' => 3.0,
            default => null,
        });
        $this->assertSame($expected, $actual);
    }

    public static function provideObjectPositions(): iterable
    {
        $axis = static fn (float $percent, float $offset = 0.0, bool $end = false): array => ['percent' => $percent, 'offset' => $offset, 'fromEnd' => $end];
        yield 'left top' => ['left top', [$axis(0), $axis(0)]];
        yield 'top right' => ['top right', [$axis(100), $axis(0)]];
        yield 'bottom' => ['bottom', [$axis(50), $axis(100)]];
        yield 'right' => ['right', [$axis(100), $axis(50)]];
        yield '25%' => ['25%', [$axis(25), $axis(50)]];
        yield '0 75%' => ['0 75%', [$axis(0), $axis(75)]];
        yield 'large negative percentage retains CSS value' => ['-99999999%', [$axis(-99999999), $axis(50)]];
        yield 'left right invalid' => ['left right', null];
        yield 'top top invalid' => ['top top', null];
        yield 'lengths' => ['2ch 1', [$axis(0, 16), $axis(0, 1)]];
        yield 'edge offsets' => ['right 2ch bottom 1', [$axis(0, 16, true), $axis(0, 1, true)]];
        yield 'percentage edge' => ['right 10% bottom', [$axis(10, 0, true), $axis(100)]];
        yield 'negative edge offset' => ['right -2ch bottom', [$axis(0, -16, true), $axis(100)]];
        yield 'right with vertical length' => ['right 3', [$axis(100), $axis(0, 3)]];
        yield 'opposing edge invalid' => ['left 2ch right', null];
        yield 'three lengths invalid' => ['2ch 1 3', null];
    }

    public function testBackgroundLayoutRetainsRepeatBoxesAndSizeWithoutLegacyDto()
    {
        $parts = BackgroundParser::components('linear-gradient(red,blue) right 2ch bottom 1 / 50% auto no-repeat content-box padding-box');
        $this->assertSame('right 2ch bottom 1', $parts['background-position']);
        $this->assertSame('50% auto', $parts['background-size']);
        $this->assertSame('no-repeat', $parts['background-repeat']);
        $this->assertSame('content-box', $parts['background-origin']);
        $this->assertSame('padding-box', $parts['background-clip']);
        $length = static fn (string $value, bool $vertical): ?float => match ($value) {
            '4ch' => 32.0,
            default => null,
        };
        $this->assertSame(['no-repeat', 'repeat'], BackgroundParser::part('background-repeat', 'repeat-y', $length));
        $this->assertSame('text', BackgroundParser::part('background-clip', 'text', $length));
        $this->assertSame('padding-box', BackgroundParser::part('background-origin', 'padding-box', $length));
        foreach ([['background-size', '-1ch'], ['background-size', '1 2 3'], ['background-repeat', 'repeat-x repeat'], ['background-origin', 'text']] as [$property, $value]) {
            $this->assertNull(BackgroundParser::part($property, $value, $length));
        }
    }

    public function testBackgroundEndOffsetRetainsTheRecordedFortySixColumnPosition()
    {
        $position = GradientParser::position(ValueTokenizer::split('right 2ch bottom 1'), static fn (string $value, bool $vertical): ?float => match ($value) {
            '2ch' => 16.0,
            '1' => 16.0,
            default => null,
        });
        $axis = \Symfony\Component\HtmlRenderer\Paint\BackgroundGeometry::axis(0, 480, 96, $position[0], 'no-repeat');
        $this->assertSame(368.0, $axis['start']);
        $this->assertSame(46.0, $axis['start'] / 8);
    }

    public function testLogicalPositionAreaRetainsTheOriginalAxisCases()
    {
        foreach ([['span-x-start top', ['top', 'span-left']], ['block-end', ['bottom', 'center']], ['start end', ['top', 'right']], ['end', ['bottom', 'right']], ['span-inline-end span-block-start', ['span-top', 'span-right']], ['x-start inline-end', null]] as [$value, $expected]) {
            $this->assertSame($expected, PositionArea::parse($value));
        }
    }

    #[DataProvider('provideFontSizes')]
    public function testFontSizeReachesComputedValuesAndTextPaint(string $size, float $expected)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p id="p" style="font-size:'.$size.'">X</p>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 200));
        $this->assertSame($expected, (float) $result->getComputedStyle($document->getElementById('p'))['font-size']);
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        $this->assertCount(1, $text);
        $this->assertSame('X', $text[0]['text']);
        $this->assertSame($expected, $text[0]['font-size']);
    }

    public static function provideFontSizes(): iterable
    {
        yield 'testFontSize em' => ['2em', 32.0];
        yield 'testFontSize px32' => ['32px', 32.0];
        yield 'testFontSize px48' => ['48px', 48.0];
        yield 'testFontSize percentage' => ['200%', 32.0];
        yield 'testFontSize rem160 not capped in Core' => ['10rem', 160.0];
        yield 'testFontSize xx-large' => ['xx-large', 32.0];
        yield 'testFontSize one em' => ['1em', 16.0];
        yield 'testFontSize medium' => ['medium', 16.0];
        yield 'testFontSize clamp' => ['clamp(1rem, 2vw, 3rem)', 16.0];
        yield 'testFontSize invalid number' => ['12', 16.0];
    }

    public function testSmallerIsRelativeToItsActualParentFont()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><main style="font-size:16px"><p id="p" style="font-size:smaller">X</p></main>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 100));
        $this->assertLessThan(16.0, (float) $result->getComputedStyle($document->getElementById('p'))['font-size']);
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        $this->assertLessThan(16.0, $text[0]['font-size']);
    }

    #[DataProvider('provideSupportedDeclarations')]
    public function testImplementedDeclarationActivatesItsSupportsBranch(string $property, string $value)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>#p{color:red}@supports('.$property.':'.$value.'){#p{color:lime}}</style><p id="p">X</p>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 100));
        $this->assertSame('lime', $result->getComputedStyle($document->getElementById('p'))['color']);
        $this->assertContains('#00ff00', array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']), 'color'));
        $this->assertTrue((new CssParser())->supports('('.$property.':'.$value.')'));
    }

    public static function provideSupportedDeclarations(): iterable
    {
        yield 'testSupports border' => ['border', '1px solid currentcolor'];
        yield 'testSupports place-items' => ['place-items', 'center stretch'];
        yield 'testBackgroundLayout two positions' => ['background-position', 'center top'];
        yield 'testBackgroundLayout edge offset' => ['background-position', 'bottom 10% right'];
        yield 'testTranslationsAndOverline percentage translation' => ['transform', 'translate(-50%, -50%)'];
    }

    public function testOriginalUnitlessMathGapActivatesItsOptedInSupportsBranch()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>#p{color:red}@supports(row-gap:calc(1 + 1)){#p{color:lime}}</style><p id="p">X</p>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 100, null, null, null, null, [], '', [], null, null, null, true));
        $this->assertSame('lime', $result->getComputedStyle($document->getElementById('p'))['color']);
        $this->assertTrue((new CssParser(null, null, false, true))->supports('(row-gap:calc(1 + 1))'));
    }

    public function testNegativeFlexGrowIsUnsupportedAndDoesNotReplaceThePriorValue()
    {
        $this->assertFalse((new CssParser())->supports('(flex-grow:-1)'));
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div id="p" style="flex-grow:2;flex-grow:-1">X</div>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 100));
        $this->assertSame('2', $result->getComputedStyle($document->getElementById('p'))['flex-grow']);
    }

    private static function mappingStyle(string $css): array
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p id="p" style="'.htmlspecialchars($css, \ENT_QUOTES).'">X</p>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 100, null, null, null, null, [], null, [], null, null, null, true));

        return $result->getComputedStyle($document->getElementById('p'));
    }
}
