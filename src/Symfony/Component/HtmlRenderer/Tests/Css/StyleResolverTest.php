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
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;

class StyleResolverTest extends TestCase
{
    public function testDocumentElementSiblingFunctionsHaveNoParentElement()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><style>html{width:calc(sibling-index() * 10px)}</style><p>Target</p>');
        $this->assertNull($document->documentElement->parentElement);
        $styles = new StyleResolver()->resolve($document, 400, 200);
        $this->assertSame('calc(1 * 10px)', $styles[$document->documentElement]['width']);
    }

    public function testInvalidBackgroundBlendListDoesNotReplaceAValidDeclaration()
    {
        foreach (['screen, plus-lighter', 'screen,', ',screen', 'screen,,multiply'] as $invalid) {
            $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><style>p{background-blend-mode:multiply}#target{background-blend-mode:'.$invalid.'}</style><p id="target">Target</p>');
            $values = new StyleResolver()->resolve($document, 400, 200)[$document->getElementById('target')];
            $this->assertSame('multiply', $values['background-blend-mode']);
        }
    }

    public function testTextDecorationShorthandCompetesWithLonghandsAndResolvesThickness()
    {
        foreach (['text-decoration:underline wavy red 10%;text-decoration-style:double' => 'double', 'text-decoration-style:double;text-decoration:underline wavy red 10%' => 'wavy'] as $declarations => $expected) {
            $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><p style="font-size:20px;'.$declarations.'">Text</p>');
            $values = new StyleResolver()->resolve($document, 400, 200)[$document->querySelector('p')];
            $this->assertSame('underline', $values['text-decoration-line']);
            $this->assertSame($expected, $values['text-decoration-style']);
            $this->assertSame('red', $values['text-decoration-color']);
            $this->assertSame('2px', $values['text-decoration-thickness']);
        }
    }

    public function testPerNodeUserAgentDeclarationsRespectCascadeOrigins()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><style>*{color:blue}p::after{content:"Author"}</style><p style="padding:0">Text</p>');
        $paragraph = $document->querySelector('p');
        $source = $document->saveHtml();
        $resolver = new StyleResolver(new ResourceLoader(), new FontStyle(), new \Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer(), [], 'p{width:10px;height:10px!important}');
        $styles = $resolver->resolve($document, 400, 200, [[$paragraph, ['user-agent-styles' => ['' => ['color' => 'red', 'width' => '30px', 'height' => '30px', 'padding' => '2px'], 'after' => ['content' => '"UA"', 'color' => 'green']]]]]);
        $this->assertSame('blue', $styles[$paragraph]['color']);
        $this->assertSame('30px', $styles[$paragraph]['width']);
        $this->assertSame('10px', $styles[$paragraph]['height']);
        $this->assertSame('0', $styles[$paragraph]['padding-left']);
        $this->assertSame('"Author"', $resolver->getPseudoStyle($paragraph, 'after')['content']);
        $this->assertSame('green', $resolver->getPseudoStyle($paragraph, 'after')['color']);
        $this->assertSame($source, $document->saveHtml());
    }

    public function testScopedRulesRetainOriginalProximityPriorityWithinCascadeRank()
    {
        $cases = [
            '@scope(.card){p{color:red}}p{color:blue}' => 'red',
            'p{color:blue}@scope(.card){p{color:red}}' => 'red',
            '@scope(.card){p{color:red}}#target{color:blue}' => 'blue',
            '@scope(.card){p{color:red}}p{color:blue!important}' => 'blue',
            '@scope(.card){p{color:red!important}}p{color:blue!important}' => 'red',
            '@layer a,b;@layer a{@scope(.card){p{color:red}}}@layer b{p{color:blue}}' => 'blue',
            '@scope(.card){p{color:red}p{color:blue}}' => 'blue',
        ];
        foreach ($cases as $css => $expected) {
            $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><style>'.$css.'</style><div class="card"><p id="target">Text</p></div>');
            $this->assertSame($expected, new StyleResolver()->resolve($document, 400, 200)[$document->getElementById('target')]['color'], $css);
        }
    }

    public function testLanguageAndDirectionSelectorsUseInheritedNativeSemantics()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><style>span:lang(fr){color:red}span:dir(rtl){background-color:blue}</style><div lang="fr-CA" dir="rtl"><span id="match">Text</span><span id="reset" lang="" dir="ltr" data-html-renderer-lang="fr" data-html-renderer-dir="rtl">Text</span></div>');
        $styles = new StyleResolver()->resolve($document, 400, 200);
        $this->assertSame('red', $styles[$document->getElementById('match')]['color']);
        $this->assertSame('blue', $styles[$document->getElementById('match')]['background-color']);
        $this->assertSame('#000000', $styles[$document->getElementById('reset')]['color']);
        $this->assertArrayNotHasKey('background-color', $styles[$document->getElementById('reset')]);
        $this->assertFalse($document->getElementById('match')->hasAttribute('data-html-renderer-lang'));
    }

    public function testBorderImageShorthandAndSourceCompeteBeforeCascade()
    {
        foreach (['border-image:linear-gradient(red,blue) 30 / 2; border-image-source:none' => 'none', 'border-image-source:none; border-image:linear-gradient(red,blue) 30 / 2' => 'linear-gradient(red,blue)'] as $declarations => $source) {
            $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><div style="'.$declarations.'">Text</div>');
            $styles = new StyleResolver()->resolve($document, 400, 200);
            $this->assertSame($source, $styles[$document->querySelector('div')]['border-image-source']);
        }
        $this->assertSame(['url("two.png")', 2.0], \Symfony\Component\HtmlRenderer\Css\ImageSource::imageSet('image-set("one.png" 1x, "two.png" 2x)', 1.5));
    }

    public function testPickerStylesUseDocumentPseudoWithoutChangingLegacySelector()
    {
        $selector = \Symfony\Component\HtmlRenderer\Css\Selector::parse('select::picker(select)');
        $this->assertNull($selector->pseudoElement);
        $this->assertSame('picker', $selector->forDocument()->pseudoElement);
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><style>select::picker(select){padding:3px;color:red}select:open{border-color:blue}</style><select><option>PHP</option><option>Rust</option></select>');
        $select = $document->querySelector('select');
        $resolver = new StyleResolver();
        $styles = $resolver->resolve($document, 400, 200, [[$select, ['picker-open' => true]]]);
        $this->assertSame('3px', $resolver->getPseudoStyle($select, 'picker')['padding-left']);
        $this->assertSame('red', $resolver->getPseudoStyle($select, 'picker')['color']);
        $this->assertSame('blue', $styles[$select]['border-left-color']);
        $this->assertSame('block', $styles[$document->querySelector('option')]['display']);
    }

    public function testExplicitColorAliasesResolveBeforeValidationIncludingNestedFunctions()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><style>p{--ink:custom-ink;color:var(--ink);border:1px solid 208;background-color:color-mix(in srgb,custom-ink 50%,white)}</style><p>Text</p>');
        $resolver = new StyleResolver(new ResourceLoader(), new FontStyle(), new \Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer(), [], '', ['custom-ink' => '#ff0000', 208 => '#00ff00', 'red' => '#0000ff']);
        $values = $resolver->resolve($document, 400, 200)[$document->querySelector('p')];
        $this->assertSame('#ff0000', $values['color']);
        $this->assertSame('#00ff00', $values['border-left-color']);
        $this->assertSame('color(srgb 1 0.5 0.5)', $values['background-color']);
        $document->querySelector('p')->setAttribute('style', 'color:red');
        $this->assertSame('red', $resolver->resolve($document, 400, 200)[$document->querySelector('p')]['color']);
    }

    public function testSessionMutationReparsesStylesAndKeepsNativeNodeIdentity()
    {
        $session = new \Symfony\Component\HtmlRenderer\HtmlRenderer()->createSession('<!DOCTYPE html><style>p{color:red}</style><p>Text</p>', new \Symfony\Component\HtmlRenderer\RenderingContext(400, 200));
        $document = $session->getDocument();
        $paragraph = $document->querySelector('p');
        $this->assertSame('red', $session->render()->getComputedStyle($paragraph)['color']);
        $document->querySelector('style')->textContent = 'p{color:blue}';
        $this->assertSame('blue', $session->render()->getComputedStyle($paragraph)['color']);
        $document->querySelector('style')->remove();
        $this->assertSame('#000000', $session->render()->getComputedStyle($paragraph)['color']);
    }

    public function testScopedRulesMatchNativeSubtreesAndLimits()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><style>@scope (.card) to (.limit){p{color:red}:scope{background-color:blue}}</style><div class="card"><p id="inside">A</p><div class="limit"><p id="outside">B</p></div></div>');
        $styles = new StyleResolver()->resolve($document, 400, 200);
        $this->assertSame('red', $styles[$document->getElementById('inside')]['color']);
        $this->assertSame('#000000', $styles[$document->getElementById('outside')]['color']);
        $this->assertSame('blue', $styles[$document->querySelector('.card')]['background-color']);
    }

    public function testImplicitScopeFollowsStyleOwnerAndInvalidatesOnMove()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><main><section id="one"><style>@scope{p{color:red}}</style><p id="a">A</p></section><section id="two"><p id="b">B</p></section></main>');
        $resolver = new StyleResolver();
        $first = $resolver->resolve($document, 400, 200);
        $this->assertSame('red', $first[$document->getElementById('a')]['color']);
        $this->assertSame('#000000', $first[$document->getElementById('b')]['color']);
        $document->getElementById('two')->appendChild($document->querySelector('style'));
        $second = $resolver->resolve($document, 400, 200);
        $this->assertSame('#000000', $second[$document->getElementById('a')]['color']);
        $this->assertSame('red', $second[$document->getElementById('b')]['color']);
    }

    public function testOverlayUserAgentDefaultsRespectAuthorDisplay()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><dialog>Dialog</dialog><div popover>Popup</div><div popover style="display:none">Hidden</div>');
        $resolver = new StyleResolver();
        $elements = $document->querySelectorAll('dialog, [popover]');
        $closed = $resolver->resolve($document, 400, 200);
        $this->assertSame('none', $closed[$elements[0]]['display']);
        $this->assertSame('none', $closed[$elements[1]]['display']);
        $opened = $resolver->resolve($document, 400, 200, [[$elements[0], ['modal']], [$elements[1], ['popover-open']], [$elements[2], ['popover-open']]]);
        $this->assertSame('block', $opened[$elements[0]]['display']);
        $this->assertSame('fixed', $opened[$elements[1]]['position']);
        $this->assertSame('none', $opened[$elements[2]]['display']);
        $this->assertSame('rgba(0, 0, 0, 0.3)', $resolver->getPseudoStyle($elements[0], 'backdrop')['background-color']);
    }

    public function testElementFunctionsResolveAfterVariablesAndBeforeShorthandExpansion()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><style>p{--edges:attr(data-gap type(<length>), 2px);padding:var(--edges);width:calc(sibling-index() * 10px);opacity:attr(data-alpha number,.5)}</style><main><p data-gap="3px" data-alpha=".7">A</p><p data-gap="bad">B</p></main>');
        $styles = new StyleResolver()->resolve($document, 400, 200);
        $paragraphs = $document->querySelectorAll('p');
        $this->assertSame('3px', $styles[$paragraphs[0]]['padding-left']);
        $this->assertSame('2px', $styles[$paragraphs[1]]['padding-left']);
        $this->assertSame('calc(2 * 10px)', $styles[$paragraphs[1]]['width']);
        $this->assertSame('.7', $styles[$paragraphs[0]]['opacity']);
        $this->assertSame('.5', $styles[$paragraphs[1]]['opacity']);
    }

    public function testPresentationHintsUseSharedHtmlAlgorithmsAndAuthorOrigin()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><style>*{text-align:left}</style><div align="right">Text</div><table width="75%" bgcolor="#abcdef"></table><textarea cols="12"></textarea>');
        $resolver = new StyleResolver(new ResourceLoader(), new FontStyle(), new \Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer(), [], 'table{width:10px}');
        $styles = $resolver->resolve($document, 400, 200);
        $this->assertSame('left', $styles[$document->querySelector('div')]['text-align']);
        $this->assertSame('75%', $styles[$document->querySelector('table')]['width']);
        $this->assertSame('#abcdef', $styles[$document->querySelector('table')]['background-color']);
        $textarea = $document->querySelector('textarea');
        $this->assertArrayNotHasKey('width', $styles[$textarea]);
        $session = new \Symfony\Component\HtmlRenderer\HtmlRenderer()->createSession($document, new \Symfony\Component\HtmlRenderer\RenderingContext(400, 200, null, null, null, new FontStyle(), [], 'table{width:10px}textarea{border:0;padding:0}'));
        $this->assertSame(96., $session->render()->getBounds($textarea)[0]->width);
        $textarea->setAttribute('cols', '24');
        $this->assertSame(192., $session->render()->getBounds($textarea)[0]->width);
    }

    public function testLogicalEdgesCompeteWithPhysicalDeclarationsInSourceOrder()
    {
        foreach (['margin-block:1em;margin-top:0' => '0', 'margin-top:0;margin-block:1em' => '1em'] as $declarations => $top) {
            $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><p style="'.$declarations.'">Text</p>');
            $styles = new StyleResolver()->resolve($document, 400, 200);
            $this->assertSame($top, $styles[$document->querySelector('p')]['margin-top']);
            $this->assertSame('1em', $styles[$document->querySelector('p')]['margin-bottom']);
        }
    }

    public function testLogicalEdgesRespectOriginDirectionAndWritingMode()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><style>p{margin-top:0;direction:rtl;margin-inline-start:3px;writing-mode:vertical-lr;inline-size:30px;block-size:40px}</style><p>Text</p>');
        $resolver = new StyleResolver(new ResourceLoader(), new FontStyle(), new \Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer(), [], 'p{margin-block:1em}');
        $values = $resolver->resolve($document, 400, 200)[$document->querySelector('p')];
        $this->assertSame('0', $values['margin-top']);
        $this->assertSame('3px', $values['margin-bottom']);
        $this->assertSame('1em', $values['margin-left']);
        $this->assertSame('30px', $values['height']);
        $this->assertSame('40px', $values['width']);
    }

    public function testHtmlDirectionHintInheritsAndAuthorStyleOverrides()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><div dir="rtl"><span id="inherited">Text</span><span id="override" dir="rtl" style="direction:ltr">Text</span></div>');
        $styles = new StyleResolver()->resolve($document, 400, 200);
        $this->assertSame('rtl', $styles[$document->getElementById('inherited')]['direction']);
        $this->assertSame('ltr', $styles[$document->getElementById('override')]['direction']);
    }

    public function testAutomaticHtmlDirectionUsesFirstStrongCharacter()
    {
        if (!class_exists(\IntlChar::class)) {
            $this->markTestSkipped('The optional intl extension is required for automatic direction.');
        }
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><p dir="auto">123 שלום</p>');
        $styles = new StyleResolver()->resolve($document, 400, 200);
        $this->assertSame('rtl', $styles[$document->querySelector('p')]['direction']);
    }

    public function testUserAgentOriginPrecedesAuthorAndReversesForImportant()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><style>p {color:blue; width:20px!important}</style><p style="height:30px!important">Text</p>');
        $resolver = new StyleResolver(new ResourceLoader(), new FontStyle(), new \Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer(), [], 'p { color:red; width:10px!important; height:10px!important; padding:1px }');
        $values = $resolver->resolve($document, 400, 200)[$document->querySelector('p')];
        $this->assertSame('blue', $values['color']);
        $this->assertSame('10px', $values['width']);
        $this->assertSame('10px', $values['height']);
        $this->assertSame('1px', $values['padding']);
    }

    public function testStylesheetRulesAreReusedUntilSourceChanges()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><style>p { color: red }</style><p>Text</p>');
        $resolver = new StyleResolver();
        $property = new \ReflectionProperty(StyleResolver::class, 'sourceStylesheet');
        $resolver->resolve($document, 400, 200);
        $first = $property->getValue($resolver);
        $resolver->resolve($document, 800, 200);
        $this->assertSame($first, $property->getValue($resolver));
        $document->querySelector('style')->textContent = 'p { color: blue }';
        $styles = $resolver->resolve($document, 800, 200);
        $this->assertNotSame($first, $property->getValue($resolver));
        $this->assertSame('blue', $styles[$document->querySelector('p')]['color']);
    }

    public function testWhatTheRulesUseFollowsTheStyleSheet()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><style></style><p>Text</p>');
        $resolver = new StyleResolver();
        $uses = static function (string $css) use ($document, $resolver): array {
            $document->querySelector('style')->textContent = $css;
            $resolver->resolve($document, 400, 200);

            return [$resolver->hasContainerQueries(), $resolver->hasScrollControls()];
        };

        $this->assertSame([false, false], $uses('p { color: red }'));
        $this->assertSame([true, false], $uses('@container (width > 10px) { p { color: red } }'));
        $this->assertSame([true, false], $uses('p { width: 10cqw }'));
        $this->assertSame([false, true], $uses('p::scroll-marker { content: "" }'));
        $this->assertSame([false, true], $uses('p::scroll-button(up) { content: "u" }'));
        $this->assertSame([false, false], $uses('p::scroll-marker { content: none }'));
        $this->assertSame([false, false], $uses(''));
    }

    public function testCascadeInheritanceCustomPropertiesAndState()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><style>body { color: red; --space: 2.5px } #item { color: blue } .item { color: green !important; padding: var(--space) } button:hover { width: 12.5px }</style><body><button id="item" class="item" style="color: purple">Hello</button></body>');
        $element = $document->getElementById('item');
        $styles = new StyleResolver()->resolve($document, 800.5, 600, [[$element, ['hover']]]);
        $this->assertSame('green', $styles[$element]['color']);
        $this->assertSame('2.5px', $styles[$element]['padding']);
        $this->assertSame('12.5px', $styles[$element]['width']);
        $this->assertFalse($element->hasAttribute('data-html-renderer-state'));
    }

    public function testMutationsAndViewportAreResolvedAgain()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><style>p { width: 1.5px } @media (min-width: 500px) { p { width: 2.5px } }</style><p id="item">Hello</p>');
        $element = $document->getElementById('item');
        $resolver = new StyleResolver();
        $this->assertSame('1.5px', $resolver->resolve($document, 400, 300)[$element]['width']);
        $this->assertSame('2.5px', $resolver->resolve($document, 600, 300)[$element]['width']);
        $element->setAttribute('style', 'width: 3.75px');
        $this->assertSame('3.75px', $resolver->resolve($document, 600, 300)[$element]['width']);
    }

    public function testUserAgentDisplayAndHiddenElements()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><style>p { color: red }</style><p><span id="inline">Text</span></p><div hidden id="hidden">Hidden</div>');
        $styles = new StyleResolver()->resolve($document, 800, 600);
        $this->assertSame('none', $styles[$document->querySelector('head')]['display']);
        $this->assertSame('none', $styles[$document->querySelector('style')]['display']);
        $this->assertSame('inline', $styles[$document->getElementById('inline')]['display']);
        $this->assertSame('none', $styles[$document->getElementById('hidden')]['display']);
    }

    public function testVariableExpansionIsBounded()
    {
        $css = '--v0: x;';
        for ($i = 1; $i < 24; ++$i) {
            $css .= '--v'.$i.': var(--v'.($i - 1).')var(--v'.($i - 1).');';
        }
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><p style="'.$css.'; width: var(--v23)">Text</p>');
        $styles = new StyleResolver()->resolve($document, 800, 600);
        $this->assertArrayNotHasKey('width', $styles[$document->querySelector('p')]);
    }

    public function testComputedTypographyDoesNotCompoundInheritedLengths()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><div style="font-size: 2em; line-height: 1.5"><section><p id="inherited">A</p><p id="smaller" style="font-size: 50%">B</p></section></div>');
        $styles = new StyleResolver()->resolve($document, 800, 600);
        $this->assertSame('32px', $styles[$document->getElementById('inherited')]['font-size']);
        $this->assertSame('48px', $styles[$document->getElementById('inherited')]['line-height']);
        $this->assertSame('16px', $styles[$document->getElementById('smaller')]['font-size']);
        $this->assertSame('24px', $styles[$document->getElementById('smaller')]['line-height']);
    }

    public function testAbsoluteLineHeightIsInheritedWithoutScaling()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><div style="font-size: 2em; line-height: 150%"><p style="font-size: 50%">A</p></div>');
        $styles = new StyleResolver()->resolve($document, 800, 600);
        $this->assertSame('16px', $styles[$document->querySelector('p')]['font-size']);
        $this->assertSame('48px', $styles[$document->querySelector('p')]['line-height']);
    }

    public function testComputedStylesRetainNativeWrappersAfterResolverIsReleased()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><p style="color: red">A</p>');
        $styles = new StyleResolver()->resolve($document, 800, 600);
        gc_collect_cycles();
        $this->assertSame('red', $styles[$document->querySelector('p')]['color']);
    }

    public function testLayersImportantReversalSupportsAndNestingUseSharedParser()
    {
        $document = \Dom\HTMLDocument::createFromString(
            '<!DOCTYPE html><style>@layer first, second; @layer first { p { color: red !important; width: 1px } }'
            .' @layer second { p { color: blue !important; width: 2px } }'
            .' p { color: green !important; width: 3px; & > span { height: 4.5px } }'
            .' @supports (display: flex) { p { display: flex } } @supports (unknown: value) { p { width: 99px } }'
            .'</style><p><span>Text</span></p>',
        );
        $styles = new StyleResolver()->resolve($document, 800, 600);
        $this->assertSame('red', $styles[$document->querySelector('p')]['color']);
        $this->assertSame('3px', $styles[$document->querySelector('p')]['width']);
        $this->assertSame('flex', $styles[$document->querySelector('p')]['display']);
        $this->assertSame('4.5px', $styles[$document->querySelector('span')]['height']);
    }

    public function testRegisteredCustomPropertiesApplyInitialValuesAndInheritance()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><style>@property --space { syntax: "<length>"; inherits: false; initial-value: 2.5px } div { --space: 5px } p { padding: var(--space) }</style><div><p>Text</p></div>');
        $styles = new StyleResolver()->resolve($document, 800, 600);
        $this->assertSame('2.5px', $styles[$document->querySelector('p')]['padding']);
    }

    public function testSupportsRejectsUnknownValuesOfKnownProperties()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><style>p { width: 1px } @supports (display: imaginary) { p { width: 2px } } @supports (width: imaginary) { p { width: 3px } }</style><p>Text</p>');
        $styles = new StyleResolver()->resolve($document, 800, 600);
        $this->assertSame('1px', $styles[$document->querySelector('p')]['width']);
    }

    public function testCyclicCustomPropertiesUseConsumerFallbacks()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><p style="--a: var(--a,red); color: var(--a,blue)">A</p><p style="--a: var(--b); --b: var(--a,red); color: var(--a,green)">B</p>');
        $styles = new StyleResolver()->resolve($document, 100, 100);
        $elements = iterator_to_array($document->querySelectorAll('p'));
        $this->assertSame('blue', $styles[$elements[0]]['color']);
        $this->assertSame('green', $styles[$elements[1]]['color']);
    }

    public function testVariableLikeTextInStringsRemainsLiteral()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><style>p::before { content: "var(--missing)" }</style><p>A</p>');
        $resolver = new StyleResolver();
        $resolver->resolve($document, 100, 100);
        $this->assertSame('"var(--missing)"', $resolver->getPseudoStyle($document->querySelector('p'), 'before')['content']);
    }

    public function testShorthandsParticipateInCascadeBeforeValueResolution()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><style>p { margin: 1px 2px !important; margin-left: 99px; border: 2px solid red; border-left-color: blue; --padding: 3px 4px; padding: var(--padding) }</style><p>Text</p>');
        $styles = new StyleResolver()->resolve($document, 100, 100);
        $style = $styles[$document->querySelector('p')];
        $this->assertSame('2px', $style['margin-left']);
        $this->assertSame('3px', $style['padding-top']);
        $this->assertSame('4px', $style['padding-left']);
        $this->assertSame('2px', $style['border-right-width']);
        $this->assertSame('blue', $style['border-left-color']);
        $this->assertSame('red', $style['border-right-color']);
    }

    public function testInvalidLengthsDoNotOverrideEarlierDeclarations()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><p style="width: 12.5px; width: banana; padding: 3px; padding: -2px">Text</p>');
        $style = new StyleResolver()->resolve($document, 100, 100)[$document->querySelector('p')];
        $this->assertSame('12.5px', $style['width']);
        $this->assertSame('3px', $style['padding-left']);
    }

    public function testFontShorthandTakesSizeKeywords()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><p id="medium" style="font: medium monospace"></p><p id="small" style="font: italic Small/2 serif"></p><p id="larger" style="font: larger serif"></p>');
        $styles = new StyleResolver(new ResourceLoader())->resolve($document, 100, 100);
        // Chrome: the medium size of the generic monospace family is 13px
        $this->assertSame(['13px', 'monospace'], [$styles[$document->getElementById('medium')]['font-size'], $styles[$document->getElementById('medium')]['font-family']]);
        $this->assertSame(['13px', '26px', 'italic'], [$styles[$document->getElementById('small')]['font-size'], $styles[$document->getElementById('small')]['line-height'], $styles[$document->getElementById('small')]['font-style']]);
        $this->assertSame('19.2px', $styles[$document->getElementById('larger')]['font-size']);
    }

    public function testFontShorthandAndDeviceDefaultMetricsStayIndependent()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><div id="default">Default</div><p style="font: italic bold 12px/1.5 monospace"><span style="font-weight: lighter">Text</span></p>');
        $styles = new StyleResolver(new ResourceLoader(), new FontStyle('test-family', 10, 10, 500))->resolve($document, 100, 100);
        $default = $styles[$document->getElementById('default')];
        $this->assertSame('test-family', $default['font-family']);
        $this->assertSame('10px', $default['font-size']);
        $this->assertSame('10px', $default['line-height']);
        $this->assertSame('500', $default['font-weight']);
        $font = $styles[$document->querySelector('p')];
        $this->assertSame('12px', $font['font-size']);
        $this->assertSame('18px', $font['line-height']);
        $this->assertSame('italic', $font['font-style']);
        $this->assertSame('700', $font['font-weight']);
        $this->assertSame('400', $styles[$document->querySelector('span')]['font-weight']);
    }

    public function testAuthorCustomPropertyCannotCollideWithTypographyState()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><style>body { --html-line-height-multiplier: red; font-size: 10px; line-height: 2 } p { font-size: 20px; color: var(--html-line-height-multiplier) }</style><p>Text</p>');
        $styles = new StyleResolver()->resolve($document, 100, 100);
        $this->assertSame('red', $styles[$document->querySelector('body')]['--html-line-height-multiplier']);
        $this->assertSame('red', $styles[$document->querySelector('p')]['color']);
        $this->assertSame('40px', $styles[$document->querySelector('p')]['line-height']);
    }

    public function testExplicitAndPseudoInheritancePreserveUnitlessLineHeight()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><style>body { font-size: 10px; line-height: 2 } p { font-size: 20px; line-height: inherit } p::before { content: "A"; font-size: 30px }</style><p>Text</p>');
        $resolver = new StyleResolver();
        $styles = $resolver->resolve($document, 100, 100);
        $this->assertSame('40px', $styles[$document->querySelector('p')]['line-height']);
        $this->assertSame('60px', $resolver->getPseudoStyle($document->querySelector('p'), 'before')['line-height']);
    }
}
