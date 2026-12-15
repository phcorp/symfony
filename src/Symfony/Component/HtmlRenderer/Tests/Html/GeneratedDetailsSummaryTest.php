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
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class GeneratedDetailsSummaryTest extends TestCase
{
    #[DataProvider('detailsCases')]
    public function testSummaryGeometryAndSourceIdentity(bool $open, bool $explicit, float $height)
    {
        $html = '<!doctype html><style>body{margin:0;font:16px/16px monospace}details{border:1px solid;padding:4px}details::before{content:"BEFORE"}details::after{content:"AFTER"}</style><details id="d"'.($open ? ' open' : '').'>'.($explicit ? '<summary>Summary</summary>' : '').'<p style="margin:0">Body</p></details>';
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(756, 469, null, null, null, new FontStyle('monospace', 16, 16)));
        $document = $session->getDocument();
        $details = $document->getElementById('d');
        $source = $document->saveHtml();
        $children = iterator_to_array($details->childNodes);
        $result = $session->render();
        $this->assertSame($height, $result->getBounds($details)[0]->height);
        $summary = $explicit ? $result->getBounds($details->querySelector('summary'))[0] : $result->getBounds($details, 'summary')[0];
        $this->assertEqualsWithDelta([5.0, 21.0, 746.0, 16.0], [$summary->x, $summary->y, $summary->width, $summary->height], 1e-10);
        $this->assertSame(5.0, $result->getBounds($details, 'before')[0]->y);
        $this->assertSame($open ? 53.0 : 37.0, $result->getBounds($details, 'after')[0]->y);
        $paragraph = $result->getBounds($details->querySelector('p'));
        $this->assertSame($open, [] !== $paragraph);
        if ($open) {
            $this->assertSame(37.0, $paragraph[0]->y);
        }
        $this->assertSame($details, $document->getElementById('d'));
        $this->assertSame($children, iterator_to_array($details->childNodes));
        $this->assertSame($source, $document->saveHtml());
    }

    public static function detailsCases(): iterable
    {
        yield 'closed fallback' => [false, false, 58.0];
        yield 'open fallback' => [true, false, 74.0];
        yield 'closed explicit' => [false, true, 58.0];
        yield 'open explicit' => [true, true, 74.0];
    }
}
