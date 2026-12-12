<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Paint;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class PaintOrderReuseTest extends TestCase
{
    #[DataProvider('provideClipChanges')]
    public function testUnchangedContentFollowsTheClipsOfItsAncestors(string $before, string $after)
    {
        $html = '<!doctype html><style>#box{width:100px;height:40px} .clip{overflow:hidden} .wide{overflow:hidden;width:150px}</style><div id="box" class="%s"><p>'.str_repeat('word ', 40).'</p></div><p>after</p>';
        $document = \Dom\HTMLDocument::createFromString(\sprintf($html, $before));
        $session = (new HtmlRenderer())->createSession($document, new RenderingContext(400, 300));
        $session->render();

        $document->getElementById('box')->setAttribute('class', $after);
        $session->invalidate();
        $operations = $session->render()->getDisplayList()->getOperations();

        $fresh = \Dom\HTMLDocument::createFromString(\sprintf($html, $after));
        self::assertEquals((new HtmlRenderer())->render($fresh, new RenderingContext(400, 300))->getDisplayList()->getOperations(), $operations);
    }

    public static function provideClipChanges(): iterable
    {
        yield 'a clip appears' => ['', 'clip'];
        yield 'a clip disappears' => ['clip', ''];
        yield 'a clip widens' => ['clip', 'wide'];
    }
}
