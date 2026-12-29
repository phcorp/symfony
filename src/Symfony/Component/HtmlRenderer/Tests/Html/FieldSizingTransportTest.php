<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Html;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Animation\Timeline;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class FieldSizingTransportTest extends TestCase
{
    public function testHostPreferenceIsImplicitAndLeavesPrincipalDeclarationsAlone()
    {
        $session = $this->session('');
        $input = $session->getDocument()->querySelector('input');
        $session->setUserAgentStyle($input, ['width' => '12ch', 'color' => 'red']);
        $session->setUserAgentStyle($input, ['-renderer-control-preferred-width' => '23ch'], 'control-size');
        $this->assertSame(96.0, $session->render()->getBounds($input)[0]->width);
        $this->assertSame('red', $session->render()->getComputedStyle($input)['color']);
        $session->setUserAgentStyle($input, ['color' => 'red']);
        $this->assertSame(184.0, $session->render()->getBounds($input)[0]->width);
        $session->setUserAgentStyle($input, [], 'control-size');
        $this->assertSame(160.0, $session->render()->getBounds($input)[0]->width);
        $this->assertSame('red', $session->render()->getComputedStyle($input)['color']);
    }

    public function testAHostPreferenceDoesNotMakeContentSizingFixed()
    {
        $session = $this->session('input{field-sizing:content}');
        $input = $session->getDocument()->querySelector('input');
        $session->setUserAgentStyle($input, ['-renderer-control-preferred-width' => '23ch'], 'control-size');
        $this->assertSame(24.0, $session->render()->getBounds($input)[0]->width);
        $this->assertArrayNotHasKey('-renderer-control-preferred-width', $session->render()->getComputedStyle($input));
    }

    #[DataProvider('provideSpoofs')]
    public function testAuthoredValuesCannotForgeTheHostPreference(string $css, string $attributes)
    {
        $session = $this->session($css, $attributes);
        $input = $session->getDocument()->querySelector('input');
        $this->assertSame(160.0, $session->render()->getBounds($input)[0]->width);
        $this->assertArrayNotHasKey('-renderer-control-preferred-width', $session->render()->getComputedStyle($input));
    }

    public function testOnlyTheReservedTransportKeyIsFiltered()
    {
        $session = $this->session('input{-renderer-control-preferred-width:100ch;-renderer-unrelated:kept;--renderer-control-preferred-width:200ch}');
        $style = $session->render()->getComputedStyle($session->getDocument()->querySelector('input'));
        $this->assertArrayNotHasKey('-renderer-control-preferred-width', $style);
        $this->assertSame('kept', $style['-renderer-unrelated']);
        $this->assertSame('200ch', $style['--renderer-control-preferred-width']);
    }

    public function testTransportDoesNotGeneratePseudoStyleOrTimelineMembership()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><input>');
        $input = $document->querySelector('input');
        $timeline = new Timeline();
        $resolver = new StyleResolver();
        $styles = $resolver->resolve($document, 640, 384, [[$input, ['user-agent-styles' => ['control-size' => ['-renderer-control-preferred-width' => '23ch']]]]], $timeline, 0);
        $elements = (new \ReflectionProperty($timeline, 'elements'))->getValue($timeline);
        $this->assertArrayNotHasKey('control-size', $elements[$input]['roles'] ?? []);
        $this->assertSame([], $resolver->getPseudoStyle($input, 'control-size'));
        $this->assertArrayNotHasKey('-renderer-control-preferred-width', $styles[$input]);
        $this->assertSame([], $timeline->getAppliedProperties($input, 'control-size'));
    }

    public static function provideSpoofs(): iterable
    {
        yield 'stylesheet' => ['input{-renderer-control-preferred-width:100ch}', ''];
        yield 'inline' => ['', 'style="-renderer-control-preferred-width:100ch"'];
        yield 'custom property' => ['input{--renderer-control-preferred-width:100ch}', ''];
    }

    private function session(string $css, string $attributes = ''): \Symfony\Component\HtmlRenderer\RenderSession
    {
        return (new HtmlRenderer())->createSession('<style>input{border:0;padding:0}'.$css.'</style><input value="Ada" '.$attributes.'>', new RenderingContext(640, 384, null, null, null, new FontStyle('monospace', 16, 16), [], ''));
    }
}
