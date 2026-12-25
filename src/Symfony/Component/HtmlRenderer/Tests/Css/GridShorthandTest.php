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

final class GridShorthandTest extends TestCase
{
    #[DataProvider('provideGrids')]
    public function testGridShorthandUsesTheExistingTemplateAndAutomaticTrackGrammar(string $css, array $expected)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div style="display:grid;'.htmlspecialchars($css, \ENT_QUOTES).'"></div>');
        $result = new HtmlRenderer()->render($document, new RenderingContext(400, 200, null, null, null, null, [], '', [], null, null, null, true));
        $style = $result->getComputedStyle($document->querySelector('div'));
        foreach ($expected as $name => $value) {
            $this->assertSame($value, $style[$name] ?? null);
        }
    }

    public static function provideGrids(): iterable
    {
        $row = ['grid-template-rows' => 'none', 'grid-template-columns' => '80px 80px', 'grid-template-areas' => 'none', 'grid-auto-flow' => 'row dense', 'grid-auto-rows' => '2px', 'grid-auto-columns' => 'auto'];
        yield ['grid:auto-flow dense 2px / 80px 80px', $row];
        yield ['grid:1px auto / auto-flow dense 80px', ['grid-template-rows' => '1px auto', 'grid-template-columns' => 'none', 'grid-template-areas' => 'none', 'grid-auto-flow' => 'column dense', 'grid-auto-rows' => 'auto', 'grid-auto-columns' => '80px']];
        yield ['grid:auto-flow 2px 3px / 80px', ['grid-auto-rows' => '2px 3px', 'grid-template-columns' => '80px']];
        yield ['grid:auto-flow / 80px 80px', ['grid-auto-flow' => 'row', 'grid-auto-rows' => 'auto', 'grid-template-columns' => '80px 80px']];
        yield ['grid:1px auto / dense auto-flow 80px', ['grid-auto-flow' => 'column dense', 'grid-auto-columns' => '80px']];
        yield ['grid:3 auto / repeat(3, 1fr)', ['grid-template-rows' => '3 auto', 'grid-template-columns' => 'repeat(3, 1fr)', 'grid-template-areas' => 'none', 'grid-auto-flow' => 'row', 'grid-auto-rows' => 'auto', 'grid-auto-columns' => 'auto']];
        yield ['grid:"A b" / 80px 80px', ['grid-template-rows' => 'auto', 'grid-template-columns' => '80px 80px', 'grid-template-areas' => '"A b"', 'grid-auto-flow' => 'row']];
        yield ['--layout:auto-flow dense 2px / 80px 80px;grid:var(--layout)', $row];
        yield ['grid-auto-flow:column dense;grid-auto-rows:3px;grid-auto-columns:4px;grid-template-areas:"A A";gap:6px;grid:none', ['grid-template-rows' => 'none', 'grid-template-columns' => 'none', 'grid-template-areas' => 'none', 'grid-auto-flow' => 'row', 'grid-auto-rows' => 'auto', 'grid-auto-columns' => 'auto', 'row-gap' => '6px', 'column-gap' => '6px']];
        yield ['grid-auto-rows:7px!important;grid:auto-flow dense 2px / 80px 80px', ['grid-auto-rows' => '7px', 'grid-auto-flow' => 'row dense']];
        foreach (['auto', 'nope', 'auto-flow auto-flow 2px / 80px', 'auto-flow / auto-flow', 'auto-flow repeat(2, 2px) / 80px'] as $invalid) {
            yield ['grid:auto-flow dense 2px / 80px 80px;grid:'.$invalid, $row];
        }
    }

    public function testRowAutoFlowPlacesTheOriginalItems()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><main style="display:grid;width:320px;height:20px;grid:auto-flow dense 2px / 80px 80px"><i id="a"></i><i id="b"></i><i id="c"></i><i id="d"></i></main>', new RenderingContext(400, 200, null, null, null, null, [], ''));
        $result = $session->render();
        foreach (['a' => [0.0, 0.0, 80.0, 2.0], 'b' => [80.0, 0.0, 80.0, 2.0], 'c' => [0.0, 2.0, 80.0, 2.0], 'd' => [80.0, 2.0, 80.0, 2.0]] as $id => $expected) {
            $bounds = $result->getBounds($session->getDocument()->getElementById($id))[0];
            $this->assertSame($expected, [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
        }
    }

    public function testExplicitGridInheritanceIncludesAllSixComponents()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><main style="display:grid;grid:auto-flow dense 2px / 80px 80px"><section style="display:grid;grid:inherit"></section></main>', new RenderingContext(400, 200, null, null, null, null, [], ''));
        $result = $session->render();
        $parent = $result->getComputedStyle($session->getDocument()->querySelector('main'));
        $child = $result->getComputedStyle($session->getDocument()->querySelector('section'));
        foreach (['grid-template-rows', 'grid-template-columns', 'grid-template-areas', 'grid-auto-flow', 'grid-auto-rows', 'grid-auto-columns'] as $name) {
            $this->assertSame($parent[$name], $child[$name]);
        }
    }
}
