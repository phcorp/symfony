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
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\Html\BoxBuilder;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\Resource\ResourceCollection;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;

class ForcedBreakBoxTest extends TestCase
{
    public function testAParentLeftWithoutABoxByItsUsedStyleCountsAsBoxless()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p>a<i><b>b<br>c</b></i></p>');
        $used = new \SplObjectStorage();
        $used[$document->querySelector('b')] = ['' => ['display' => 'contents']];
        $used[$document->querySelector('i')] = ['' => ['display' => 'contents']];
        $resolver = new StyleResolver();
        $box = new BoxBuilder($resolver->resolve($document, 320, 240), $resolver, new ResourceCollection(new ResourceLoader()), new \SplObjectStorage(), null, null, $used)->build($document->documentElement);

        $this->assertSame('2', self::lineBreak($box)?->style['-renderer-boxless-parents'] ?? null);
    }

    public function testASlottedBreakIsAlignedWithTheBoxesAroundItInTheComposedTree()
    {
        // The slot it is assigned to has no box: the break goes on the baseline of the raised box around the slot, as when it
        // is in that box in the light tree
        $style = '<!doctype html><style>body{margin:0;font:16px/21px monospace}p{margin:0}</style>';
        $slotted = new HtmlRenderer()->render($style.'<p>ab <x-host><template shadowrootmode="open"><span style="vertical-align:super"><slot></slot></span></template>c<br>d</x-host> e</p>', new RenderingContext(320, 240));
        $light = new HtmlRenderer()->render($style.'<p>ab <x-host><span style="vertical-align:super">c<br>d</span></x-host> e</p>', new RenderingContext(320, 240));

        $this->assertEquals($light->getBounds($light->getDocument()->querySelector('br')), $slotted->getBounds($slotted->getDocument()->querySelector('br')));
        $this->assertLessThan($light->getBounds($light->getDocument()->querySelector('p'))[0]->y + 6, $slotted->getBounds($slotted->getDocument()->querySelector('br'))[0]->y);
    }

    private static function lineBreak(Box $box): ?Box
    {
        if ('line-break' === $box->display) {
            return $box;
        }
        foreach ($box->children as $child) {
            if (null !== $found = self::lineBreak($child)) {
                return $found;
            }
        }

        return null;
    }
}
