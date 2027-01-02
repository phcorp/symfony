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
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;
use Symfony\Component\Tui\Ansi\AnsiUtils;

final class CheckboxIntrinsicProfileTest extends TestCase
{
    public function testNativeControlsKeepThreeColumnsAndCustomGeneratedLabelsGetTheirFullWidth()
    {
        foreach (['regular', 'condensed'] as $density) {
            $html =
                '<style>.custom{appearance:none}.custom::before{content:"ABCDE"}.wide{min-width:6ch}'
                .'.narrow{max-width:4ch}.fixed{width:2ch}.unicode::before{content:"界 on"}'
                .'.combining::before{content:"é on"}</style><input id="native" type="checkbox">'
                .'<input id="radio" type="radio"><input id="upper" type="CHECKBOX">'
                .'<input id="custom" type="checkbox" class="custom">'
                .'<input id="wide" type="checkbox" class="custom wide">'
                .'<input id="narrow" type="checkbox" class="custom narrow">'
                .'<input id="fixed" type="checkbox" class="custom fixed">'
                .'<input id="unicode" type="checkbox" class="custom unicode">'
                .'<input id="combining" type="checkbox" class="custom combining">';
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0;font-size:16px;line-height:normal;color:default}</style>'.$html);
            $source = $document->saveHtml();
            [$session, $lines, $unsupported] = DocumentScenario::render($document, new ResourceLoader(), 80, 10, ['density' => $density], '#e5e5e5');
            $this->assertSame([], $unsupported);
            $this->assertSame($source, $document->saveHtml());
            $result = $session->render();
            foreach (['native' => 3, 'radio' => 3, 'upper' => 3, 'custom' => 5, 'wide' => 6, 'narrow' => 4, 'fixed' => 2, 'unicode' => 5, 'combining' => 4] as $id => $columns) {
                $this->assertSame($columns * 8., $result->getBounds($document->querySelector('#'.$id))[0]->width, $density.' '.$id);
            }
            $paint = AnsiUtils::stripAnsiCodes(implode("\n", $lines));
            $this->assertStringContainsString('[ ]', $paint);
            $this->assertStringContainsString('( )', $paint);
            $this->assertStringContainsString('ABCDE', $paint);
            $this->assertStringContainsString('界 on', $paint);
            $this->assertStringContainsString("e\u{301} on", $paint);
        }
    }

    public function testAuthorSizesApplyToTerminalCheckboxesInLines()
    {
        // The terminal user agent style sheet takes away the native look of checkboxes and radio buttons, which stay inline blocks
        $html = '<style>.w{width:6ch}.n{appearance:none;width:5ch}.u{all:unset;width:4ch}</style><p>a <input id="w" type="checkbox" class="w"> <input id="r" type="radio" class="w"> <input id="n" type="checkbox" class="n"> <input id="u" type="checkbox" class="u"> b</p>';
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0;font-size:16px;line-height:normal;color:default}</style>'.$html);
        [$session, , $unsupported] = DocumentScenario::render($document, new ResourceLoader(), 80, 10, [], '#e5e5e5');
        $this->assertSame([], $unsupported);
        $result = $session->render();
        foreach (['w' => 6, 'r' => 6, 'n' => 5, 'u' => 8] as $id => $columns) {
            $this->assertSame($columns * 8., $result->getBounds($document->querySelector('#'.$id))[0]->width, $id);
        }
    }

    public function testOriginalAppearanceTogglePaintsAllFiveGeneratedCharacters()
    {
        $html = file_get_contents(__DIR__.'/../Fixtures/Compat/css-appearance.html');
        $options = null;
        foreach (FixtureVariants::fromHtml($html) as [$variant, $original]) {
            if ('toggled' === $variant) {
                $options = $original;
            }
        }
        $this->assertSame(['focus' => '#flag', 'keys' => 'space'], $options);
        foreach (['regular', 'condensed'] as $density) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0;padding:0;font-size:16px;line-height:normal;color:default;background-color:transparent}</style>'.$html, \LIBXML_NOERROR);
            $source = $document->saveHtml();
            $flag = $document->querySelector('#flag');
            [$session, $lines, $unsupported] = DocumentScenario::render($document, new ResourceLoader(), 60, 80, $options + ['density' => $density], '#e5e5e5');
            $this->assertSame([], $unsupported);
            $this->assertSame($source, $document->saveHtml());
            $this->assertSame($flag, $session->getFocusedElement());
            $this->assertTrue($session->isChecked($flag));
            $this->assertSame(40., $session->render()->getBounds($flag)[0]->width);
            $this->assertStringContainsString('● on ', AnsiUtils::stripAnsiCodes(implode("\n", $lines)));
            $this->assertStringNotContainsString('○ off', AnsiUtils::stripAnsiCodes(implode("\n", $lines)));
        }
    }
}
