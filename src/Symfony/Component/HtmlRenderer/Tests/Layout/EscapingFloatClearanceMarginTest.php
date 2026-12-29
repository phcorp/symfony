<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Layout;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class EscapingFloatClearanceMarginTest extends TestCase
{
    #[DataProvider('provideCases')]
    public function testOnlyEscapingMatchingFloatsStopLeadingMarginCollapse(string $html, float $floatY, float $subjectY)
    {
        $document = \Dom\HTMLDocument::createFromString($html);
        $source = $document->saveHtml();
        $float = $document->getElementById('float');
        $subject = $document->getElementById('subject');
        $result = new HtmlRenderer()->render($document, new RenderingContext(200, 300, null, null, null, null, [], ''));
        $this->assertSame($floatY, $result->getBounds($float)[0]->y);
        $this->assertSame($subjectY, $result->getBounds($subject)[0]->y);
        $this->assertSame($document, $result->getDocument());
        $this->assertSame($float, $result->getDocument()->getElementById('float'));
        $this->assertSame('cleared', $subject->textContent);
        $this->assertSame($source, $document->saveHtml());
    }

    public function testInvalidationAndRestorationUseTheCurrentFloatAndClearStyles()
    {
        $html = '<!doctype html><style id="rules">html,body,p{margin:0;font:16px/16px monospace}.c::before{content:"";display:block;clear:both}</style><main><div><span id="float" style="float:left;width:40px;height:16px">F</span></div><div class="c"><p id="subject" style="margin-top:32px">cleared</p></div></main>';
        $document = \Dom\HTMLDocument::createFromString($html);
        $session = new HtmlRenderer()->createSession($document, new RenderingContext(200, 300, null, null, null, null, [], ''));
        $subject = $document->getElementById('subject');
        $rules = $document->getElementById('rules');
        $css = $rules->textContent;
        $first = $session->render();
        $this->assertSame(48.0, $first->getBounds($subject)[0]->y);
        $this->assertSame($first, $session->render());
        $rules->textContent = str_replace('clear:both', 'clear:none', $css);
        $session->invalidate();
        $changed = $session->render();
        $this->assertSame(32.0, $changed->getBounds($subject)[0]->y);
        $this->assertNotSame($first, $changed);
        $rules->textContent = $css;
        $session->invalidate();
        $restored = $session->render();
        $this->assertSame(48.0, $restored->getBounds($subject)[0]->y);
        $this->assertSame($document, $restored->getDocument());
        $this->assertSame($subject, $restored->getDocument()->getElementById('subject'));
        $this->assertSame($restored, $session->render());
    }

    public static function provideCases(): iterable
    {
        foreach (['left', 'right'] as $side) {
            foreach ([0, 1, 2] as $wrappers) {
                foreach ([16, 64] as $height) {
                    foreach (['both', $side, 'left' === $side ? 'right' : 'left', 'none'] as $clear) {
                        foreach (['generated', 'element'] as $kind) {
                            $float = '<span id="float" style="float:'.$side.';width:40px;height:'.$height.'px">F</span>';
                            $float = str_repeat('<div>', $wrappers).$float.str_repeat('</div>', $wrappers);
                            $before = 'generated' === $kind ? '' : '<div style="clear:'.$clear.'"></div>';
                            $css = 'generated' === $kind ? '.c::before{content:"";display:block;clear:'.$clear.'}' : '';
                            $html = '<!doctype html><style>html,body,p{margin:0;font:16px/16px monospace}'.$css.'</style><main>'.$float.'<div class="c">'.$before.'<p id="subject" style="margin-top:32px">cleared</p></div></main>';
                            yield implode('-', [$side, $wrappers, $height, $clear, $kind]) => [$html, ('both' === $clear || $side === $clear) ? 0.0 : 32.0, ('both' === $clear || $side === $clear) ? $height + 32.0 : 32.0];
                        }
                    }
                }
            }
        }
        $boundaries = [
            'normal' => '',
            'flow-root' => 'display:flow-root',
            'inline-block' => 'display:inline-block;vertical-align:top',
            'flex' => 'display:flex',
            'grid' => 'display:grid',
            'table' => 'display:table',
            'hidden' => 'overflow:hidden',
            'auto' => 'overflow:auto',
            'clip' => 'overflow:clip',
            'paint' => 'contain:paint',
            'layout' => 'contain:layout',
            'content' => 'contain:content',
            'strict' => 'contain:strict',
            'size' => 'contain:size',
            'side-padding' => 'padding-left:8px',
            'width' => 'width:80px',
            'columns' => 'columns:2',
            'column-width' => 'column-width:20px',
            'relative' => 'position:relative;top:32px',
            'absolute' => 'position:absolute',
            'wrapper-float-left' => 'float:left',
            'wrapper-float-right' => 'float:right',
        ];
        foreach ($boundaries as $name => $style) {
            foreach ([0, 16] as $height) {
                foreach ([32, -16] as $margin) {
                    $html = '<!doctype html><style>html,body,p{margin:0;font:16px/16px monospace}body{width:160px}.c::before{content:"";display:block;clear:both}</style><main><div style="'.$style.'"><span id="float" style="float:left;width:40px;height:'.$height.'px">F</span></div><div class="c"><p id="subject" style="margin-top:'.$margin.'px">cleared</p></div></main>';
                    $floatY = match ($name) {
                        'relative' => 32.0, 'absolute' => (float) $margin, default => 0.0,
                    };
                    $subjectY = match ($name) {
                        'strict', 'absolute' => (float) $margin, 'inline-block', 'columns', 'column-width' => 16.0 + $margin, default => (float) $height + $margin,
                    };
                    yield $name.' '.$height.' '.$margin => [$html, $floatY, $subjectY];
                }
            }
        }
    }
}
