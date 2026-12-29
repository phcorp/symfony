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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingResult;

final class ListMarkerDisplayTest extends TestCase
{
    #[DataProvider('provideChromeCases')]
    public function testListOrdinalsFollowTheDisplayedItems(array $case, int $width, int $height, int $dpr)
    {
        $document = \Dom\HTMLDocument::createFromString($case['html'], \LIBXML_NOERROR);
        $source = $document->saveHtml();
        $item = $document->querySelector('li');
        $result = new HtmlRenderer()->render($document, new RenderingContext($width, $height, null, null, null, null, ['resolution' => $dpr]));
        $this->assertSame($case['names'], $this->markers($result));
        $this->assertSame($item, $document->querySelector('li'));
        $this->assertSame($source, $document->saveHtml());
    }

    public static function provideChromeCases(): iterable
    {
        $reference = json_decode(file_get_contents(__DIR__.'/../Fixtures/list-marker-display-chrome.json'), true, flags: \JSON_THROW_ON_ERROR);
        foreach ($reference['cases'] as $case) {
            foreach ([[390, 844], [768, 1024], [1440, 900]] as [$width, $height]) {
                foreach ([1, 2] as $dpr) {
                    yield $case['name'].' '.$width.' dpr'.$dpr => [$case, $width, $height, $dpr];
                }
            }
        }
    }

    public function testMutationsRecomputeOrdinalsWithoutReplacingTheItems()
    {
        $session = new HtmlRenderer()->createSession('<style>.gone{display:none}</style><ol><li>a</li><li>b</li><li>c</li></ol>', new RenderingContext(390, 844));
        $document = $session->getDocument();
        $first = $document->querySelector('li');
        $second = $first->nextElementSibling;
        $this->assertSame(['1. ', '2. ', '3. '], $this->markers($session->render()));
        $first->className = 'gone';
        $session->invalidate();
        $hidden = $session->render();
        $this->assertSame(['1. ', '2. '], $this->markers($hidden));
        $this->assertSame([], $hidden->getBounds($first));
        $this->assertSame($second, $first->nextElementSibling);
        $first->removeAttribute('class');
        $session->invalidate();
        $this->assertSame(['1. ', '2. ', '3. '], $this->markers($session->render()));
        $this->assertSame($first, $document->querySelector('li'));
    }

    public function testOutsideDisclosureMarkersAreSymbolsEightPixelsFromTheText()
    {
        // Chrome 159 lays these markers out at these offsets, whatever the font: 0.66em wide, without prefix or suffix
        $result = new HtmlRenderer()->render('<!doctype html><style>body{margin:0;font:16px/20px Times}ul{margin:0;padding:0 40px}li{list-style:disclosure-closed outside}@counter-style ext{system:extends disclosure-closed;prefix:"(";suffix:")"}</style><ul><li id=a>text<li id=b style="list-style-type:disclosure-open">text<li id=c style="list-style-type:ext">text<li id=d style="font-size:32px">text</ul><ul dir=rtl><li id=e>text</ul>', new RenderingContext(800, 600));
        $markers = [];
        foreach (['a', 'b', 'c', 'd', 'e'] as $id) {
            $bounds = $result->getBounds($result->getDocument()->getElementById($id), 'marker')[0];
            $markers[$id] = [$bounds->x, $bounds->width];
        }

        $this->assertSame(['a' => [21.453125, 10.546875], 'b' => [21.453125, 10.546875], 'c' => [21.453125, 10.546875], 'd' => [10.890625, 21.109375], 'e' => [768.0, 10.546875]], $markers);
    }

    private function markers(RenderingResult $result): array
    {
        $markers = [];
        foreach ($result->getDisplayList()->getOperations() as $operation) {
            if ('text' === $operation['type'] && 'marker' === ($operation['pseudo-element'] ?? null)) {
                $markers[] = $operation['text'];
            }
        }

        return $markers;
    }
}
