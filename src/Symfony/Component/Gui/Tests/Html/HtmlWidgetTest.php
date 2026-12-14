<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Gui\Tests\Html;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Gui\Application;
use Symfony\Component\Gui\Event\ContextMenuEvent;
use Symfony\Component\Gui\Event\FormSubmitEvent;
use Symfony\Component\Gui\Event\LinkEvent;
use Symfony\Component\Gui\Event\PointerEvent;
use Symfony\Component\Gui\Exception\LogicException;
use Symfony\Component\Gui\Html\HtmlWidget;
use Symfony\Component\Gui\Tests\Fixtures\HostStub;
use Symfony\Component\HtmlRenderer\RenderSession;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\InputWidget;

/**
 * An HTML document in a window: what it draws, its native controls, and what the user does on them.
 *
 * The host of the tests draws characters 8 pixels wide at 16 pixels.
 */
#[RequiresPhpExtension('dom')]
class HtmlWidgetTest extends TestCase
{
    private const CAPABILITIES = ['surface', 'pointer', 'contextmenu', 'clipboard', 'password', 'number', 'slider', 'listbox'];

    private ?HostStub $host = null;
    private ?Tui $tui = null;
    private Application $app;
    private HtmlWidget $page;
    private int $surface;

    protected function setUp(): void
    {
        if (!class_exists(RenderSession::class)) {
            $this->markTestSkipped('The HtmlRenderer component is not installed.');
        }
    }

    protected function tearDown(): void
    {
        $this->tui?->stop();
    }

    public function testADocumentIsDrawnOnceItHasASize()
    {
        $this->start('<p>Hello <b>you</b>', size: null);
        $this->assertSame([], $this->ops());

        $this->resize(400, 300);

        $this->assertSame(['o' => 'fill', 'rect' => [0, 0, 400, 300], 'color' => [255, 255, 255, 1]], $this->ops()[0], 'The page covers the surface');
        $this->assertSame(['Hello ', 'you'], $this->texts());
        $bold = $this->ops()[2];
        $this->assertSame([56, 700], [$bold['x'], $bold['font']['weight']], 'After the margin of the page and 6 characters of 8 pixels');
    }

    public function testADocumentIsLaidOutForTheSizeOfTheSurface()
    {
        $this->start('<div style="background: red; height: 10px"></div>');
        $this->assertContainsEquals(['o' => 'fill', 'rect' => [8, 8, 384, 10], 'color' => [255, 0, 0, 1]], $this->ops());

        $this->resize(200, 300);

        $this->assertContainsEquals(['o' => 'fill', 'rect' => [8, 8, 184, 10], 'color' => [255, 0, 0, 1]], $this->ops());
    }

    public function testOnlyWhatChangedIsSent()
    {
        $this->start(str_repeat('<p>Same</p>', 5).'<p id="p">Old</p>'.str_repeat('<p>Same</p>', 5));

        $this->element('#p')->textContent = 'New';
        $this->page->getSession()->invalidate();
        $messages = $this->render();

        $this->assertContains('New', $this->texts());
        $ops = array_merge(...array_column(array_filter($messages, static fn (array $message): bool => 'patch' === $message['type']), 'ops'));
        $this->assertSame(['splice'], array_column($ops, 'op'));
        $this->assertCount(1, $ops[0]['insert']);
    }

    public function testAFrameThatDrawsTheSameIsNotSent()
    {
        $this->start('<p>Hello');

        $this->page->invalidate();

        $this->assertSame([], array_filter($this->render(), static fn (array $message): bool => 'patch' === $message['type']));
    }

    public function testInATerminalItSaysItNeedsAWindow()
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('not in a terminal');

