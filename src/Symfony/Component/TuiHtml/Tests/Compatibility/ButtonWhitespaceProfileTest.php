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

final class ButtonWhitespaceProfileTest extends TestCase
{
    public function testOriginalToolbarFocusKeepsTheLastSingleLineLabelVisible()
    {
        $html = file_get_contents(__DIR__.'/../Fixtures/Compat/css-overflow-x.html');
        $options = null;
        foreach (FixtureVariants::fromHtml($html) as [$variant, $original]) {
            if ('focused' === $variant) {
                $options = $original;
            }
        }
        $this->assertNotNull($options);
        $this->assertSame(['focus' => '#last', 'columns' => '40'], $options);
        foreach (['regular', 'condensed'] as $density) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0;padding:0;font-size:16px;line-height:normal;color:default;background-color:transparent}</style>'.$html, \LIBXML_NOERROR);
            $source = $document->saveHtml();
            [$session, $lines, $unsupported] = DocumentScenario::render($document, new ResourceLoader(), (int) $options['columns'], 80, $options + ['density' => $density], '#e5e5e5');
            $this->assertSame([], $unsupported);
            $this->assertSame($document, $session->getDocument());
            $this->assertSame($source, $document->saveHtml());
            $this->assertSame($document->querySelector('#last'), $session->getFocusedElement());
            $result = $session->render();
            $scroll = $result->getScrollGeometry($document->querySelector('.toolbar'));
            $this->assertNotNull($scroll);
            $this->assertSame(144., $scroll->maxX);
            $this->assertSame(144., $scroll->offsetX);
            $last = $result->getBounds($document->querySelector('#last'))[0];
            $this->assertSame(16., $last->height);
            $this->assertGreaterThanOrEqual($scroll->port->x, $last->x);
            $this->assertLessThanOrEqual($scroll->port->x + $scroll->port->width, $last->x + $last->width);
            $this->assertStringContainsString('[ Export ] [ Print ] [ Close ]', AnsiUtils::stripAnsiCodes(implode("\n", $lines)));
        }
    }

    public function testAuthorWhitespaceAndWidthsPreserveTheRequestedWrapping()
    {
        foreach (['regular', 'condensed'] as $density) {
            $document = \Dom\HTMLDocument::createFromString(
                '<!doctype html><style>html,body{margin:0;font-size:16px;line-height:normal}'
                .'button{display:block;width:3ch}#normal{white-space:normal}#pre{white-space:pre-wrap}'
                .'#nowrap{white-space:nowrap}</style><button id="default">ABC DEF</button>'
                .'<button id="normal">ABC DEF</button><button id="pre">ABC DEF</button>'
                .'<button id="nowrap">ABC DEF</button><input id="input" value="ABC DEF">'
                .'<textarea id="area">ABC DEF</textarea>',
            );
            $source = $document->saveHtml();
            [$session, $lines, $unsupported] = DocumentScenario::render($document, new ResourceLoader(), 40, 30, ['density' => $density], '#e5e5e5');
            $this->assertSame([], $unsupported);
            $this->assertSame($source, $document->saveHtml());
            $result = $session->render();
            foreach (['default' => 'normal', 'normal' => 'normal', 'pre' => 'pre-wrap', 'nowrap' => 'nowrap'] as $id => $whiteSpace) {
                $element = $document->querySelector('#'.$id);
                $this->assertSame($whiteSpace, $result->getComputedStyle($element)['white-space'] ?? 'normal');
                $this->assertSame(24., $result->getBounds($element)[0]->width);
            }
            $this->assertGreaterThan(16., $result->getBounds($document->querySelector('#default'))[0]->height);
            $this->assertSame(16., $result->getBounds($document->querySelector('#nowrap'))[0]->height);
            $this->assertGreaterThan(16., $result->getBounds($document->querySelector('#normal'))[0]->height);
            $this->assertGreaterThan(16., $result->getBounds($document->querySelector('#pre'))[0]->height);
            $this->assertNotSame('nowrap', $result->getComputedStyle($document->querySelector('#area'))['white-space'] ?? null);
            $this->assertStringContainsString('ABC', AnsiUtils::stripAnsiCodes(implode("\n", $lines)));
        }
    }
}
