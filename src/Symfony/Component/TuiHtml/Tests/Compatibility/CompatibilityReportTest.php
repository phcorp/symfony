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
use Symfony\Component\HtmlRenderer\Compatibility\SupportLevel;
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
        self::assertFileExists(self::MATRIX);
        self::assertSame('62d9fdc88b59300b4f2fafb229bc6cbf5f93df9d3aa613861d54b836523640d8', hash_file('sha256', self::MATRIX));
        $features = self::features();
        self::assertCount(973, $features);
        $keys = array_keys($features);
        $sorted = $keys;
        sort($sorted);
        self::assertSame($sorted, $keys);
    }

    public function testHistoricalSummaryMatchesTheRecordedInventory()
    {
        $file = __DIR__.'/../../COMPATIBILITY.md';
        $marker = "<!-- Historical summary of Resources/compatibility.json -->\n";
        $contents = file_get_contents($file);
        self::assertStringContainsString($marker, $contents);
        $expected = substr($contents, 0, strpos($contents, $marker) + \strlen($marker))."\n".self::summary(self::features());
        self::assertSame($expected, $contents);
    }

    public function testHistoricalFeaturesKeepTheirRecordedLevelsAndNotes()
    {
        $features = self::features();
        $levels = array_map(static fn (SupportLevel $level) => $level->value, SupportLevel::cases());
        self::assertSame(['supported', 'partial', 'ignored', 'unsupported'], $levels);
        foreach ($features as $key => $feature) {
            self::assertIsString($key);
            self::assertContains($feature['level'], $levels);
            self::assertSame(isset($feature['note']) ? ['level', 'note'] : ['level'], array_keys($feature));
            if (isset($feature['note'])) {
                self::assertIsString($feature['note']);
            }
        }
        self::assertSame('supported', $features['css.properties.color']['level']);
        self::assertSame('partial', $features['css.properties.will-change']['level']);
        self::assertSame('ignored', $features['css.properties.user-select']['level']);
        self::assertArrayNotHasKey('css.properties.not-a-property', $features);
        self::assertArrayNotHasKey('html.elements.not-an-element', $features);
    }

    public function testApplicationRegistrationRendersTheActualNativeWidget()
    {
        $view = new HtmlBuilder()->build('<app-tree id="native">HTML fallback</app-tree>');
        $element = $view->getById('native');
        $widget = new TextWidget('NATIVE TREE');
        $view->getNativeContentRegistry()->register($element, $widget);
        self::assertSame($widget, $view->getNativeContentRegistry()->getWidget($element));
        self::assertStringContainsString('NATIVE TREE', self::text($view));
        self::assertStringNotContainsString('HTML fallback', self::text($view));
        self::assertSame($element, $view->getById('native'));
    }

    public function testReplacingANativeRegistrationChangesItsActualPaint()
    {
        $view = new HtmlBuilder()->build('<app-tree id="native">HTML fallback</app-tree>');
        $element = $view->getById('native');
        $first = new TextWidget('FIRST TREE');
        $second = new TextWidget('SECOND TREE');
        $view->getNativeContentRegistry()->register($element, $first);
        self::assertStringContainsString('FIRST TREE', self::text($view));
        $view->getNativeContentRegistry()->register($element, $second);
        self::assertSame($second, $view->getNativeContentRegistry()->getWidget($element));
        self::assertStringContainsString('SECOND TREE', self::text($view));
        self::assertStringNotContainsString('FIRST TREE', self::text($view));
    }

    public function testUnregisteringNativeContentRestoresHtmlAndReleasesTheWidget()
    {
        $view = new HtmlBuilder()->build('<app-tree id="native">HTML fallback</app-tree>');
        $element = $view->getById('native');
        $widget = new TextWidget('NATIVE TREE');
        $reference = \WeakReference::create($widget);
        $view->getNativeContentRegistry()->register($element, $widget);
        self::assertStringContainsString('NATIVE TREE', self::text($view));
        $view->getNativeContentRegistry()->unregister($element);
        unset($widget);
        self::assertNull($view->getNativeContentRegistry()->getWidget($element));
        self::assertStringContainsString('HTML fallback', self::text($view));
        self::assertStringNotContainsString('NATIVE TREE', self::text($view));
        self::assertSame($element, $view->getById('native'));
        gc_collect_cycles();
        self::assertNull($reference->get());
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
