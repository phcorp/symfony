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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\CssParser;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class FieldSizingGrammarTest extends TestCase
{
    public function testImplementedValuesAreReportedBySupports()
    {
        $parser = new CssParser();
        $this->assertTrue($parser->supports('(field-sizing: content)'));
        $this->assertTrue($parser->supports('(field-sizing: fixed)'));
        foreach (['CONTENT', 'inherit', 'initial', 'unset', 'revert', 'revert-layer', 'var(--sizing)'] as $value) {
            $this->assertTrue($parser->supports('(field-sizing: '.$value.')'), $value);
        }
        foreach (['bogus', 'auto', '20px', 'content fixed'] as $value) {
            $this->assertFalse($parser->supports('(field-sizing: '.$value.')'), $value);
        }
    }

    public function testAnInvalidKeywordDoesNotReplaceTheValidDeclaration()
    {
        $session = (new HtmlRenderer())->createSession('<style>input{border:0;padding:0;field-sizing:CONTENT;field-sizing:auto;field-sizing:bogus}</style><input value="Ada">', new RenderingContext(640, 384, null, null, null, new FontStyle('monospace', 16, 16), [], ''));
        $this->assertSame(24.0, $session->render()->getBounds($session->getDocument()->querySelector('input'))[0]->width);
    }

    public function testResolvedVariablesAndGlobalKeywordsUseTheExistingCascade()
    {
        $session = (new HtmlRenderer())->createSession(
            '<style>input{border:0;padding:0;--sizing:content;field-sizing:var(--sizing)}'
            .'#initial{field-sizing:initial}#unset{field-sizing:unset}#inherit{field-sizing:inherit}</style>'
            .'<div style="field-sizing:content"><input id="variable" value="Ada"><input id="initial" value="Ada">'
            .'<input id="unset" value="Ada"><input id="inherit" value="Ada"></div>',
            new RenderingContext(640, 384, null, null, null, new FontStyle('monospace', 16, 16), [], ''),
        );
        $result = $session->render();
        foreach (['variable' => 24.0, 'initial' => 160.0, 'unset' => 160.0, 'inherit' => 24.0] as $id => $width) {
            $this->assertSame($width, $result->getBounds($session->getDocument()->querySelector('#'.$id))[0]->width, $id);
        }
    }
}
