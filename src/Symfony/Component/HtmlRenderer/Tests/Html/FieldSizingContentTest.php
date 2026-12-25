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
use Symfony\Component\HtmlRenderer\Event\KeyboardEvent;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class FieldSizingContentTest extends TestCase
{
    public function testContentPreferenceFollowsTheLiveValue()
    {
        $session = $this->session('field-sizing:content');
        $input = $session->getDocument()->querySelector('input');
        $this->assertSame(24.0, $session->render()->getBounds($input)[0]->width);
        $session->focus($input);
        $session->handleKey(new KeyboardEvent('End'));
        $session->handleKey(new KeyboardEvent('!', '!'));
        $session->handleKey(new KeyboardEvent('!', '!'));
        $this->assertSame('Ada!!', $session->getValue($input));
        $this->assertSame(40.0, $session->render()->getBounds($input)[0]->width);
        $this->assertSame('Ada', $input->getAttribute('value'));
    }

    public function testAnAuthoredWidthStillWins()
    {
        $session = $this->session('field-sizing:content;width:12ch');
        $this->assertSame(96.0, $session->render()->getBounds($session->getDocument()->querySelector('input'))[0]->width);
    }

    public function testContentPreferenceIsBoundedByAuthoredMinAndMax()
    {
        $session = $this->session('field-sizing:content;min-width:64px;max-width:80px');
        $input = $session->getDocument()->querySelector('input');
        $this->assertSame(64.0, $session->render()->getBounds($input)[0]->width);
        $session->setValue($input, str_repeat('x', 30));
        $this->assertSame(80.0, $session->render()->getBounds($input)[0]->width);
    }

    public function testAnEmptyValueUsesItsPlaceholder()
    {
        $session = $this->session('field-sizing:content', '', 'Search the docs');
        $this->assertSame(120.0, $session->render()->getBounds($session->getDocument()->querySelector('input'))[0]->width);
    }

    public function testOrdinaryFixedPreferenceStaysTwentyCharacters()
    {
        $session = $this->session('field-sizing:fixed');
        $this->assertSame(160.0, $session->render()->getBounds($session->getDocument()->querySelector('input'))[0]->width);
    }

    #[DataProvider('provideEmptyWidths')]
    public function testEmptyContentHasACaretPreferenceWithoutForcingAuthoredBounds(string $css, float $expected)
    {
        $session = $this->session('field-sizing:content;'.$css, '');
        $this->assertSame($expected, $session->render()->getBounds($session->getDocument()->querySelector('input'))[0]->width);
    }

    public function testExplicitAutoStillUsesTheFixedPreference()
    {
        $session = $this->session('field-sizing:fixed;width:auto');
        $this->assertSame(160.0, $session->render()->getBounds($session->getDocument()->querySelector('input'))[0]->width);
    }

    #[DataProvider('provideTextareaRows')]
    public function testTextareaRowsAndContentSizingHaveDifferentPreferredHeights(int $rows, bool $content, float $expectedHeight)
    {
        $session = (new HtmlRenderer())->createSession('<style>textarea{border:0;padding:0;font:16px/16px monospace;'.($content ? 'field-sizing:content' : '').'}</style><textarea rows="'.$rows.'">'."one\ntwo\nthree\nfour\nfive".'</textarea>', new RenderingContext(640, 384, null, null, null, new FontStyle('monospace', 16, 16), [], ''));
        $textarea = $session->getDocument()->querySelector('textarea');
        $this->assertSame($expectedHeight, $session->render()->getBounds($textarea)[0]->height);
        $this->assertSame($content ? 40.0 : 160.0, $session->render()->getBounds($textarea)[0]->width);
    }

    public static function provideEmptyWidths(): iterable
    {
        yield 'implicit' => ['', 1.0];
        yield 'width zero' => ['width:0', 0.0];
        yield 'max zero' => ['max-width:0', 0.0];
        yield 'min zero' => ['min-width:0', 1.0];
    }

    public static function provideTextareaRows(): iterable
    {
        yield 'fixed two' => [2, false, 32.0];
        yield 'fixed four' => [4, false, 64.0];
        yield 'content two' => [2, true, 80.0];
        yield 'content four' => [4, true, 80.0];
    }

    private function session(string $css, string $value = 'Ada', string $placeholder = ''): \Symfony\Component\HtmlRenderer\RenderSession
    {
        return (new HtmlRenderer())->createSession('<!doctype html><style>html,body{margin:0}input{font:16px/16px monospace;border:0;padding:0;'.$css.'}</style><input value="'.$value.'" placeholder="'.$placeholder.'">', new RenderingContext(640, 384, null, null, null, new FontStyle('monospace', 16, 16), [], ''));
    }
}
