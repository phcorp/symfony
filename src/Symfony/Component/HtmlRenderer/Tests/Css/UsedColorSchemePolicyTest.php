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

final class UsedColorSchemePolicyTest extends TestCase
{
    private const HTML =
        '<!doctype html><style>p{color:light-dark(red,blue)}</style><p id="normal">Normal</p>'
        .'<div style="color-scheme:light"><p id="mixed" style="color-scheme:light dark">Mixed</p></div>'
        .'<div style="color-scheme:dark"><p id="reset" style="color-scheme:normal">Normal reset</p>'
        .'<p id="initial" style="color-scheme:initial">Initial reset</p>'
        .'<p id="unset" style="color-scheme:unset">Unset</p></div>'
        .'<p id="dark" style="color-scheme:dark">Dark</p>'
        .'<p id="light" style="color-scheme:only light">Light</p>';

    #[DataProvider('colorCases')]
    public function testNormalAndResetSchemesDoNotOptIntoThePreferredDarkTheme(int $width, int $height, int $dpr, string $preference, string $id, string $expected)
    {
        $session = new HtmlRenderer()->createSession(self::HTML, new RenderingContext($width, $height, null, null, null, null, ['prefers-color-scheme' => $preference, 'resolution' => $dpr]));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $element = $document->getElementById($id);
        $result = $session->render();
        $this->assertSame($expected, $result->getComputedStyle($element)['color']);
        $this->assertSame($document, $result->getDocument());
        $this->assertSame($source, $document->saveHtml());
    }

    #[DataProvider('selectionCases')]
    public function testSelectionSystemColorsUseTheControlSchemeAtPaintTime(int $width, int $height, int $dpr, string $preference, string $scheme, bool $dark)
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><input id="field" value="Hi" style="color-scheme:'.$scheme.'">', new RenderingContext($width, $height, null, null, null, null, ['prefers-color-scheme' => $preference, 'resolution' => $dpr]));
        $field = $session->getDocument()->getElementById('field');
        $source = $session->getDocument()->saveHtml();
        $session->focus($field);
        $session->setTextSelection($field, 0, 2);
        $operations = $session->render()->getDisplayList()->getOperations();
        $texts = array_values(array_filter($operations, static fn (array $operation): bool => 'text' === $operation['type'] && 'Hi' === $operation['text']));
        $this->assertCount(1, $texts);
        $this->assertSame($dark ? '#ffffff' : '#000000', $texts[0]['color']);
        $background = $dark ? '#264f78' : '#b5d5ff';
        $this->assertCount(1, array_filter($operations, static fn (array $operation): bool => 'rectangle' === $operation['type'] && $background === $operation['color']));
        $this->assertSame($source, $session->getDocument()->saveHtml());
    }

    #[DataProvider('profiles')]
    public function testGradientFunctionsUseTheDefaultLightSchemeWithoutAnOptIn(int $width, int $height, int $dpr, string $preference)
    {
        $result = new HtmlRenderer()->render('<!doctype html><div style="width:32px;height:16px;background:linear-gradient(light-dark(red,blue),light-dark(red,blue))"></div>', new RenderingContext($width, $height, null, null, null, null, ['prefers-color-scheme' => $preference, 'resolution' => $dpr]));
        $gradients = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'gradient' === $operation['type']));
        $this->assertCount(1, $gradients);
        $this->assertSame([[1.0, 0.0, 0.0], 1.0], $gradients[0]['gradient']['stops'][0][0]);
        $this->assertSame([[1.0, 0.0, 0.0], 1.0], $gradients[0]['gradient']['stops'][1][0]);
    }

    #[DataProvider('profiles')]
    public function testGeneratedContentResolvesNormalColorsIndependentlyOfThePreference(int $width, int $height, int $dpr, string $preference)
    {
        $result = new HtmlRenderer()->render('<!doctype html><style>p::before{content:"§";color:light-dark(red,blue)}</style><p style="color-scheme:normal"></p>', new RenderingContext($width, $height, null, null, null, null, ['prefers-color-scheme' => $preference, 'resolution' => $dpr]));
        $texts = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type'] && '§' === $operation['text']));
        $this->assertCount(1, $texts);
        $this->assertSame('#ff0000', $texts[0]['color']);
    }

    #[DataProvider('profiles')]
    public function testAnInitialPseudoSchemeSurvivesIntoItsIndependentBackgroundBox(int $width, int $height, int $dpr, string $preference)
    {
        $result = new HtmlRenderer()->render('<!doctype html><style>p::before{content:"§";display:block;width:32px;height:16px;color-scheme:initial;background:linear-gradient(light-dark(red,blue),light-dark(red,blue))}</style><p style="color-scheme:dark"></p>', new RenderingContext($width, $height, null, null, null, null, ['prefers-color-scheme' => $preference, 'resolution' => $dpr]));
        $gradients = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'gradient' === $operation['type']));
        $this->assertCount(1, $gradients);
        $this->assertSame([[1.0, 0.0, 0.0], 1.0], $gradients[0]['gradient']['stops'][0][0]);
        $this->assertSame([[1.0, 0.0, 0.0], 1.0], $gradients[0]['gradient']['stops'][1][0]);
    }

    public static function profiles(): iterable
    {
        foreach (['light', 'dark'] as $preference) {
            foreach ([[390, 844], [768, 1024], [1440, 900]] as [$width, $height]) {
                foreach ([1, 2] as $dpr) {
                    yield $preference.' '.$width.'x'.$height.'@'.$dpr => [$width, $height, $dpr, $preference];
                }
            }
        }
    }

    public static function colorCases(): iterable
    {
        foreach (self::profiles() as $name => [$width, $height, $dpr, $preference]) {
            foreach (['normal', 'mixed', 'reset', 'initial', 'unset', 'dark', 'light'] as $id) {
                $blue = \in_array($id, ['unset', 'dark'], true) || 'mixed' === $id && 'dark' === $preference;
                yield $name.' '.$id => [$width, $height, $dpr, $preference, $id, $blue ? '#0000ff' : '#ff0000'];
            }
        }
    }

    public static function selectionCases(): iterable
    {
        foreach (self::profiles() as $name => [$width, $height, $dpr, $preference]) {
            foreach (['normal', 'initial', 'dark', 'light dark'] as $scheme) {
                yield $name.' '.$scheme => [$width, $height, $dpr, $preference, $scheme, 'dark' === $scheme || 'light dark' === $scheme && 'dark' === $preference];
            }
        }
    }
}
