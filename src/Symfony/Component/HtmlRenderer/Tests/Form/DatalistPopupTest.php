<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Form;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Event\DocumentEvent;
use Symfony\Component\HtmlRenderer\Event\KeyboardEvent;
use Symfony\Component\HtmlRenderer\Event\PointerEvent;
use Symfony\Component\HtmlRenderer\Form\Datalist;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingResult;

final class DatalistPopupTest extends TestCase
{
    private const PAGE = '<!doctype html><style>html,body,p{margin:0}</style><label for="city">City</label><input id="city" list="cities" style="border:1px solid;max-width:24ch"><datalist id="cities"><option>Paris</option><option>Lyon</option><option>Lille</option></datalist><p>ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz</p>';

    #[DataProvider('provideTextInputTypes')]
    public function testTextInputTypeFallbackSupportsSuggestions(?string $type)
    {
        $session = new HtmlRenderer()->createSession(self::PAGE, new RenderingContext(400, 300));
        $input = $session->getDocument()->getElementById('city');
        if (null !== $type) {
            $input->setAttribute('type', $type);
        }
        $session->focus($input);
        $session->key(new KeyboardEvent('l', 'l'));

        self::assertSame('yon', $session->getCompletion($input));
        self::assertContains('Lyon', self::texts($session->render()));
        $session->key(new KeyboardEvent('ArrowRight'));
        self::assertSame('lyon', $session->getValue($input));
    }

    public static function provideTextInputTypes(): iterable
    {
        yield 'missing' => [null];
        yield 'text' => ['text'];
        yield 'empty' => [''];
        yield 'unknown' => ['unknown'];
        yield 'whitespace padded' => [' text '];
    }

    public function testFileInputsDoNotUseDatalistSuggestions()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><input type="file" list="choices"><datalist id="choices"><option>Lyon</option></datalist>');
        $input = $document->querySelector('input');

