<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\BrowserReference;

use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class ChromeFixture
{
    public static function compare(array $case, string $directory): array
    {
        $reference = json_decode(file_get_contents($directory.'/'.$case['reference']), true, 512, \JSON_THROW_ON_ERROR);
        $html = file_get_contents($directory.'/'.$case['fixture'].'.html');
        if (str_contains($html, '/* BOOTSTRAP_CSS */')) {
            $html = str_replace('/* BOOTSTRAP_CSS */', file_get_contents($directory.'/bootstrap/bootstrap.css'), $html);
        }
        if (hash('sha256', $html) !== $reference['sourceSha256']) {
            throw new \LogicException('The fixture source differs from its Chrome reference.');
        }
        if (hash_file('sha256', $directory.'/'.$case['screenshot']) !== $reference['screenshotSha256']) {
            throw new \LogicException('The Chrome screenshot witness changed.');
        }
        $profile = $reference['profile'];
        if ($reference['screenshotSize'] !== [$profile['width'] * $profile['dpr'], $profile['height'] * $profile['dpr']]) {
            throw new \LogicException('The screenshot does not match the recorded device-pixel size.');
        }
        if ($reference['viewport'] !== [$profile['width'], $profile['height']] || $reference['clientWidth'] !== $profile['width'] || $reference['devicePixelRatio'] !== $profile['dpr']) {
            throw new \LogicException('The recorded browser viewport is not the requested CSS profile.');
        }
        $default = $reference['deviceDefaultFont'];
        $defaultFont = new FontStyle($default['family'], $default['size'], $default['normalLineHeight'], $default['weight'], $default['direction'], $default['style']);
        $context = new RenderingContext($profile['width'], $profile['height'], new RecordedTextMeasurer($reference['metrics'], $reference['normalMetrics']), null, null, $defaultFont, ['prefers-color-scheme' => 'light', 'prefers-reduced-motion' => 'reduce', 'resolution' => $profile['dpr']]);
        $result = (new HtmlRenderer())->render($html, $context);
        $differences = [];
        foreach ($reference['elements'] as $id => $expected) {
            $node = $result->getDocument()->getElementById($id);
            if (null === $node) {
                $differences[] = ['element' => $id, 'kind' => 'missing-element'];
                continue;
            }
            $rectangles = $result->getBounds($node);
            if (!$rectangles) {
                $differences[] = ['element' => $id, 'kind' => 'missing-bounds'];
                continue;
            }
            $left = min(\array_map(static fn ($rect) => $rect->x, $rectangles));
            $top = min(\array_map(static fn ($rect) => $rect->y, $rectangles));
            $right = max(\array_map(static fn ($rect) => $rect->x + $rect->width, $rectangles));
            $bottom = max(\array_map(static fn ($rect) => $rect->y + $rect->height, $rectangles));
            $actual = [$left, $top, $right - $left, $bottom - $top];
            foreach ($actual as $index => $value) {
                if (abs($value - $expected['bounds'][$index]) > .02) {
                    $differences[] = ['element' => $id, 'kind' => 'bounds', 'expected' => $expected['bounds'], 'actual' => $actual];
                    break;
                }
            }
            $style = $result->getComputedStyle($node);
            foreach (['font-family', 'font-size', 'font-weight', 'font-style', 'line-height'] as $property) {
                $actualValue = $style[$property] ?? null;
                $expectedValue = $expected['style'][$property];
                if ('font-family' === $property) {
                    $actualValue = strtolower(str_replace(['"', "'"], '', $actualValue ?? ''));
                    $expectedValue = strtolower(str_replace(['"', "'"], '', $expectedValue));
                }
                if ('line-height' === $property && 'normal' === $expectedValue && strtolower(str_replace(['"', "'"], '', $expected['style']['font-family'])) === strtolower(str_replace(['"', "'"], '', $default['family'])) && (float) $expected['style']['font-size'] === (float) $default['size']) {
                    $expectedValue = $default['normalLineHeight'].'px';
                }
                if (\in_array($property, ['font-size', 'line-height'], true) && \is_string($actualValue) && str_ends_with($actualValue, 'px') && str_ends_with($expectedValue, 'px')) {
                    $actualValue = (float) $actualValue;
                    $expectedValue = (float) $expectedValue;
                }
                if ($actualValue !== $expectedValue) {
                    $differences[] = ['element' => $id, 'kind' => 'computed-'.$property, 'expected' => $expectedValue, 'actual' => $actualValue];
                }
            }
        }
        foreach ($reference['probes'] as $probe) {
            try {
                $actual = SolidPaintSampler::sample($result->getDisplayList(), ...($probe['pixelCenter'] ?? $probe['point']));
            } catch (\LogicException $error) {
                $differences[] = ['element' => $probe['element'], 'kind' => 'unsupported-paint', 'message' => $error->getMessage()];
                continue;
            }
            if (!PixelComparison::matches($actual, $probe)) {
                $differences[] = ['element' => $probe['element'], 'kind' => 'paint', 'point' => $probe['point'], 'expected' => $probe['rgba'], 'actual' => $actual];
            }
        }

        return ['differences' => $differences, 'operations' => $result->getDisplayList()->getOperations()];
    }
}
