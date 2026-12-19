<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Widget;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Html\HtmlView;
use Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class FieldSizingProfilesTest extends TestCase
{
    #[DataProvider('provideProfiles')]
    public function testFixedPreferencesRetainTheirExistingProfileAndMetricIdentity(string $profile, float $expected)
    {
        $metrics = str_contains($profile, 'metrics') ? new TerminalLayoutMetrics() : null;
        $ua = str_starts_with($profile, 'custom') ? 'input{border:0;padding:0}' : null;
        $context = 'default' === $profile ? null : new RenderingContext(640, 384, null, null, $metrics, new FontStyle('monospace', 16, 16), [], $ua);
        $view = (new HtmlBuilder($context))->build('<input value="Ada">');
        self::assertSame($expected, $this->width($view));
        if (null !== $metrics) {
            self::assertSame($metrics, $view->getSession()->getContext()->layoutMetrics);
        }
    }

    public function testPolicySwitchesPreservePrincipalAndOtherHostRoles()
    {
        $metrics = new TerminalLayoutMetrics();
        $view = (new HtmlBuilder(new RenderingContext(640, 384, null, null, $metrics, new FontStyle('monospace', 16, 16))))->build('<input value="Ada">');
        $session = $view->getSession();
        $input = $session->getDocument()->querySelector('input');
        $session->setUserAgentStyle($input, ['width' => '12ch', 'color' => 'red']);
        $session->setUserAgentStyle($input, ['content' => '"X"'], 'before');
        self::assertSame(96.0, $this->width($view));
        self::assertSame('red', $session->render()->getComputedStyle($input)['color']);
        $session->setUserAgentStyle($input, ['color' => 'red']);
        self::assertSame(184.0, $this->width($view));
        $this->profile($view, 'input{border:0;padding:0}');
        self::assertSame(160.0, $this->width($view));
        self::assertSame('red', $session->render()->getComputedStyle($input)['color']);
        self::assertSame($metrics, $session->getContext()->layoutMetrics);
        $texts = array_column(array_filter($session->render()->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']), 'text');
        self::assertContains('X', $texts);
        $this->profile($view, null);
        self::assertSame(184.0, $this->width($view));
        self::assertSame($metrics, $session->getContext()->layoutMetrics);
    }

    public function testSharedCallerMetricsHaveNoCrossDocumentProfileState()
    {
        $metrics = new TerminalLayoutMetrics();
        $default = (new HtmlBuilder(new RenderingContext(640, 384, null, null, $metrics)))->build('<input value="Ada">');
        $custom = (new HtmlBuilder(new RenderingContext(640, 384, null, null, $metrics, null, [], 'input{border:0;padding:0}')))->build('<input value="Ada">');
        self::assertSame(184.0, $this->width($default));
        self::assertSame(160.0, $this->width($custom));
        self::assertSame(184.0, $this->width($default));
        self::assertSame($metrics, $default->getSession()->getContext()->layoutMetrics);
        self::assertSame($metrics, $custom->getSession()->getContext()->layoutMetrics);
    }

    #[DataProvider('provideOrdinaryTypes')]
    public function testOrdinaryControlBoundsDoNotChange(string $type, float $expected)
    {
        $view = (new HtmlBuilder())->build('<input type="'.$type.'" value="'.('color' === $type ? '#123456' : '3').'">');
        self::assertSame($expected, $this->width($view));
    }

    #[DataProvider('provideOpaqueWidths')]
    public function testExplicitNativeReplacementKeepsItsWidthPolicy(string $css, float $expected)
    {
        $view = (new HtmlBuilder())->build('<input id="slot" style="'.$css.'">');
        $slot = $view->getById('slot');
        $native = new \Symfony\Component\Tui\Widget\TextWidget('Native');
        $view->getNativeContentRegistry()->register($slot, $native);
        self::assertSame($expected, $this->width($view));
        self::assertSame($slot, $view->getById('slot'));
        self::assertSame('Native', $native->getText());
    }

    public static function provideOpaqueWidths(): iterable
    {
        yield 'default preference' => ['', 184.0];
        yield 'explicit auto' => ['width:auto', 56.0];
        yield 'explicit width' => ['width:12ch', 96.0];
        yield 'content intrinsic' => ['field-sizing:content', 56.0];
    }

    public static function provideProfiles(): iterable
    {
        yield 'default' => ['default', 184.0];
        yield 'supplied context' => ['provided-null', 184.0];
        yield 'supplied metrics' => ['provided-metrics', 184.0];
        yield 'custom UA' => ['custom-UA', 160.0];
        yield 'custom UA metrics' => ['custom-UA-metrics', 160.0];
    }

    public static function provideOrdinaryTypes(): iterable
    {
        foreach (['text', 'search', 'email', 'password', 'number', 'date', 'file'] as $type) {
            yield $type => [$type, 184.0];
        }
        yield 'color' => ['color', 88.0];
        yield 'range' => ['range', 160.0];
        yield 'button' => ['button', 40.0];
        yield 'checkbox' => ['checkbox', 24.0];
        yield 'radio' => ['radio', 24.0];
    }

    private function width(HtmlView $view): float
    {
        $view->getRoot()->setMediaContext(new MediaContext(80, 24));
        $view->getRoot()->render(new RenderContext(80, 24));
        $session = $view->getSession();

        return $session->render()->getBounds($session->getDocument()->querySelector('input'))[0]->width;
    }

    private function profile(HtmlView $view, ?string $stylesheet): void
    {
        $session = $view->getSession();
        $c = $session->getContext();
        $session->setContext(new RenderingContext($c->width, $c->height, $c->textMeasurer, $c->resourceLoader, $c->layoutMetrics, $c->defaultFont, $c->mediaFeatures, $stylesheet, $c->colors, $c->hyphenator, $c->replacedContentResolver, $c->colorLookup, $c->allowUnitlessLengths, $c->stableMeasurements));
    }
}