        self::assertFalse(Datalist::hasSource($input));
        self::assertSame([], Datalist::matches($input, 'l'));
        self::assertNull(Datalist::completion($input, 'l'));
    }

    public function testFileInputsAcceptExplicitHostSuggestions()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><input type="file" list="choices"><datalist id="choices"><option>listed.txt</option></datalist>');
        $input = $document->querySelector('input');

        self::assertTrue(Datalist::hasSource($input, ['local.txt']));
        self::assertSame(['local.txt'], Datalist::matches($input, 'lo', ['local.txt']));
        self::assertSame('cal.txt', Datalist::completion($input, 'lo', ['local.txt']));
        self::assertTrue(Datalist::hasSource($input, []));
        self::assertSame([], Datalist::matches($input, 'lo', []));
        self::assertNull(Datalist::completion($input, 'lo', []));
    }

    public function testTypingShowsMatchingChoicesInTheDocumentDisplayList()
    {
        $session = new HtmlRenderer()->createSession(self::PAGE, new RenderingContext(400, 300));
        $input = $session->getDocument()->getElementById('city');
        $session->focus($input);
        $session->key(new KeyboardEvent('l', 'l'));
        $texts = array_column($session->render()->getDisplayList()->getOperations(), 'text');
        self::assertContains('Lyon', $texts);
        self::assertContains('Lille', $texts);
        self::assertNotContains('Paris', $texts);
        self::assertSame('l', $session->getValue($input));
    }

    public function testKeyboardChoiceChangesTheValueWithoutMovingFocus()
    {
        $session = new HtmlRenderer()->createSession(self::PAGE, new RenderingContext(400, 300));
        $input = $session->getDocument()->getElementById('city');
        $session->focus($input);
        $session->key(new KeyboardEvent('l', 'l'));
        $session->key(new KeyboardEvent('ArrowDown'));
        $session->key(new KeyboardEvent('Enter'));
        self::assertSame('Lille', $session->getValue($input));
        self::assertSame($input, $session->getFocusedElement());
        self::assertSame([], $session->render()->getBounds($input, 'picker'));
    }

    public function testMatchingUsesSubstringsWithoutBlankDuplicateOrExactCurrentChoices()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><input id="i" list="l"><datalist id="l"><option>Lyon</option><option>Lyon</option><option>Boulogne</option><option> </option><option>l</option><option>Paris</option></datalist>', new RenderingContext(400, 300));
        $input = $session->getDocument()->getElementById('i');
        $session->focus($input);
        $session->key(new KeyboardEvent('l', 'l'));
        $texts = self::texts($session->render());
        self::assertCount(1, array_filter($texts, static fn (string $text): bool => 'Lyon' === $text));
        self::assertContains('Boulogne', $texts);
        self::assertNotContains('Paris', $texts);
        self::assertSame('yon', $session->getCompletion($input));
        $session->setSuggestions($input, []);
        self::assertSame([], $session->render()->getBounds($input, 'picker'));
        $session->setSuggestions($input, null);
        $session->showPicker($input);
        self::assertContains('Lyon', self::texts($session->render()));
    }

    public function testSuggestionArraysOwnValidatedScalarValues()
    {
        $session = new HtmlRenderer()->createSession('<input id="i">', new RenderingContext(400, 300));
        $input = $session->getDocument()->getElementById('i');
        $value = 'Lyon';
        $session->setSuggestions($input, [&$value]);
        $value = 'Paris';
        $session->setValue($input, 'l');
        self::assertSame('yon', $session->getCompletion($input));
    }

    public function testChoiceDispatchesInputAndChangeOnceWithoutSubmitting()
    {
        $session = new HtmlRenderer()->createSession('<form>'.substr(self::PAGE, strpos(self::PAGE, '<label')).'<button>Submit</button></form>', new RenderingContext(400, 300));
        $input = $session->getDocument()->getElementById('city');
        $events = [];
        foreach (['input', 'change', 'submit'] as $type) {
            $session->on($type, static function (DocumentEvent $event) use (&$events): void { $events[] = $event->type; });
        }
        $session->focus($input);
        $session->key(new KeyboardEvent('l', 'l'));
        $events = [];
        $session->key(new KeyboardEvent('ArrowDown'));
        self::assertNull($session->key(new KeyboardEvent('Enter')));
        self::assertSame(['input', 'change'], $events);
        self::assertSame('Lille', $session->getValue($input));
        self::assertSame($input, $session->getFocusedElement());
    }

    public function testPointerChoiceDoesNotMoveTheEditorCaretBeforeCommit()
    {
        $session = new HtmlRenderer()->createSession(self::PAGE, new RenderingContext(400, 300));
        $input = $session->getDocument()->getElementById('city');
        $session->focus($input);
        $session->key(new KeyboardEvent('l', 'l'));
        [$x, $y] = self::choicePoint($session->render(), 'Lille');
        $session->handlePointer(new PointerEvent('down', $x, $y));
        self::assertSame([1, 1], $session->getTextSelection($input));
        self::assertSame($input, $session->getFocusedElement());
        self::assertNull($session->handlePointer(new PointerEvent('up', $x, $y)));
        self::assertSame('Lille', $session->getValue($input));
        self::assertSame([5, 5], $session->getTextSelection($input));
    }

    public function testEscapeBlurAndOutsidePointerDismissUntilAnotherEdit()
    {
        $session = new HtmlRenderer()->createSession(self::PAGE.'<input id="other">', new RenderingContext(400, 300));
        $input = $session->getDocument()->getElementById('city');
        $session->focus($input);
        $session->key(new KeyboardEvent('l', 'l'));
        self::assertNotEmpty($session->render()->getBounds($input, 'picker'));
        $session->key(new KeyboardEvent('Escape'));
        self::assertSame([], $session->render()->getBounds($input, 'picker'));
        $session->key(new KeyboardEvent('y', 'y'));
        self::assertNotEmpty($session->render()->getBounds($input, 'picker'));
        $session->focus($session->getDocument()->getElementById('other'));
        self::assertSame([], $session->render()->getBounds($input, 'picker'));
        $session->showPicker($input);
        $session->handlePointer(new PointerEvent('down', 390, 290));
        self::assertSame([], $session->render()->getBounds($input, 'picker'));
    }

    public function testChangedSourceCannotTurnAnOldChoiceIntoADifferentValueOrSubmission()
    {
        $session = new HtmlRenderer()->createSession('<form>'.substr(self::PAGE, strpos(self::PAGE, '<label')).'<button>Submit</button></form>', new RenderingContext(400, 300));
        $input = $session->getDocument()->getElementById('city');
        $session->focus($input);
        $session->key(new KeyboardEvent('l', 'l'));
        $session->key(new KeyboardEvent('ArrowDown'));
        $session->on('keydown', static function (DocumentEvent $event) use ($session): void {
            if ('Enter' === $event->data['key']->key) {
                $session->getDocument()->getElementById('cities')->innerHTML = '<option>Lyon</option>';
            }
        }, $input);
        self::assertNull($session->key(new KeyboardEvent('Enter')));
        self::assertSame('l', $session->getValue($input));
        self::assertSame([], $session->render()->getBounds($input, 'picker'));
    }

    public function testNumberSteppingStaysIndependentUntilItsPickerOpens()
    {
        $session = new HtmlRenderer()->createSession('<input id="i" type="number" value="1" list="l"><datalist id="l"><option>20</option><option>30</option></datalist>', new RenderingContext(400, 300));
        $input = $session->getDocument()->getElementById('i');
        $session->focus($input);
        $session->key(new KeyboardEvent('ArrowDown'));
        self::assertSame('0', $session->getValue($input));
        self::assertSame([], $session->render()->getBounds($input, 'picker'));
        $session->key(new KeyboardEvent('ArrowDown', null, false, false, true));
        self::assertContains('20', self::texts($session->render()));
        $session->key(new KeyboardEvent('ArrowDown'));
        $session->key(new KeyboardEvent('Enter'));
        self::assertSame('30', $session->getValue($input));
    }

    public function testSourceListsCanContainMoreThanTheOverrideArrayLimit()
    {
        $options = implode('', array_map(static fn (int $index): string => '<option>item'.$index.'</option>', range(0, 2000)));
        $session = new HtmlRenderer()->createSession('<input id="i" list="l"><datalist id="l">'.$options.'</datalist>', new RenderingContext(400, 300));
        $input = $session->getDocument()->getElementById('i');
        $session->showPicker($input);
        self::assertContains('item2000', self::texts($session->render()));
        self::assertSame($input, $session->getFocusedElement());
    }

    public function testReadonlyDisabledAndInertMutationsCloseAnOpenPicker()
    {
        foreach (['readonly', 'disabled', 'inert'] as $attribute) {
            $session = new HtmlRenderer()->createSession(self::PAGE, new RenderingContext(400, 300));
            $input = $session->getDocument()->getElementById('city');
            $session->focus($input);
            $session->key(new KeyboardEvent('l', 'l'));
            self::assertNotEmpty($session->render()->getBounds($input, 'picker'));
            $input->setAttribute($attribute, '');
            self::assertSame([], $session->render()->getBounds($input, 'picker'), $attribute);
            self::assertSame('l', $session->getValue($input));
        }
    }

    public function testModalOwnershipUsesTheInputRatherThanItsExternalOptions()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><dialog id="d"><input id="i" list="l"></dialog><datalist id="l"><option>Lyon</option><option>Lille</option></datalist>', new RenderingContext(400, 300));
        $input = $session->getDocument()->getElementById('i');
        $session->showModal($session->getDocument()->getElementById('d'));
        $session->key(new KeyboardEvent('l', 'l'));
        [$x, $y] = self::choicePoint($session->render(), 'Lyon');
        self::assertSame($input, $session->render()->hitTest($x, $y));
        $session->pointer($x, $y, true);
        self::assertSame('Lyon', $session->getValue($input));
        self::assertSame($input, $session->getFocusedElement());
    }

    public function testListResolutionStaysInTheInputShadowTreeScope()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><datalist id="l"><option>London</option></datalist><x-card><template shadowrootmode="open"><input id="i" list="l"><datalist id="l"><option>Lyon</option></datalist></template></x-card>', new RenderingContext(400, 300));
        $input = null;
        foreach ($session->getComposedElements() as [$element]) {
            if ('i' === $element->id) {
                $input = $element;
            }
        }
        self::assertInstanceOf(\Dom\Element::class, $input);
        $session->focus($input);
        $session->key(new KeyboardEvent('l', 'l'));
        self::assertContains('Lyon', self::texts($session->render()));
        self::assertNotContains('London', self::texts($session->render()));
    }

    public function testKeyboardNavigationRevealsAnActiveChoiceInsideTheExistingPickerScrollPort()
    {
        $options = implode('', array_map(static fn (int $index): string => '<option>item'.$index.'</option>', range(0, 19)));
        $session = new HtmlRenderer()->createSession('<!doctype html><style>html,body{margin:0}input{line-height:16px;padding:0;border:0}</style><input id="i" list="l"><datalist id="l">'.$options.'</datalist>', new RenderingContext(400, 120));
        $input = $session->getDocument()->getElementById('i');
        $session->showPicker($input);
        for ($index = 0; $index < 18; ++$index) {
            $session->key(new KeyboardEvent('ArrowDown'));
        }
        $result = $session->render();
        self::assertGreaterThan(0, $result->getScrollGeometry($input, 'picker')->offsetY);
        [$x, $y] = self::choicePoint($result, 'item18');
        self::assertSame('item18', $result->getHitWitness($x, $y)['suggestion'] ?? null);
        $session->key(new KeyboardEvent('Enter'));
        self::assertSame('item18', $session->getValue($input));
    }

    public function testReentrantPointerAndInputListenersCannotCommitAnObsoleteChoice()
    {
        $session = new HtmlRenderer()->createSession(self::PAGE, new RenderingContext(400, 300));
        $input = $session->getDocument()->getElementById('city');
        $session->focus($input);
        $session->key(new KeyboardEvent('l', 'l'));
        [$x, $y] = self::choicePoint($session->render(), 'Lille');
        $changes = 0;
        $session->on('change', static function () use (&$changes): void { ++$changes; }, $input);
        $session->on('pointerdown', static function () use ($session): void {
            $session->getDocument()->getElementById('cities')->innerHTML = '<option>Lyon</option>';
        }, $input);
        $session->handlePointer(new PointerEvent('down', $x, $y));
        $session->handlePointer(new PointerEvent('up', $x, $y));
        self::assertSame('l', $session->getValue($input));
        self::assertSame(0, $changes);
    }

    public function testInputListenerDetachmentPreventsAFollowingChangeEvent()
    {
        $session = new HtmlRenderer()->createSession(self::PAGE, new RenderingContext(400, 300));
        $input = $session->getDocument()->getElementById('city');
        $session->focus($input);
        $session->key(new KeyboardEvent('l', 'l'));
        $changes = 0;
        $session->on('change', static function () use (&$changes): void { ++$changes; }, $input);
        $session->on('input', static function () use ($input): void { $input->remove(); }, $input);
        $session->key(new KeyboardEvent('Enter'));
        self::assertSame(0, $changes);
        self::assertNull($session->getFocusedElement());
        self::assertSame([], $session->render()->getBounds($input));
    }

    public function testWheelUsesThePickerPortAndHonorsCancellationAndSourceMutation()
    {
        $options = implode('', array_map(static fn (int $index): string => '<option>item'.$index.'</option>', range(0, 19)));
        $session = new HtmlRenderer()->createSession('<!doctype html><style>html,body{margin:0}input{line-height:16px;padding:0;border:0}</style><input id="i" list="l"><datalist id="l">'.$options.'</datalist>', new RenderingContext(400, 120));
        $input = $session->getDocument()->getElementById('i');
        $session->showPicker($input);
        [$x, $y] = self::choicePoint($session->render(), 'item0');
        self::assertTrue($session->handleWheel(new \Symfony\Component\HtmlRenderer\Event\WheelEvent($x, $y, 0, 32)));
        self::assertSame(32.0, $session->render()->getScrollGeometry($input, 'picker')->offsetY);
        [$x, $y] = self::choicePoint($session->render(), 'item2');
        $cancel = $session->on('wheel', static function (DocumentEvent $event): void { $event->preventDefault(); }, $input);
        self::assertFalse($session->handleWheel(new \Symfony\Component\HtmlRenderer\Event\WheelEvent($x, $y, 0, 32)));
        self::assertSame(32.0, $session->render()->getScrollGeometry($input, 'picker')->offsetY);
        $cancel();
        $session->on('wheel', static function () use ($session): void { $session->getDocument()->getElementById('l')->remove(); }, $input);
        $session->handleWheel(new \Symfony\Component\HtmlRenderer\Event\WheelEvent($x, $y, 0, 32));
        self::assertSame([], $session->render()->getBounds($input, 'picker'));
    }

    public function testWheelRemainderChainsToTheContainingScrollerAtThePickerBoundary()
    {
        $options = implode('', array_map(static fn (int $index): string => '<option>item'.$index.'</option>', range(0, 19)));
        $session = new HtmlRenderer()->createSession('<!doctype html><style>html,body{margin:0}input{line-height:16px;padding:0;border:0}</style><div id="scroller" style="height:80px;overflow:auto"><input id="i" list="l"><datalist id="l">'.$options.'</datalist><p style="height:500px">After</p></div>', new RenderingContext(400, 120));
        $input = $session->getDocument()->getElementById('i');
        $session->showPicker($input);
        for ($index = 0; $index < 19; ++$index) {
            $session->key(new KeyboardEvent('ArrowDown'));
        }
        $result = $session->render();
        self::assertSame($result->getScrollGeometry($input, 'picker')->maxY, $result->getScrollGeometry($input, 'picker')->offsetY);
        [$x, $y] = self::choicePoint($result, 'item19');
        self::assertTrue($session->handleWheel(new \Symfony\Component\HtmlRenderer\Event\WheelEvent($x, $y, 0, 16)));
        self::assertGreaterThan(0, $session->render()->getScrollGeometry($session->getDocument()->getElementById('scroller'))->offsetY);
    }

    private static function texts(RenderingResult $result): array
    {
        return array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']), 'text');
    }

    private static function choicePoint(RenderingResult $result, string $value): array
    {
        foreach ($result->getDisplayList()->getOperations() as $operation) {
            if ('text' === $operation['type'] && $value === $operation['text']) {
                return [$operation['x'] + 1, $operation['y'] + 1];
            }
        }
        self::fail('The suggestion must be painted before a pointer can choose it.');
    }
}
