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
use Symfony\Component\HtmlRenderer\Event\KeyboardEvent;
use Symfony\Component\HtmlRenderer\Event\PointerEvent;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class CssInertInteractionTest extends TestCase
{
    #[DataProvider('blockingStyles')]
    public function testFreshComputedInertPreventsNewFocusAndPointerActivation(string $style, bool $managed)
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>body{margin:0}'.$style.'</style><div id="wrap"><input id="box" type="checkbox" style="interactivity:auto"></div><button id="ok">OK</button>', new RenderingContext(320, 160));
        $document = $session->getDocument();
        $wrap = $document->getElementById('wrap');
        $box = $document->getElementById('box');
        $source = $document->saveHtml();
        if ($managed) {
            $session->setState($wrap, 'loading', true);
        }
        $result = $session->render();
        $this->assertSame('inert', $result->getComputedStyle($wrap)['interactivity'] ?? null);
        $this->assertSame('auto', $result->getComputedStyle($box)['interactivity'] ?? null);
        $bounds = $result->getBounds($box)[0];
        $this->assertNotSame($box, $result->getElementAt($bounds->x + $bounds->width / 2, $bounds->y + $bounds->height / 2));
        $session->handlePointer(new PointerEvent('down', $bounds->x + $bounds->width / 2, $bounds->y + $bounds->height / 2));
        $session->handlePointer(new PointerEvent('up', $bounds->x + $bounds->width / 2, $bounds->y + $bounds->height / 2));
        $this->assertFalse($session->isChecked($box));
        $this->assertTrue($session->focusNext(false, false));
        $this->assertSame('ok', $session->getFocusedElement()->id);
        $this->assertSame($source, $document->saveHtml());
        $this->expectException(\InvalidArgumentException::class);
        $session->focus($box);
    }

    public static function blockingStyles(): iterable
    {
        yield 'inherited' => ['#wrap{interactivity:inert}', false];
        yield 'variable' => ['#wrap{--mode:inert;interactivity:var(--mode)}', false];
        yield 'managed state' => ['#wrap:loading{interactivity:inert}', true];
    }

    public function testClassMutationIsFreshForNewFocusButDoesNotPurgeFocusDuringQueries()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>.blocked{interactivity:inert}</style><div id="wrap"><button id="save">Save</button></div>', new RenderingContext(320, 160));
        $wrap = $session->getDocument()->getElementById('wrap');
        $save = $session->getDocument()->getElementById('save');
        $session->focus($save);
        $wrap->className = 'blocked';
        $beforeRender = $session->getFocusedElement();
        $session->render();
        $this->assertSame([$save, $save], [$beforeRender, $session->getFocusedElement()]);
        $events = [];
        foreach (['blur', 'keydown', 'click'] as $type) {
            $session->on($type, static function () use (&$events, $type): void { $events[] = $type; }, $save);
        }
        $session->handleKey(new KeyboardEvent('Enter'));
        $this->assertNull($session->getFocusedElement());
        $this->assertSame(['blur'], $events);
    }

    public function testNewFocusRejectsMutatedCssBeforeNotifyingFocusListeners()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>.blocked{interactivity:inert}</style><div id="wrap"><button id="save">Save</button></div>', new RenderingContext(320, 160));
        $save = $session->getDocument()->getElementById('save');
        $session->render();
        $session->getDocument()->getElementById('wrap')->className = 'blocked';
        $focusEvents = 0;
        $session->on('focus', static function () use (&$focusEvents): void { ++$focusEvents; }, $save);
        try {
            $session->focus($save);
            $this->fail('Computed inert must reject a new focus.');
        } catch (\InvalidArgumentException) {
            $this->assertNull($session->getFocusedElement());
            $this->assertSame(0, $focusEvents);
        }
    }

    public function testFocusHandlerThatMakesItsOwnTargetInertCausesBlur()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>.blocked{interactivity:inert}</style><div id="wrap"><button id="save">Save</button></div>', new RenderingContext(320, 160));
        $save = $session->getDocument()->getElementById('save');
        $wrap = $session->getDocument()->getElementById('wrap');
        $events = [];
        $session->on('focus', static function () use (&$events, $wrap): void {
            $events[] = 'focus';
            $wrap->className = 'blocked';
        }, $save);
        $session->on('blur', static function () use (&$events): void { $events[] = 'blur'; }, $save);
        $session->focus($save);
        $this->assertNull($session->getFocusedElement());
        $this->assertSame(['focus', 'blur'], $events);
    }

    public function testSemanticActivationUsesTheExistingUserActionInertPolicy()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>#wrap{interactivity:inert}</style><div id="wrap"><input id="box" type="checkbox"></div>', new RenderingContext(320, 160));
        $box = $session->getDocument()->getElementById('box');
        $clicks = 0;
        $session->on('click', static function () use (&$clicks): void { ++$clicks; }, $box);
        $session->activate($box);
        $this->assertFalse($session->isChecked($box));
        $this->assertSame(0, $clicks);
    }

    public function testDirectUserInputRevalidatesCssWithoutChangingProgrammaticSetValue()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>.blocked{interactivity:inert}</style><div id="wrap"><input id="text" value="old"></div>', new RenderingContext(320, 160));
        $text = $session->getDocument()->getElementById('text');
        $session->focus($text);
        $session->getDocument()->getElementById('wrap')->className = 'blocked';
        $session->handleTextInput('new');
        $this->assertSame('old', $session->getValue($text));
        $this->assertNull($session->getFocusedElement());
        $session->setValue($text, 'programmatic');
        $this->assertSame('programmatic', $session->getValue($text));
    }

    public function testClickHandlerInertMutationKeepsTheExistingAttributeInertPolicy()
    {
        $actual = [];
        foreach ([false, true] as $css) {
            $session = (new HtmlRenderer())->createSession('<!doctype html><style>.blocked{interactivity:inert}</style><div id="wrap"><input id="box" type="checkbox"></div>', new RenderingContext(320, 160));
            $box = $session->getDocument()->getElementById('box');
            $wrap = $session->getDocument()->getElementById('wrap');
            $events = [];
            $session->on('click', static function () use ($css, $wrap, &$events): void {
                $events[] = 'click';
                $css ? $wrap->className = 'blocked' : $wrap->setAttribute('inert', '');
            }, $box);
            foreach (['input', 'change'] as $type) {
                $session->on($type, static function () use (&$events, $type): void { $events[] = $type; }, $box);
            }
            $session->activate($box);
            $actual[] = [$session->isChecked($box), $session->getFocusedElement()?->id, $events];
        }
        $this->assertSame([true, null, ['click', 'input', 'change']], $actual[0]);
        $this->assertSame($actual[0], $actual[1]);
    }

    public function testPostKeydownRenderingCannotCaptureTheOldFocusedSource()
    {
        $measurer = new CssInertTextMeasurer();
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>button:active{--active:yes}</style><button id="save">Save</button><button id="other">Other</button>', new RenderingContext(320, 160, $measurer));
        $save = $session->getDocument()->getElementById('save');
        $other = $session->getDocument()->getElementById('other');
        $session->focus($save);
        $session->on('keydown', static function () use ($session, $other, $measurer): void {
            $measurer->mutate = static function () use ($session, $other): void { $session->focus($other); };
            $session->invalidate();
        }, $save);
        $session->handleKey(new KeyboardEvent('Space', null, false, false, false, false, 'down'));
        $this->assertSame($other, $session->getFocusedElement());
        $this->assertArrayNotHasKey('--active', $session->render()->getComputedStyle($save));
    }

    #[DataProvider('providerMutations')]
    public function testPostClickRenderingCannotReuseDetachedOrDisabledSources(string $mutation)
    {
        $measurer = new CssInertTextMeasurer();
        $session = (new HtmlRenderer())->createSession('<!doctype html><button id="save">Save</button>', new RenderingContext(320, 160, $measurer));
        $save = $session->getDocument()->getElementById('save');
        $session->focus($save);
        $session->on('click', static function () use ($session, $save, $measurer, $mutation): void {
            $measurer->mutate = static function () use ($save, $mutation): void { 'detach' === $mutation ? $save->remove() : $save->setAttribute('disabled', ''); };
            $session->invalidate();
        }, $save);
        $session->activate($save);
        $this->assertNull($session->getFocusedElement());
    }

    public static function providerMutations(): iterable
    {
        yield 'detach' => ['detach'];
        yield 'disable' => ['disable'];
    }

    public function testShadowAndSlottedChildrenCannotEscapeTheComposedInertHost()
    {
        $session = (new HtmlRenderer())->createSession(
            '<!doctype html><style>user-card{display:block;interactivity:inert}</style><user-card id="host">'
            .'<template shadowrootmode="open"><button id="shadow" style="interactivity:auto">Shadow</button><slot>'
            .'</slot></template><button id="light" style="interactivity:auto">Light</button></user-card>'
            .'<button id="ok">OK</button>',
            new RenderingContext(320, 160),
        );
        $source = $session->getDocument()->saveHtml();
        $result = $session->render();
        $children = [];
        foreach ($session->getComposedElements() as [$element]) {
            if (\in_array($element->id, ['shadow', 'light'], true)) {
                $children[] = $element;
            }
        }
        $this->assertCount(2, $children);
        foreach ($children as $child) {
            $this->assertSame('auto', $result->getComputedStyle($child)['interactivity'] ?? null);
            $bounds = $result->getBounds($child)[0];
            $this->assertNotSame($child, $result->getElementAt($bounds->x + $bounds->width / 2, $bounds->y + $bounds->height / 2));
        }
        $this->assertTrue($session->focusNext(false, false));
        $this->assertSame('ok', $session->getFocusedElement()->id);
        $this->assertSame($source, $session->getDocument()->saveHtml());
        $session->getDocument()->getElementById('host')->setAttribute('style', 'interactivity:auto');
        $session->focus($children[0]);
        $this->assertSame($children[0], $session->getFocusedElement());
    }

    public function testColdFocusLetsMeasurementQueriesObserveTheUnfocusedAndFocusedFrames()
    {
        $measurer = new class implements TextMeasurerInterface {
            public ?\WeakReference $owner = null;
            public array $seen = [];

            public function measure(string $text, FontStyle $font): TextMetrics
            {
                $this->seen[] = $this->owner?->get()?->getFocusedElement()?->id;

                return new MonospaceTextMeasurer()->measure($text, $font);
            }
        };
        $session = (new HtmlRenderer())->createSession('<!doctype html><button id="save">Save</button>', new RenderingContext(320, 160, $measurer));
        $measurer->owner = \WeakReference::create($session);
        $save = $session->getDocument()->getElementById('save');
        $session->focus($save);
        $this->assertContains(null, $measurer->seen);
        $this->assertContains('save', $measurer->seen);
        $this->assertSame($save, $session->getFocusedElement());
    }

    #[DataProvider('keywordTokens')]
    public function testUsedInertKeywordKeepsCssEscapeAndWhitespaceRules(string $value, bool $blocked)
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><div id="wrap"><button id="box">B</button></div>', new RenderingContext(320, 160, null, null, null, null, [], '#wrap{interactivity:'.$value.'}'));
        $box = $session->getDocument()->getElementById('box');
        $result = $session->render();
        $bounds = $result->getBounds($box)[0];
        $this->assertSame(!$blocked, $result->getElementAt($bounds->x + $bounds->width / 2, $bounds->y + $bounds->height / 2) === $box);
        try {
            $session->focus($box);
            $this->assertFalse($blocked);
            $this->assertSame($box, $session->getFocusedElement());
        } catch (\InvalidArgumentException) {
            $this->assertTrue($blocked);
            $this->assertNull($session->getFocusedElement());
        }
    }

    public static function keywordTokens(): iterable
    {
        yield 'mixed case' => ['InErT', true];
        yield 'comments around' => ['/*a*/inert/*b*/', true];
        yield 'hex escape' => ['\\69nert', true];
        yield 'hex space' => ['\\69 nert', true];
        yield 'hex CRLF in raw stylesheet' => ["\\69\r\nnert", true];
        yield 'hex VT and space' => ["\\69\v nert", false];
        yield 'hex VT' => ["\\69\vnert", false];
        yield 'escaped leading space' => ['\\ inert', false];
        yield 'escaped trailing space' => ['inert\\ ', false];
        yield 'escaped NUL' => ['\\0 inert', false];
        yield 'escaped newline' => ["\\\ninert", false];
    }

    public function testInvalidActivationCoordinatesDoNotEnterMeasurementCallbacks()
    {
        foreach ([
            ['<button id="save">Save</button>', true],
            ['<button id="save" inert>Save</button>', false],
            ['<button disabled><span id="save">Save</span></button>', false],
        ] as [$html, $throws]) {
            $provider = new class implements TextMeasurerInterface {
                public int $calls = 0;

                public function measure(string $text, FontStyle $font): TextMetrics
                {
                    ++$this->calls;
                    throw new \RuntimeException('Invalid input entered measurement.');
                }
            };
            $session = (new HtmlRenderer())->createSession('<!doctype html>'.$html, new RenderingContext(320, 160, $provider));
            try {
                $this->assertNull($session->activate($session->getDocument()->getElementById('save'), \NAN, 0));
                $this->assertFalse($throws);
            } catch (\InvalidArgumentException) {
                $this->assertTrue($throws);
            }
            $this->assertSame(0, $provider->calls);
        }
    }

    #[DataProvider('pickerFocusMutations')]
    public function testPickerPublicationFollowsFocusCallbacks(string $mutation)
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>.blocked{interactivity:inert}</style><input id="input" list="choices"><datalist id="choices"><option>Before</option></datalist><button id="other">Other</button>', new RenderingContext(320, 160));
        $document = $session->getDocument();
        $input = $document->getElementById('input');
        $unsubscribe = $session->on('focus', static function () use ($session, $document, $input, $mutation): void {
            match ($mutation) {
                'redirect' => $session->focus($document->getElementById('other')),
                'detach' => $input->remove(),
                'disable' => $input->setAttribute('disabled', ''),
                'inert' => $input->className = 'blocked',
                'replace' => $document->getElementById('choices')->innerHTML = '<option>After</option>',
                'throw' => throw new \RuntimeException('Focus stopped opening.'),
                default => throw new \InvalidArgumentException('Unexpected focus mutation.'),
            };
        }, $input);
        try {
            $session->showPicker($input);
            $this->assertNotSame('throw', $mutation);
        } catch (\RuntimeException $error) {
            $this->assertSame('throw', $mutation);
            $this->assertSame('Focus stopped opening.', $error->getMessage());
        }
        $unsubscribe();
        $result = $session->render();
        if ('replace' === $mutation) {
            $this->assertNotSame([], $result->getBounds($input, 'picker'));
            $text = array_column($result->getDisplayList()->getOperations(), 'text');
            $this->assertContains('After', $text);
            $this->assertNotContains('Before', $text);
        } else {
            $this->assertSame([], $result->getBounds($input, 'picker'));
        }
        if ('throw' === $mutation) {
            $session->showPicker($input);
            $this->assertNotSame([], $session->render()->getBounds($input, 'picker'));
        }
    }

    #[DataProvider('inputMutations')]
    public function testUserInputRechecksTheControlRoleAfterMeasurement(string $mutation)
    {
        $provider = new CssInertTextMeasurer();
        $session = (new HtmlRenderer())->createSession('<!doctype html><input id="input" value="Save">', new RenderingContext(320, 160, $provider));
        $input = $session->getDocument()->getElementById('input');
        $session->focus($input);
        $provider->mutate = static function () use ($input, $mutation): void {
            if ('readonly' === $mutation) {
                $input->setAttribute('readonly', '');
            } else {
                $input->setAttribute('type', 'checkbox');
            }
        };
        $session->invalidate();
        $session->handleTextInput('Changed');
        $this->assertSame('Save', $session->getValue($input));
        $this->assertNull($provider->mutate);
    }

    public static function inputMutations(): iterable
    {
        yield 'readonly' => ['readonly'];
        yield 'type' => ['type'];
    }

    public function testFocusInvalidationCallbacksCanDisableAnOpeningPicker()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><input id="input" list="choices"><datalist id="choices"><option>Choice</option></datalist>', new RenderingContext(320, 160));
        $input = $session->getDocument()->getElementById('input');
        $ready = false;
        $session->on('focus', static function () use ($session, &$ready): void {
            $ready = true;
            $session->render();
            $session->invalidate();
        }, $input);
        $unsubscribe = $session->onInvalidation(static function () use ($input, &$ready): void {
            if ($ready) {
                $ready = false;
                $input->setAttribute('disabled', '');
            }
        });
        $session->showPicker($input);
        $unsubscribe();
        $this->assertNull($session->getFocusedElement());
        $this->assertSame([], $session->render()->getBounds($input, 'picker'));
    }

    public function testFocusListenersObserveThePublishedPicker()
    {
        $session = (new HtmlRenderer())->createSession('<select><option>Choice</option></select>', new RenderingContext(320, 160));
        $select = $session->getDocument()->querySelector('select');
        $observed = false;
        $session->on('focus', static function () use ($session, $select, &$observed): void {
            $observed = true;
            self::assertNotSame([], $session->render()->getBounds($select, 'picker'));
        }, $select);
        $session->showPicker($select);
        $this->assertTrue($observed);
        $this->assertSame($select, $session->getFocusedElement());
    }

    public function testAlreadyFocusedCssInertControlCannotOpenItsPicker()
    {
        $session = (new HtmlRenderer())->createSession('<style>.blocked{interactivity:inert}</style><select><option>Choice</option></select>', new RenderingContext(320, 160));
        $select = $session->getDocument()->querySelector('select');
        $session->focus($select);
        $select->className = 'blocked';
        $events = [];
        $session->on('toggle', static function ($event) use (&$events): void { $events[] = $event->data['newState']; }, $select);
        try {
            $session->showPicker($select);
            $this->fail('An inert focused control must not open its picker.');
        } catch (\InvalidArgumentException) {
            $this->assertSame([], $events);
            $this->assertSame([], $session->render()->getBounds($select, 'picker'));
        }
    }

    public static function pickerFocusMutations(): iterable
    {
        foreach (['redirect', 'detach', 'disable', 'inert', 'replace', 'throw'] as $mutation) {
            yield $mutation => [$mutation];
        }
    }
}

final class CssInertTextMeasurer implements TextMeasurerInterface
{
    public ?\Closure $mutate = null;

    public function measure(string $text, FontStyle $font): TextMetrics
    {
        if ('Save' === $text && null !== $mutate = $this->mutate) {
            $this->mutate = null;
            $mutate();
        }

        return new MonospaceTextMeasurer()->measure($text, $font);
    }
}
