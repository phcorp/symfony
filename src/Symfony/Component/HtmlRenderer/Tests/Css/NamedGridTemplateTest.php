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
use Symfony\Component\HtmlRenderer\Css\CssParser;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class NamedGridTemplateTest extends TestCase
{
    public function testNamedAreaShorthandUsesExistingGridPlacement()
    {
        $session = new HtmlRenderer()->createSession(
            '<!doctype html><main style="display:grid;width:320px;grid-template:&quot;head head&quot; 1px '
            .'[main-start other] &quot;nav main&quot; auto / 96px 1fr"><div id="head" style="grid-area:head">'
            .'</div><div id="nav" style="grid-area:nav;height:10px"></div><div id="main" style="grid-area:main">'
            .'</div></main>',
            new RenderingContext(400, 200, null, null, null, null, [], ''),
        );
        $result = $session->render();
        foreach (['head' => [0.0, 0.0, 320.0, 1.0], 'nav' => [0.0, 1.0, 96.0, 10.0], 'main' => [96.0, 1.0, 224.0, 10.0]] as $id => $expected) {
            $bounds = $result->getBounds($session->getDocument()->getElementById($id))[0];
            $this->assertSame($expected, [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
        }
    }

    #[DataProvider('provideTemplates')]
    public function testAreaGrammarPreservesItsTrackAndResetSemantics(string $css, string $rows, string $columns, string $areas)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><main style="display:grid;'.htmlspecialchars($css, \ENT_QUOTES).'"></main>');
        $result = new HtmlRenderer()->render($document, new RenderingContext(400, 200, null, null, null, null, [], ''));
        $style = $result->getComputedStyle($document->querySelector('main'));
        $this->assertSame($rows, $style['grid-template-rows'] ?? 'none');
        $this->assertSame($columns, $style['grid-template-columns'] ?? 'none');
        $this->assertSame($areas, $style['grid-template-areas'] ?? 'none');
    }

    public static function provideTemplates(): iterable
    {
        yield ['grid-template:"a a" "b c" / 96px 1fr', 'auto auto', '96px 1fr', '"a a" "b c"'];
        yield ['grid-template:[start] "a a" [middle other] "b c" 10px [end] / 96px 1fr', '[start] auto [middle other] 10px [end]', '96px 1fr', '"a a" "b c"'];
        yield ['--template:"a a" 1px "b c" 10px / 96px 1fr;grid-template:var(--template)', '1px 10px', '96px 1fr', '"a a" "b c"'];
        yield ['grid-template-areas:"A A";grid-template:2px / 1fr', '2px', '1fr', 'none'];
        yield ['grid-template:"a a" 1px / 96px 1fr;grid-template:2px / 1fr', '2px', '1fr', 'none'];
        yield ['grid-template:"a a" 1px / 96px 1fr;grid-template:none', 'none', 'none', 'none'];
        yield ['grid-template:"a a" 1px / 96px 1fr;grid-template:initial', 'none', 'none', 'none'];
        yield ['grid-template:"A A" 1px / 96px 1fr;grid-template:"a A" "a a" / 1fr 1fr', '1px', '96px 1fr', '"A A"'];
    }

    #[DataProvider('provideEmptyPlacements')]
    public function testPlacementShorthandsWithAnEmptyPartAreInvalid(string $placement)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><main style="display:grid"><p style="grid-row:2;grid-column:3;'.$placement.'"></p></main>');
        $style = new HtmlRenderer()->render($document, new RenderingContext(400, 200, null, null, null, null, [], ''))->getComputedStyle($document->querySelector('p'));
        $this->assertSame(['2', '3'], [$style['grid-row-start'], $style['grid-column-start']]);
    }

    public static function provideEmptyPlacements(): iterable
    {
        yield ['grid-area: '];
        yield ['grid-area:/'];
        yield ['grid-area:a /'];
        yield ['grid-row:/ 3;grid-column:4 /'];
    }

    public function testExplicitInheritanceIncludesTheAreaMap()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><main style="display:grid;grid-template:&quot;a&quot; 10px / 1fr"><section style="display:grid;grid-template:inherit"></section></main>', new RenderingContext(400, 200, null, null, null, null, [], ''));
        $style = $session->render()->getComputedStyle($session->getDocument()->querySelector('section'));
        $this->assertSame('10px', $style['grid-template-rows']);
        $this->assertSame('1fr', $style['grid-template-columns']);
        $this->assertSame('"a"', $style['grid-template-areas']);
    }

    public function testSupportsValidatesQuotedAreasWithoutChangingTheirCase()
    {
        foreach ([['"a a" 1px "b c" auto / 96px 1fr', true], ['"a A" "a a" / 1fr 1fr', false], ['"a a" "a b" / 1fr 1fr', false], ['"a" repeat(1, 10px) / 1fr', false], ['"a" / repeat(1, 1fr)', false], ['"a" / none', false], ['"a" / subgrid', false], ['"a" 1px /', false]] as [$value, $expected]) {
            $this->assertSame($expected, new CssParser()->supports('(grid-template:'.$value.')'));
        }
        $this->assertFalse(new CssParser()->supports('(grid-template:"a" 1 / 1fr)'));
        $this->assertTrue(new CssParser(null, null, false, true)->supports('(grid-template:"a" 1 / 1fr)'));
        $this->assertFalse(new CssParser()->supports('(grid-template:"a" min(10px, 20) / 1fr)'));
        $this->assertTrue(new CssParser(null, null, false, true)->supports('(grid-template:"a" min(10px, 20) / 1fr)'));
    }
}
