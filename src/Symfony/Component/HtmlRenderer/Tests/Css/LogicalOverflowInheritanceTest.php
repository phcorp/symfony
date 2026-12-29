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
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class LogicalOverflowInheritanceTest extends TestCase
{
    #[DataProvider('provideAxes')]
    public function testInheritanceUsesTheReceivingPhysicalAxis(string $parentMode, string $childMode, string $direction, string $property, array $expected)
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>#parent{writing-mode:'.$parentMode.';direction:'.$direction.';overflow-x:scroll;overflow-y:hidden}#child{writing-mode:'.$childMode.';'.$property.':inherit}</style><div id="parent"><div id="child">X</div></div>', new RenderingContext(500, 500));
        $child = $session->getDocument()->querySelector('#child');
        $source = $session->getDocument()->saveHtml();
        $style = $session->render()->getComputedStyle($child);
        $this->assertSame($expected, [$style['overflow-x'] ?? 'visible', $style['overflow-y'] ?? 'visible']);
        $this->assertNotNull($session->render()->getScrollGeometry($child));
        $this->assertSame($source, $session->getDocument()->saveHtml());
    }

    public static function provideAxes(): iterable
    {
        foreach (['horizontal-tb', 'vertical-rl'] as $parentMode) {
            foreach (['horizontal-tb', 'vertical-rl'] as $childMode) {
                foreach (['ltr', 'rtl'] as $direction) {
                    foreach (['overflow-inline', 'overflow-block'] as $property) {
                        $x = ('overflow-inline' === $property) === ('horizontal-tb' === $childMode);
                        yield [$parentMode, $childMode, $direction, $property, $x ? ['scroll', 'auto'] : ['auto', 'hidden']];
                    }
                }
            }
        }
    }

    #[DataProvider('provideVariablesAndOrder')]
    public function testVariablesAndWritingModeOrderResolveBeforeInheritance(string $css, array $expected)
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>#parent{overflow-x:scroll;overflow-y:hidden}#child{'.$css.'}</style><div id="parent"><div id="child">X</div></div>', new RenderingContext(500, 500));
        $style = $session->render()->getComputedStyle($session->getDocument()->querySelector('#child'));
        $this->assertSame($expected, [$style['overflow-x'] ?? 'visible', $style['overflow-y'] ?? 'visible']);
    }

    public static function provideVariablesAndOrder(): iterable
    {
        yield ['writing-mode:vertical-rl;overflow-inline:inherit', ['auto', 'hidden']];
        yield ['overflow-inline:inherit;writing-mode:vertical-rl', ['auto', 'hidden']];
        yield ['--mode:vertical-rl;overflow-inline:inherit;writing-mode:var(--mode)', ['auto', 'hidden']];
        yield ['--inherit:inherit;overflow-inline:var(--inherit);writing-mode:vertical-rl', ['visible', 'visible']];
        yield ['overflow-inline:var(--missing, inherit);writing-mode:vertical-rl', ['auto', 'hidden']];
        yield ['overflow-block:var(--missing, inherit);writing-mode:vertical-rl', ['scroll', 'auto']];
        yield ['overflow-inline:unset;writing-mode:vertical-rl', ['visible', 'visible']];
        yield ['overflow-inline:var(--missing, INHERIT);writing-mode:vertical-rl', ['auto', 'hidden']];
    }

    public function testAnimatedCustomPropertyRemappingKeepsTheInheritedAxis()
    {
        $document = \Dom\HTMLDocument::createFromString(
            '<!doctype html><style>@property --tone{syntax:"<color>";inherits:true;initial-value:red}'
            .'@keyframes tone{from{--tone:red}to{--tone:blue}}#parent{overflow-x:scroll;overflow-y:hidden}'
            .'#child{--mode:vertical-rl;writing-mode:var(--mode);overflow-inline:var(--missing,inherit);'
            .'color:var(--tone);animation:tone 1s linear both}</style><div id="parent"><div id="child">X</div>'
            .'</div>',
        );
        $child = $document->querySelector('#child');
        $source = $document->saveHtml();
        $resolver = new StyleResolver();
        $timeline = new \Symfony\Component\HtmlRenderer\Animation\Timeline();
        foreach ([0., .5, 1.] as $time) {
            $style = $resolver->resolve($document, 500, 500, [], $timeline, $time)[$child];
            $this->assertSame(['auto', 'hidden'], [$style['overflow-x'], $style['overflow-y']]);
            $this->assertSame('vertical-rl', $style['writing-mode']);
            if (.5 === $time) {
                $this->assertSame('#800080', $style['color']);
            }
        }
        $this->assertSame($source, $document->saveHtml());
    }

    public function testRootInheritanceUsesInitialPhysicalOverflow()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>html{overflow-inline:inherit;overflow-block:var(--missing,inherit);writing-mode:vertical-rl}</style><p>X</p>', new RenderingContext(500, 500));
        $style = $session->render()->getComputedStyle($session->getDocument()->documentElement);
        $this->assertSame(['visible', 'visible'], [$style['overflow-x'] ?? 'visible', $style['overflow-y'] ?? 'visible']);
    }

    #[DataProvider('providePhysicalWinnerOrder')]
    public function testLogicalInheritanceRespectsTheActualPhysicalWinner(string $css, array $expected)
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>#parent{overflow-x:scroll;overflow-y:hidden}#child{'.$css.'}</style><div id="parent"><div id="child">X</div></div>', new RenderingContext(500, 500));
        $style = $session->render()->getComputedStyle($session->getDocument()->querySelector('#child'));
        $this->assertSame($expected, [$style['overflow-x'] ?? 'visible', $style['overflow-y'] ?? 'visible']);
    }

    public static function providePhysicalWinnerOrder(): iterable
    {
        yield ['overflow-inline:inherit;overflow-x:hidden', ['hidden', 'auto']];
        yield ['overflow-x:hidden;overflow-inline:inherit', ['scroll', 'auto']];
        yield ['overflow-inline:var(--missing,inherit);overflow-x:hidden;writing-mode:vertical-rl', ['hidden', 'hidden']];
        yield ['overflow-y:scroll;overflow-inline:inherit;writing-mode:vertical-rl', ['auto', 'hidden']];
        yield ['overflow-inline:inherit;overflow-y:scroll;writing-mode:vertical-rl', ['auto', 'scroll']];
    }

    public function testInheritedLogicalComputedValuesIncludePhysicalOverflowCoupling()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><html style="overflow-block:inherit;overflow-x:scroll"><body><div style="overflow:visible"><div id="child" style="overflow-inline:inherit;overflow-y:scroll">X</div></div></body></html>');
        $resolver = new StyleResolver();
        $styles = $resolver->resolve($document, 500, 500);
        $this->assertSame('auto', $styles[$document->documentElement]['overflow-block']);
        $this->assertSame('auto', $styles[$document->documentElement]['overflow-y']);
        $this->assertSame('auto', $styles[$document->querySelector('#child')]['overflow-inline']);
        $this->assertSame('auto', $styles[$document->querySelector('#child')]['overflow-x']);
    }

    #[DataProvider('provideInheritedLosers')]
    public function testLosingInheritedLogicalTokensPublishTheWinningComputedPhysicalValue(string $css, string $logical, string $physical, string $expected, bool $pseudo)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>#parent,#child{overflow-x:scroll;overflow-y:hidden}#child'.($pseudo ? '::before' : '').'{content:"X";'.$css.'}</style><div id="parent"><div id="child">X</div></div>');
        $element = $document->querySelector('#child');
        $resolver = new StyleResolver();
        $styles = $resolver->resolve($document, 500, 500);
        $style = $pseudo ? $resolver->getPseudoStyle($element, 'before') : $styles[$element];
        $this->assertSame($expected, $style[$logical]);
        $this->assertSame($expected, $style[$physical]);
    }

    public static function provideInheritedLosers(): iterable
    {
        foreach ([false, true] as $pseudo) {
            yield ['overflow-inline:inherit;overflow-x:hidden', 'overflow-inline', 'overflow-x', 'hidden', $pseudo];
            yield ['overflow-inline:var(--missing,inherit);overflow-x:hidden', 'overflow-inline', 'overflow-x', 'hidden', $pseudo];
            yield ['overflow-block:inherit;overflow-y:scroll', 'overflow-block', 'overflow-y', 'scroll', $pseudo];
        }
    }

    public function testGeneratedPseudoUsesItsOwnReceivingMode()
    {
        foreach (['writing-mode:vertical-rl;overflow-inline:inherit', 'overflow-inline:var(--missing, inherit);writing-mode:vertical-rl', 'writing-mode:vertical-rl;overflow-inline:scroll'] as $index => $css) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>#host{overflow-x:scroll;overflow-y:hidden}#host::before{content:"X";display:inline-block;width:20px;height:20px;'.$css.'}</style><div id="host"></div>');
            $resolver = new StyleResolver();
            $resolver->resolve($document, 500, 500);
            $style = $resolver->getPseudoStyle($document->querySelector('#host'), 'before');
            $this->assertSame(['auto', 2 === $index ? 'scroll' : 'hidden'], [$style['overflow-x'] ?? 'visible', $style['overflow-y'] ?? 'visible']);
            $session = (new HtmlRenderer())->createSession($document, new RenderingContext(500, 500));
            $this->assertNotNull($session->render()->getScrollGeometry($document->querySelector('#host'), 'before'));
        }
    }
}
