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

class LegendAlignmentTest extends TestCase
{
    #[DataProvider('alignmentCases')]
    public function testLegendUsesPhysicalTextAlignmentAndParentDirection(string $fieldset, string $legend, string $attributes, float $expectedX, float $width = 40.0)
    {
        $html = '<!doctype html><style>html,body{margin:0}fieldset{box-sizing:border-box;width:160px;min-width:0;border:1px solid;padding:0 10px;margin:0;'.$fieldset.'}legend{padding:0;margin:0;width:'.$width.'px;height:16px;'.$legend.'}</style><fieldset id="host"><legend id="caption" '.$attributes.'>Title</legend></fieldset>';
        $result = (new HtmlRenderer())->render($html, new RenderingContext(320, 160));
        $document = $result->getDocument();
        $caption = $document->getElementById('caption');
        $bounds = $result->getBounds($caption)[0];
        $this->assertSame($expectedX, $bounds->x);
        $this->assertSame($width, $bounds->width);
        $this->assertSame($document->getElementById('host'), $caption->parentElement);
    }

    public function testAlignmentRetainsComputedDeclarationsAndSemanticPaintOwnership()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0}fieldset{box-sizing:border-box;width:160px;min-width:0;border:1px solid;padding:0 10px;margin:0}legend{padding:0;margin:0;width:40px;height:16px;text-align:right!important;justify-self:left;background:red}</style><fieldset id="host"><legend id="caption" align="center">Title</legend></fieldset>');
        $html = $document->saveHtml();
        $result = (new HtmlRenderer())->render($document, new RenderingContext(320, 160));
        $this->assertSame($document, $result->getDocument());
        $this->assertSame($html, $document->saveHtml());
        $caption = $document->getElementById('caption');
        $this->assertSame('right', $result->getComputedStyle($caption)['text-align']);
        $this->assertSame('left', $result->getComputedStyle($caption)['justify-self']);
        $this->assertSame('center', $caption->getAttribute('align'));
        $this->assertSame($caption, $result->getElementAt(110, 1));
        $rectangles = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'rectangle' === $operation['type'] && '#ff0000' === $operation['color']));
        $this->assertCount(1, $rectangles);
        $this->assertSame([109.0, 0.0, 40.0, 16.0], [$rectangles[0]['x'], $rectangles[0]['y'], $rectangles[0]['width'], $rectangles[0]['height']]);
    }

    public static function alignmentCases(): iterable
    {
        yield 'default left' => ['', '', '', 11.0];
        yield 'parent rtl' => ['direction:rtl', '', '', 109.0];
        yield 'legend rtl does not move left parent' => ['', 'direction:rtl', '', 11.0];
        yield 'legend ltr does not move rtl parent' => ['direction:rtl', 'direction:ltr', '', 109.0];
        yield 'justify center is ignored' => ['', 'justify-self:center', '', 11.0];
        yield 'justify end is ignored in rtl' => ['direction:rtl', 'justify-self:end', '', 109.0];
        yield 'physical center' => ['', 'text-align:center', '', 60.0];
        yield 'physical right' => ['', 'text-align:right', '', 109.0];
        yield 'physical left in rtl' => ['direction:rtl', 'text-align:left', '', 11.0];
        yield 'logical end does not align' => ['', 'text-align:end', '', 11.0];
        yield 'left auto' => ['', 'margin-left:auto', '', 109.0];
        yield 'both auto' => ['', 'margin:0 auto', '', 60.0];
        yield 'auto overrides center' => ['', 'margin-left:auto;text-align:center', '', 109.0];
        yield 'right auto overrides rtl' => ['direction:rtl', 'margin-right:auto', '', 11.0];
        yield 'numeric margins' => ['', 'margin-left:3px;margin-right:7px;text-align:right', '', 102.0];
        yield 'align center hint' => ['', '', 'align="center"', 60.0];
        yield 'align right hint' => ['', '', 'align="right"', 109.0];
        yield 'author text align beats hint' => ['', 'text-align:left', 'align="center"', 11.0];
        yield 'justify does not beat text align hint' => ['', 'justify-self:left', 'align="center"', 60.0];
        yield 'fractional center' => ['', 'text-align:center', '', 59.875, 40.25];
        yield 'overflow ltr right' => ['', 'text-align:right', '', 11.0, 200.0];
        yield 'overflow rtl left' => ['direction:rtl', 'text-align:left', '', -51.0, 200.0];
        yield 'overflow ignores auto center' => ['', 'margin:0 auto', '', 11.0, 200.0];
        yield 'outer margin retained' => ['margin-left:20px', 'text-align:center', '', 80.0];
        yield 'used maximum width' => ['max-width:120px', 'text-align:center', '', 40.0];
        yield 'used minimum width' => ['min-width:200px', 'text-align:center', '', 80.0];
        yield 'fractional outer width' => ['width:160.5px', 'text-align:center', '', 60.25];
    }
}
