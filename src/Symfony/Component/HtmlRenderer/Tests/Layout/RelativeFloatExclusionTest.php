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

final class RelativeFloatExclusionTest extends TestCase
{
    #[DataProvider('provideFloats')]
    public function testRelativePaintOffsetsDoNotMoveTheFloatExclusion(string $side, float $dx, float $dy, bool $auto, bool $formattingRoot)
    {
        $content = '<div id="float" style="float:'.$side.';width:16px;height:'.($auto ? 'auto' : '32px').';position:relative;left:'.$dx.'px;top:'.$dy.'px">F</div><p>C</p>';
        if ($formattingRoot) {
            $content = '<section id="scope" style="display:flow-root">'.$content.'</section>';
        }
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body,p{margin:0;padding:0}body{font:16px/16px monospace}</style>'.$content.'<p style="clear:both">D</p>');
        $source = $document->saveHtml();
        $result = (new HtmlRenderer())->render($document, new RenderingContext(160, 160));
        $positions = [];
        foreach ($result->getDisplayList()->getOperations() as $op) {
            if ('text' === $op['type']) {
                $positions[$op['text']] = [$op['x'], $op['y']];
            }
        }
        $this->assertSame([('left' === $side ? 0.0 : 144.0) + $dx, $dy], $positions['F']);
        $this->assertSame(['left' === $side ? 16.0 : 0.0, 0.0], $positions['C']);
        $this->assertSame([0.0, $auto ? 16.0 : 32.0], $positions['D']);
        if ($formattingRoot) {
            $this->assertSame($auto ? 16.0 : 32.0, $result->getBounds($document->getElementById('scope'))[0]->height);
        }
        $this->assertSame($source, $document->saveHtml());
    }

    public static function provideFloats(): iterable
    {
        foreach (['left', 'right'] as $side) {
            yield $side.' positive offsets' => [$side, 16.0, 16.0, false, false];
            yield $side.' negative offsets' => [$side, -16.0, -16.0, false, false];
            yield $side.' fractional offsets' => [$side, 7.25, -3.5, false, false];
            yield $side.' natural height' => [$side, 16.0, 16.0, true, false];
            yield $side.' formatting root' => [$side, 16.0, 16.0, false, true];
        }
    }
}