        HtmlWidget::fromString('<p>Hi')->render(new RenderContext(80, 24));
    }

    public function testAHostWithoutSurfacesIsRefused()
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('does not draw HTML documents');

        $this->start('<p>Hi', capabilities: ['pointer']);
    }

    public function testTheDocumentFollowsTheAppearanceOfTheSystem()
    {
        $this->start('<style>p { color: green } @media (prefers-color-scheme: dark) { p { color: red } }</style><p>Hi');
        $this->assertSame([0, 128, 0, 1], $this->text('Hi')['color']);

        $this->host->send(['type' => 'appearance', 'value' => 'dark']);
        $this->render();

        $this->assertSame([255, 0, 0, 1], $this->text('Hi')['color']);
        $this->assertSame([30, 30, 30, 1], $this->ops()[0]['color']);
    }

    public function testADocumentKeepsTheSchemeItAsksFor()
    {
        $this->start('<style>:root { color-scheme: light }</style><p>Hi<p><input>', appearance: 'dark');

        $this->assertSame([255, 255, 255, 1], $this->ops()[0]['color']);
        $this->assertSame([0, 0, 0, 1], $this->text('Hi')['color']);
        $this->assertNotNull($this->host->find('textfield'));
    }

    public function testTouchHostsHaveACoarsePointer()
    {
        $html = '<style>p { display: none } @media (pointer: coarse) and (hover: none) { p { display: block } }</style><p>Touch';
        $this->start($html);
        $this->assertSame([], $this->texts());
        $this->tui->stop();

        $this->start($html, capabilities: [...self::CAPABILITIES, 'touch']);
        $this->assertSame(['Touch'], $this->texts());
    }

    public function testControlsAreNativeAndNotDrawn()
    {
        $this->start('<p>Name <input name="name" value="Ada" maxlength="5"><label><input type="checkbox" checked> News</label><select><option>One<option selected>Two</select><button>Go</button><textarea>Text</textarea>');

        $field = $this->control('textfield');
        $this->assertSame(['Ada', 5], [$field['value'], $field['maxLength']]);
        [$x, $y, $width, $height] = $field['frame'];
        $this->assertSame(48, $x, 'After the text');
        $this->assertGreaterThan(100, $width);
        $this->assertEqualsWithDelta(19, $height, 3);
        $this->assertTrue($this->control('checkbox')['checked']);
        $this->assertSame('News', $this->control('checkbox')['label']);
        $this->assertSame([['One', 'Two'], 1], [$this->control('popup')['choices'], $this->control('popup')['selected']]);
        $this->assertSame('Go', $this->control('button')['text']);
        $this->assertSame('Text', $this->control('textarea')['value']);
        $this->assertSame(['Name ', ' News'], array_values(array_filter($this->texts(), trim(...))), 'The document draws none of what they show');
        $this->assertNotContains('ring', array_column($this->ops(), 'o'));
    }

    #[DataProvider('provideDrawnControls')]
    public function testWhatNativeControlsCannotShowIsDrawnByTheDocument(string $html)
    {
        $this->start($html);

        $this->assertSame([], $this->host->nodes[$this->surface]['children']);
        $this->assertNotSame([], \array_slice($this->ops(), 1));
    }

    public static function provideDrawnControls(): iterable
    {
        yield 'appearance' => ['<input value="a" style="appearance: none">'];
        yield 'background' => ['<button style="background: teal">Go</button>'];
        yield 'border' => ['<input value="a" style="border: 2px solid red">'];
        yield 'radius' => ['<input value="a" style="border-radius: 4px">'];
        yield 'opacity' => ['<div style="opacity: .5"><input value="a"></div>'];
        yield 'transform' => ['<div style="transform: rotate(5deg)"><input value="a"></div>'];
        yield 'covered' => ['<input value="a"><div style="position: absolute; inset: 0; background: white">Over</div>'];
        yield 'rich button' => ['<button><b>Go</b></button>'];
        yield 'groups' => ['<select><optgroup label="G"><option>One</optgroup></select>'];
        yield 'disabled option' => ['<select><option>One<option disabled>Two</select>'];
        yield 'options of the same value' => ['<select><option value="us">United States<option value="us">USA</select>'];
        yield 'a text area with a placeholder' => ['<textarea placeholder="Notes"></textarea>'];
        yield 'suggestions' => ['<input value="a" list="l"><datalist id="l"><option>a</datalist>'];
        yield 'read-only' => ['<input value="a" readonly>'];
        yield 'date' => ['<input type="date" value="2026-01-02">'];
    }

    public function testOptionalKindsAreOnlyForHostsThatHaveThem()
    {
        $html = '<input type="password" value="s"><input type="number" value="2" min="1" max="9" step="2"><input type="range" value="30"><select size="3"><option>One<option selected>Two</select>';
        $this->start($html);
        $this->assertSame('s', $this->control('password')['value']);
        $this->assertSame(['2', 1, 9, 2], array_values(array_intersect_key($this->control('number'), array_flip(['value', 'min', 'max', 'step']))));
        $this->assertSame([30, 0, 100], [$this->control('slider')['value'], $this->control('slider')['min'], $this->control('slider')['max']]);
        $this->assertSame([1], $this->control('listbox')['selected']);
        $this->tui->stop();

        $this->start($html, capabilities: ['surface']);
        $this->assertSame([], $this->host->nodes[$this->surface]['children']);
    }

    public function testAControlStaysWhereTheDocumentScrollsIt()
    {
        $this->start('<div style="height: 60px; overflow: auto; margin: 0"><input value="a" style="display: block"><div style="height: 200px"></div></div>');
        $before = $this->control('textfield');
        $this->assertArrayNotHasKey('clip', $before);

        $this->pointer('wheel', 20, 40, dy: 10);

        $after = $this->control('textfield');
        $this->assertSame($before['frame'][1] - 10, $after['frame'][1]);
        $this->assertSame($after['frame'][3] - 10, $after['clip'][3], 'The box cuts its top');

        $this->pointer('wheel', 20, 40, dy: 100);
        $this->assertNull($this->host->find('textfield'), 'It is not there once out of the box');
    }

    public function testANativeFieldFillsTheDocument()
    {
        $this->start('<input name="a"><p id="out">');
        $this->page->getSession()->on('input', function ($event): void {
            $this->element('#out')->textContent = $event->data['value'];
        });

        $this->event('textfield', 'focus');
        $this->event('textfield', 'change', 'Hi');

        $this->assertSame('Hi', $this->page->getSession()->getValue($this->element('input')));
        $this->assertContains('Hi', $this->texts());
        $this->assertSame($this->element('input'), $this->page->getSession()->getFocusedElement());
        $this->assertSame($this->page, $this->tui->getFocus());
    }

    public function testEnterInANativeFieldSubmitsItsForm()
    {
        $this->start('<form action="/save" method="post"><input name="name"><input type="checkbox" name="tags[]" value="a" checked><input type="checkbox" name="tags[]" value="b" checked><button name="go" value="1">Go</button></form>');
        $events = [];
        $this->page->on(FormSubmitEvent::class, static function (FormSubmitEvent $event) use (&$events): void {
            $events[] = $event;
        });

        $this->event('textfield', 'submit', 'Ada');

        $this->assertCount(1, $events);
        $this->assertSame(['name' => 'Ada', 'tags' => ['a', 'b'], 'go' => '1'], $events[0]->getValues());
        $this->assertSame(['/save', 'post'], [$events[0]->getAction(), $events[0]->getMethod()]);
        $this->assertSame('form', $events[0]->getForm()->localName);
    }

    public function testNativeButtonsChecksAndLists()
    {
        $this->start('<form><input type="checkbox" name="c"><input type="radio" name="r" value="1" checked><input type="radio" name="r" value="2"><select name="s"><option value="x">One<option value="y">Two</select><select name="m" multiple><option>A<option>B<option>C</select><input type="range" name="v"><button>Go</button></form>');
        $values = null;
        $this->page->on(FormSubmitEvent::class, static function (FormSubmitEvent $event) use (&$values): void {
            $values = $event->getValues();
        });

        $this->event('checkbox', 'toggle', true, static fn (array $props): bool => !isset($props['group']));
        $this->event('checkbox', 'toggle', true, static fn (array $props): bool => isset($props['group']) && !$props['checked']);
        $this->event('popup', 'select', 1);
        $this->event('listbox', 'select', [0, 2]);
        $this->event('slider', 'change', 80);
        $this->event('button', 'press');

        $this->assertSame(['c' => 'on', 'r' => '2', 's' => 'y', 'm' => 'C', 'v' => '80'], $values);
        $radios = array_values(array_filter($this->host->nodes, static fn (array $node): bool => isset($node['props']['group'])));
        $this->assertSame([false, true], array_column(array_column($radios, 'props'), 'checked'), 'The other radio of the group is not checked anymore');
    }

    public function testTabGoesThroughTheDocumentThenOut()
    {
        $this->start('<a href="/a">Link</a><input><button>Go</button>', after: new InputWidget());
        $session = $this->page->getSession();
        $this->tui->setFocus($this->page);
        $this->render();
        $this->assertSame('a', $session->getFocusedElement()?->localName);
        $this->assertSame($this->surface, $this->host->focus, 'The document draws the link');

        $this->key('tab');
        $this->assertSame($this->host->find('textfield', static fn (array $props): bool => isset($props['frame'])), $this->host->focus);

        $this->key('tab');
        $this->assertSame($this->host->find('button'), $this->host->focus);

        $this->key('tab');
        $this->assertNotSame($this->page, $this->tui->getFocus());
        $this->assertNull($session->getFocusedElement());

        $this->key('shift+f6');
        $this->assertSame($this->page, $this->tui->getFocus());
        $this->assertSame('button', $session->getFocusedElement()?->localName, 'It comes back where it was');
    }

    public function testTypingInAFieldTheDocumentDraws()
    {
        $this->start('<input style="appearance: none" name="a">');
        $this->tui->setFocus($this->page);
        $this->render();

        $this->host->send(['type' => 'key', 'key' => 'h', 'text' => 'h']);
        $this->host->send(['type' => 'paste', 'text' => "i\n"]);
        $this->render();

        $this->assertStringStartsWith('hi', $this->page->getSession()->getValue($this->element('input')));
    }

    public function testTheCaretOfADrawnFieldIsWhereAnInputMethodComposes()
    {
        $this->start('<input style="appearance: none; font-size: 16px" value="hi">', after: $other = new InputWidget());
        $this->tui->setFocus($other);
        $this->render();
        $carets = fn (): array => array_column(array_filter($this->ops(), static fn (array $op): bool => $op['caret'] ?? false), 'rect');
        $this->assertSame([], $carets());

        $this->tui->setFocus($this->page);
        $this->render();
        $this->key('end');

        $this->assertCount(1, $carets());
        [$x, , $width, $height] = $carets()[0];
        $this->assertSame($this->text('hi')['x'] + 2 * 8, $x, 'After two characters of 8 pixels');
        $this->assertLessThanOrEqual(2, $width);
        $this->assertGreaterThan(10, $height);
    }

    public function testAModalDialogIsDrawnOverTheControlsAndItsOwnAreNative()
    {
        $this->start('<input name="under" value="a" aria-label="Under"><dialog><input name="over" value="b" aria-label="Over"><button>Close</button></dialog>');
        $labels = fn (): array => array_values(array_filter(array_column(array_column($this->host->nodes, 'props'), 'label')));
        $this->assertSame(['Under'], $labels());

        $session = $this->page->getSession();
        $session->showModal($this->element('dialog'));
        $this->render();

        $this->assertSame(['Over'], $labels(), 'What is under the backdrop is drawn with the document');
        $this->assertContains('a', $this->texts());
        $this->control('button');
    }

    #[DataProvider('provideUrls')]
    public function testTheAddressOfALinkHoldsNoControlCharacters(string $url, string $expected)
    {
        $this->assertSame($expected, HtmlWidget::cleanUrl($url));
    }

    public static function provideUrls(): iterable
    {
        yield 'as it is' => ['https://example.com/é?a=b#c%20d', 'https://example.com/é?a=b#c%20d'];
        yield 'lines' => [" https://example.com/\n\trm -rf\r\n ", 'https://example.com/rm%20-rf'];
        yield 'controls' => ["https://example.com/\x1b[31m\x7f\u{9b}\u{2028}", 'https://example.com/%1B[31m%7F%C2%9B%E2%80%A8'];
    }

    public function testADisabledDocumentTakesNothing()
    {
        $this->start('<form><input name="a" value="b"><button>Go</button><button style="background: teal" id="drawn">Drawn</button></form>');
        $submitted = 0;
        $this->page->on(FormSubmitEvent::class, static function () use (&$submitted): void {
            ++$submitted;
        });
        $box = $this->page->getSession()->render()->getBounds($this->element('#drawn'))[0];

        $this->page->setState(HtmlWidget::STATE_DISABLED, true);
        $this->page->invalidate();
        $this->render();

        $this->assertTrue($this->control('textfield')['disabled']);
        $this->assertTrue($this->control('button')['disabled']);
        $this->event('textfield', 'change', 'c');
        $this->event('button', 'press');
        $this->click($box->x + 5, $box->y + 5);
        $this->assertSame(0, $submitted);
        $this->assertSame('b', $this->page->getSession()->getValue($this->element('input')));

        $this->page->setState(HtmlWidget::STATE_DISABLED, false);
        $this->page->invalidate();
        $this->render();
        $this->event('button', 'press');
        $this->click($box->x + 5, $box->y + 5);
        $this->assertSame(2, $submitted);
    }

    public function testAFieldHasItsPlaceholderAlsoWithALabel()
    {
        $this->start('<label>City <input placeholder="Paris"></label>');

        $this->assertSame(['City', 'Paris'], [$this->control('textfield')['label'], $this->control('textfield')['placeholder']]);
    }

    public function testRadioButtonsOfTwoFormsAreTwoGroups()
    {
        $this->start('<form><input type="radio" name="r"><input type="radio" name="r"></form><form><input type="radio" name="r"></form><input type="radio" name="r"><input type="checkbox" name="r">');

        $groups = array_column(array_filter(array_column($this->host->nodes, 'props'), static fn (array $props): bool => isset($props['checked'], $props['frame'])), 'group');

        $this->assertCount(4, $groups, 'A check box has none');
        $this->assertSame($groups[0], $groups[1]);
        $this->assertCount(3, array_unique($groups));
    }

    public function testAClickOnALinkDispatchesIt()
    {
        $this->start('<base href="https://example.com/docs/"><p><a href="page">Link</a> text</p>');
        $links = [];
        $this->page->on(LinkEvent::class, static function (LinkEvent $event) use (&$links): void {
            $links[] = [$event->getHref(), $event->getElement()->localName];
        });

        $this->click(20, 24);
        $this->click(60, 24);
        $this->pointer('press', 20, 24, 'left');
        $this->pointer('release', 60, 24, 'left');

        $this->assertSame([['https://example.com/docs/page', 'a']], $links, 'Once: not next to it, nor with the button released elsewhere');
    }

    public function testTheHostShowsTheCursorOfWhatIsUnderThePointer()
    {
        $this->start('<p><a href="/a">Link</a> text</p>');

        $this->pointer('move', 20, 24);
        $this->pointer('move', 21, 24);
        $this->pointer('move', 60, 24);

        $this->assertSame(['pointer', 'default'], array_column($this->sent('cursor'), 'shape'));
    }

    public function testMovesBetweenTwoFramesAreOne()
    {
        $this->start('<style>p:hover { color: red }</style><p>One</p><p>Two</p>');
        $moves = 0;
        $this->page->getSession()->on('mousemove', static function () use (&$moves): void {
            ++$moves;
        });

        foreach ([10, 12, 14] as $x) {
            $this->host->send($this->pointerMessage('move', $x, 24));
        }
        $this->render();

        $this->assertSame([255, 0, 0, 1], $this->text('One')['color']);
        $this->assertSame([0, 0, 0, 1], $this->text('Two')['color']);
        $this->assertLessThanOrEqual(1, $moves);

        $this->pointer('leave', 0, 0);
        $this->assertSame([0, 0, 0, 1], $this->text('One')['color']);
    }

    public function testAClickDoesNotScrollToTheFirstLink()
    {
        $this->start('<a href="/a">Top</a><div style="height: 2000px"></div><p>End');
        $this->pointer('wheel', 20, 20, dy: 500);
        $drawn = $this->texts();

        $this->host->send(['type' => 'event', 'node' => $this->surface, 'name' => 'focus']);
        $this->render();
        $this->click(20, 100);

        $this->assertSame($drawn, $this->texts());
        $this->assertNull($this->page->getSession()->getFocusedElement());
        $this->assertSame($this->page, $this->tui->getFocus());
    }

    public function testAPointerEventComesFirstAndStopsTheClick()
    {
        $this->start('<p><a href="/a">Link</a></p>');
        $positions = [];
        $this->tui->addListener(static function (PointerEvent $event) use (&$positions): void {
            $positions[] = [$event->getX(), $event->getY()];
            $event->stopPropagation();
        });
        $this->page->on(LinkEvent::class, fn () => $this->fail('The link is not followed.'));

        $this->click(20.5, 24);

        $this->assertSame([[20.5, 24.0], [20.5, 24.0]], $positions);
    }

    public function testTheRightButtonOffersWhatABrowserDoes()
    {
        $this->start('<p><a href="/a">Link</a></p><input style="appearance: none; width: 100px">');
        $links = [];
        $this->page->on(LinkEvent::class, static function (LinkEvent $event) use (&$links): void {
            $links[] = $event->getHref();
        });
        $widgets = [];
        $this->tui->addListener(static function (ContextMenuEvent $event) use (&$widgets): void {
            $widgets[] = $event->getWidget();
        });

        $this->pointer('press', 20, 24, 'right');
        $this->assertSame(['Open Link', 'Copy Link Address'], array_column($this->sent('contextmenu')[0]['items'], 'label'));
        $this->host->send(['type' => 'contextmenu-select', 'id' => '1:1']);
        $this->assertSame(['/a'], $links);

        $this->pointer('press', 20, 24, 'right');
        $this->host->send(['type' => 'contextmenu-select', 'id' => '2:2']);
        $this->render();
        $this->assertSame(['/a'], array_column($this->sent('clipboard'), 'text'));

        $bounds = $this->page->getSession()->render()->getBounds($this->element('input'))[0];
        $this->pointer('press', $bounds->x + 5, $bounds->y + 5, 'right');
        $this->assertSame([['id' => '3:1', 'label' => 'Paste', 'role' => 'paste']], $this->sent('contextmenu')[2]['items']);
        $this->assertSame([$this->page, $this->page, $this->page], $widgets);
    }

    public function testImagesAreSentOnce()
    {
        $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
        $this->start('<img src="data:image/png;base64,'.$png.'" width="20" height="10"><img src="data:image/png;base64,'.$png.'" width="5" height="5"><p id="p">');

        $resources = $this->sent('resource');
        $this->assertCount(1, $resources);
        $this->assertSame(['image/png', $png], [$resources[0]['mime'], $resources[0]['data']]);
        $images = array_values(array_filter($this->ops(), static fn (array $op): bool => 'image' === $op['o']));
        $this->assertSame([$resources[0]['id'], $resources[0]['id']], array_column($images, 'image'));
        $patch = array_search('patch', array_reverse(array_column($this->host->received, 'type'), true), true);
        $this->assertLessThan($patch, array_search('resource', array_column($this->host->received, 'type'), true), 'The host has it before it draws it');

        $this->element('#p')->textContent = 'More';
        $this->page->getSession()->invalidate();
        $this->render();
        $this->assertCount(1, $this->sent('resource'));
    }

    public function testADocumentTakenOutAndPutBackIsDrawnAgain()
    {
        $this->start('<p>Hi <input value="a">');
        $this->tui->remove($this->page);
        $this->render();
        $this->assertNull($this->host->find('surface'));

        $this->tui->add($this->page);
        $this->render();
        $this->surface = $this->host->find('surface');
        $this->assertSame([], $this->ops());
        $this->resize(400, 300);

        $this->assertContains('Hi ', $this->texts());
        $this->assertSame('a', $this->control('textfield')['value']);
    }

    public function testSubscriptsAndSuperscriptsMoveLikeInBrowsers()
    {
        $this->start('<style>body{margin:0;font:15px/40px serif}sub,sup{font-size:15px}</style><div>a<sub>b</sub><sup>c</sup></div>');

        $this->assertEqualsWithDelta(4, $this->text('b')['y'] - $this->text('a')['y'], .01);
        $this->assertEqualsWithDelta(-6, $this->text('c')['y'] - $this->text('a')['y'], .01);
    }

    /**
     * @param array{int, int}|null $size
     * @param list<string>         $capabilities
     */
    private function start(string $html, ?array $size = [400, 300], array $capabilities = self::CAPABILITIES, string $appearance = 'light', ?InputWidget $after = null): void
    {
        $this->host = new HostStub(['capabilities' => $capabilities, 'appearance' => $appearance, 'scale' => 1] + HostStub::HELLO);
        $this->app = new Application(connection: $this->host->connection);
        $this->tui = $this->app->getTui();
        $this->page = HtmlWidget::fromString('<!DOCTYPE html>'.$html);
        $this->tui->add($this->page);
        if (null !== $after) {
            $this->tui->add($after);
        }
        $this->tui->start();
        $this->render();
        $this->surface = $this->host->find('surface') ?? 0;
        if (null !== $size) {
            $this->resize(...$size);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function render(): array
    {
        $this->tui->requestRender();
        $this->tui->processRender();

        return $this->host->receive();
    }

    private function resize(int $width, int $height): void
    {
        $this->host->send(['type' => 'surface', 'node' => $this->surface, 'width' => $width, 'height' => $height]);
        $this->render();
    }

    private function element(string $selector): \Dom\Element
    {
        return $this->page->getSession()->getDocument()->querySelector($selector);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function ops(): array
    {
        return $this->host->nodes[$this->surface]['props']['ops'];
    }

    /**
     * @return list<string>
     */
    private function texts(): array
    {
        return array_column(array_filter($this->ops(), static fn (array $op): bool => 'text' === $op['o']), 'text');
    }

    /**
     * @return array<string, mixed>
     */
    private function text(string $text): array
    {
        return array_find($this->ops(), static fn (array $op): bool => 'text' === $op['o'] && $text === $op['text']) ?? $this->fail(\sprintf('"%s" is not drawn.', $text));
    }

    /**
     * @return array<string, mixed>
     */
    private function control(string $kind): array
    {
        return $this->host->nodes[$this->host->find($kind) ?? $this->fail(\sprintf('There is no %s.', $kind))]['props'];
    }

    private function event(string $kind, string $name, mixed $value = null, ?callable $filter = null): void
    {
        $node = $this->host->find($kind, $filter) ?? $this->fail(\sprintf('There is no %s.', $kind));
        $this->host->send(['type' => 'event', 'node' => $node, 'name' => $name] + (null === $value ? [] : ['value' => $value]));
        $this->render();
    }

    private function key(string $key): void
    {
        $this->host->send(['type' => 'key', 'key' => $key]);
        $this->render();
    }

    private function click(float $x, float $y): void
    {
        $this->pointer('press', $x, $y, 'left');
        $this->pointer('release', $x, $y, 'left');
    }

    private function pointer(string $action, float $x, float $y, ?string $button = null, float $dy = 0): void
    {
        $this->host->send($this->pointerMessage($action, $x, $y, $button, $dy));
        $this->render();
    }

    /**
     * @return array<string, mixed>
     */
    private function pointerMessage(string $action, float $x, float $y, ?string $button = null, float $dy = 0): array
    {
        return ['type' => 'pointer', 'node' => $this->surface, 'action' => $action, 'row' => (int) ($y / 16), 'column' => (int) ($x / 8), 'x' => $x, 'y' => $y, 'button' => $button, 'modifiers' => []]
            + ('wheel' === $action ? ['rows' => 0, 'columns' => 0, 'dx' => 0, 'dy' => $dy] : []);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function sent(string $type): array
    {
        return array_values(array_filter($this->host->received, static fn (array $message): bool => $type === $message['type']));
    }
}
