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
        $this->assertEquals((new HtmlRenderer())->render($fresh, new RenderingContext(400, 300))->getDisplayList()->getOperations(), $operations);
    }

    public static function provideClipChanges(): iterable
    {
        yield 'a clip appears' => ['', 'clip'];
        yield 'a clip disappears' => ['clip', ''];
        yield 'a clip widens' => ['clip', 'wide'];
    }

    /**
     * A subtree met again keeps what walking it gave, as long as what it inherits does not change.
     */
    #[DataProvider('provideInheritedChanges')]
    public function testKeptSubtreesFollowWhatTheyInherit(string $html, \Closure $change)
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>.x{color:#ff0000}</style>'.$html, new RenderingContext(400, 300));
        $document = $session->getDocument();
        for ($i = 0; $i < 3; ++$i) {
            $document->getElementById('other')->classList->toggle('x');
            $session->render();
        }
        $change($document);
        $session->invalidate();
        $operations = $session->render()->getDisplayList()->getOperations();

        $this->assertEquals((new HtmlRenderer())->render(\Dom\HTMLDocument::createFromString($document->saveHtml()), new RenderingContext(400, 300))->getDisplayList()->getOperations(), $operations);
    }

    /**
     * Kept walks belong to their fragments: none keeps a fragment alive once the session is gone.
     */
    #[DataProvider('provideKeptRoots')]
    public function testKeptWalksLetTheirFragmentsGo(string $html, string $script = '')
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>.x{color:#ff0000}</style>'.$html.'<p id="other">Other</p>', new RenderingContext(400, 300));
        $document = $session->getDocument();
        if ($script) {
            $session->showModal($document->getElementById($script));
        }
        $references = [];
        for ($i = 0; $i < 3; ++$i) {
            $document->getElementById('other')->classList->toggle('x');
            $stack = [$session->render()->getLayout()];
            while ($fragment = array_pop($stack)) {
                $references[] = \WeakReference::create($fragment);
                array_push($stack, ...$fragment->children);
            }
        }
        unset($session, $document, $stack, $fragment);
        gc_collect_cycles();

        $this->assertSame([], array_keys(array_filter($references, static fn (\WeakReference $reference) => null !== $reference->get())));
    }

    public static function provideKeptRoots(): iterable
    {
        yield 'a paragraph' => ['<p>Some <b>bold</b> text</p>'];
        yield 'a modal dialog' => ['<dialog id="dialog"><p>Some <b>bold</b> text</p></dialog>', 'dialog'];
    }

    public static function provideInheritedChanges(): iterable
    {
        $paragraph = '<p id="kept">Some <b>bold</b> and <a href="#">linked</a> text</p><p id="other">Other</p>';

        yield 'a transform of the parent' => ['<div id="parent">'.$paragraph.'</div>', static fn (\Dom\HTMLDocument $document) => $document->getElementById('parent')->setAttribute('style', 'transform:translate(10px, 5px)')];
        yield 'a vertical alignment of the parent' => ['<span id="parent"><span id="kept">Some <b>bold</b> text</span></span><p id="other">Other</p>', static fn (\Dom\HTMLDocument $document) => $document->getElementById('parent')->setAttribute('style', 'vertical-align:super')];
        yield 'an ellipsis of the parent' => ['<div id="parent" style="width:60px;overflow:hidden;white-space:nowrap">'.$paragraph.'</div>', static fn (\Dom\HTMLDocument $document) => $document->getElementById('parent')->setAttribute('style', 'width:60px;overflow:hidden;white-space:nowrap;text-overflow:ellipsis')];
        yield 'a scroll of the parent' => ['<div id="parent" style="height:30px;overflow:auto">'.str_repeat($paragraph, 1).'<p>More</p><p>More</p></div>', static fn (\Dom\HTMLDocument $document) => $document->getElementById('parent')->setAttribute('style', 'height:30px;overflow:auto;padding-top:7px')];
    }
}
