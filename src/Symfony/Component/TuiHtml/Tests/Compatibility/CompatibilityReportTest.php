<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Compatibility;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Widget\TextWidget;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Html\HtmlView;

final class CompatibilityReportTest extends TestCase
{
    private const MATRIX = __DIR__.'/../../Resources/compatibility.json';

    public function testHistoricalFeatureInventoryRemainsByteIdentical()
    {
        $this->assertFileExists(self::MATRIX);
        $this->assertSame('62d9fdc88b59300b4f2fafb229bc6cbf5f93df9d3aa613861d54b836523640d8', hash_file('sha256', self::MATRIX));
        $features = self::features();
        $this->assertCount(973, $features);
        $keys = array_keys($features);
        $sorted = $keys;
        sort($sorted);
        $this->assertSame($sorted, $keys);
    }

    public function testHistoricalSummaryMatchesTheRecordedInventory()
    {
        $file = __DIR__.'/../../COMPATIBILITY.md';
        $marker = "<!-- Historical summary of Resources/compatibility.json -->\n";
        $contents = file_get_contents($file);
        $this->assertStringContainsString($marker, $contents);
        $expected = substr($contents, 0, strpos($contents, $marker) + \strlen($marker))."\n".self::summary(self::features());
        $this->assertSame($expected, $contents);
    }

    public function testHistoricalFeaturesKeepTheirRecordedLevelsAndNotes()
    {
        $features = self::features();
        $levels = ['supported', 'partial', 'ignored', 'unsupported'];
        $this->assertSame(['supported', 'partial', 'ignored', 'unsupported'], $levels);
        foreach ($features as $key => $feature) {
            $this->assertIsString($key);
            $this->assertContains($feature['level'], $levels);
            $this->assertSame(isset($feature['note']) ? ['level', 'note'] : ['level'], array_keys($feature));
            if (isset($feature['note'])) {
                $this->assertIsString($feature['note']);
            }
        }
        $this->assertSame('supported', $features['css.properties.color']['level']);
        $this->assertSame('partial', $features['css.properties.will-change']['level']);
        $this->assertSame('ignored', $features['css.properties.user-select']['level']);
        $this->assertArrayNotHasKey('css.properties.not-a-property', $features);
        $this->assertArrayNotHasKey('html.elements.not-an-element', $features);
    }

    public function testApplicationRegistrationRendersTheActualNativeWidget()
    {
        $view = new HtmlBuilder()->build('<app-tree id="native">HTML fallback</app-tree>');
        $element = $view->getById('native');
        $widget = new TextWidget('NATIVE TREE');
        $view->getNativeContentRegistry()->register($element, $widget);
        $this->assertSame($widget, $view->getNativeContentRegistry()->getWidget($element));
        $this->assertStringContainsString('NATIVE TREE', self::text($view));
        $this->assertStringNotContainsString('HTML fallback', self::text($view));
        $this->assertSame($element, $view->getById('native'));
    }

    public function testReplacingANativeRegistrationChangesItsActualPaint()
    {
        $view = new HtmlBuilder()->build('<app-tree id="native">HTML fallback</app-tree>');
        $element = $view->getById('native');
        $first = new TextWidget('FIRST TREE');
        $second = new TextWidget('SECOND TREE');
        $view->getNativeContentRegistry()->register($element, $first);
        $this->assertStringContainsString('FIRST TREE', self::text($view));
        $view->getNativeContentRegistry()->register($element, $second);
        $this->assertSame($second, $view->getNativeContentRegistry()->getWidget($element));
        $this->assertStringContainsString('SECOND TREE', self::text($view));
        $this->assertStringNotContainsString('FIRST TREE', self::text($view));
    }

    public function testUnregisteringNativeContentRestoresHtmlAndReleasesTheWidget()
    {
        $view = new HtmlBuilder()->build('<app-tree id="native">HTML fallback</app-tree>');
        $element = $view->getById('native');
        $widget = new TextWidget('NATIVE TREE');
        $reference = \WeakReference::create($widget);
        $view->getNativeContentRegistry()->register($element, $widget);
        $this->assertStringContainsString('NATIVE TREE', self::text($view));
        $view->getNativeContentRegistry()->unregister($element);
        unset($widget);
        $this->assertNull($view->getNativeContentRegistry()->getWidget($element));
        $this->assertStringContainsString('HTML fallback', self::text($view));
        $this->assertStringNotContainsString('NATIVE TREE', self::text($view));
        $this->assertSame($element, $view->getById('native'));
        gc_collect_cycles();
        $this->assertNull($reference->get());
    }

    private static function features(): array
    {
        return json_decode(file_get_contents(self::MATRIX), true, 512, \JSON_THROW_ON_ERROR);
    }

    private static function text(HtmlView $view): string
    {
        return AnsiUtils::stripAnsiCodes(implode("\n", $view->getRoot()->render(new RenderContext(40, 8))));
    }

    private static function summary(array $features): string
    {
        $kinds = [
            'html.elements' => 'HTML elements',
            'html.global_attributes' => 'HTML global attributes',
            'css.properties' => 'CSS properties',
            'css.types' => 'CSS values and functions',
            'css.selectors' => 'CSS selectors',
            'css.at-rules' => 'CSS at-rules',
            'mathml.elements' => 'MathML elements',
        ];
        $counts = [];
        foreach ($features as $key => $support) {
            $kind = implode('.', \array_slice(explode('.', $key), 0, 2));
            $counts[$kinds[$kind] ?? 'Other'][$support['level']] = ($counts[$kinds[$kind] ?? 'Other'][$support['level']] ?? 0) + 1;
        }
        $markdown = "| | supported | partial | ignored |\n|---|---|---|---|\n";
        foreach ([...array_values($kinds), 'Other'] as $kind) {
            if (isset($counts[$kind])) {
                $markdown .= \sprintf("| %s | %d | %d | %d |\n", $kind, $counts[$kind]['supported'] ?? 0, $counts[$kind]['partial'] ?? 0, $counts[$kind]['ignored'] ?? 0);
            }
        }

        return $markdown;
    }
}
