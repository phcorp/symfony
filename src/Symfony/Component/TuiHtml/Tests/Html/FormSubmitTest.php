<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Html;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Event\DocumentEvent;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderSession;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\TuiHtml\Event\FormSubmitEvent;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Widget\DocumentWidget;

final class FormSubmitTest extends TestCase
{
    private const FORM = <<<'HTML'
        <form id="f">
          <input name="name" aria-label="Name" value="Ada">
          <input name="email" type="email" aria-label="Email" value="ada@example.com" required>
          <input type="checkbox" name="tags[]" value="php" aria-label="PHP" checked>
          <input type="checkbox" name="tags[]" value="go" aria-label="Go">
          <input type="checkbox" name="tags[]" value="rust" aria-label="Rust" checked>
          <input type="radio" name="plan" value="free" aria-label="Free">
          <input type="radio" name="plan" value="pro" aria-label="Pro" checked>
          <select name="lang" aria-label="Lang"><option value="en">English</option><option value="fr" selected>French</option></select>
          <textarea name="bio" aria-label="Bio">Engines</textarea>
          <input name="off" aria-label="Off" value="x" disabled>
          <input aria-label="No name" value="y">
          <button type="button" id="other">Other</button>
          <button name="action" value="save" id="save">Save</button>
          <input type="submit" name="action" value="publish" id="publish">
        </form>
        HTML;

    public function testASubmitButtonSubmitsTheNamedEnabledValues()
    {
        [$session, $widget, $events] = $this->build(self::FORM);
        $this->press($session, $widget, 'save');
        $this->assertCount(1, $events);
        $this->assertSame(['name' => 'Ada', 'email' => 'ada@example.com', 'tags' => ['php', 'rust'], 'plan' => 'pro', 'lang' => 'fr', 'bio' => 'Engines', 'action' => 'save'], $events[0]->getValues(), 'Only the button that submitted the form counts.');
        $this->assertSame($session->getDocument()->getElementById('save'), $events[0]->getSubmitter());
        $this->press($session, $widget, 'publish');
        $this->assertSame('publish', $events[1]->getValues()['action']);
        $this->press($session, $widget, 'other');
        $this->assertCount(2, $events, 'type="button" does not submit.');
    }

    public function testHiddenInputsAndImageButtons()
    {
        [$session, $widget, $events] = $this->build('<form id="f"><input type="hidden" name="_token" value="abc"><input name="q" aria-label="Q" value="php"><input type="image" name="go" alt="Search" src="go.png" id="go"></form>');
        $button = $session->getDocument()->getElementById('go');
        $this->assertSame('Search', $button->getAttribute('alt'), 'An image button is labeled by its alternative text.');
        $this->press($session, $widget, 'go');
        $this->assertSame(['_token' => 'abc', 'q' => 'php', 'go.x' => '0', 'go.y' => '0'], $events[0]->getValues());
        $this->assertSame([], $session->render()->getBounds($session->getDocument()->querySelector('[type=hidden]')), 'Nothing is drawn for a hidden input.');
    }

    #[\PHPUnit\Framework\Attributes\RequiresPhpExtension('gd')]
    public function testAnImageButtonDrawsItsImage()
    {
        $image = imagecreatetruecolor(16, 16);
        ob_start();
        imagepng($image);
        $png = 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
        [$session, $widget, $events] = $this->build('<form id="f"><input type="image" name="go" alt="Search" src="'.$png.'" id="go"></form>');
        $button = $session->getDocument()->getElementById('go');
        $this->assertSame('Search', $button->getAttribute('alt'));
        $screen = implode("\n", \array_map(AnsiUtils::stripAnsiCodes(...), $widget->render(new RenderContext(20, 8))));
        $this->assertStringContainsString('▀▀', $screen, 'The actual image is drawn rather than only its alternative.');
        $this->assertSame('▀▀', trim(explode("\n", $screen)[0]), 'An image button does not receive text-input width or prompt chrome.');
        $this->press($session, $widget, 'go');
        $this->assertSame(['go.x' => '0', 'go.y' => '0'], $events[0]->getValues());
    }

    public function testEnterInAFieldSubmitsThroughTheFirstSubmitButton()
    {
        [$session, $widget, $events] = $this->build(self::FORM);
        $name = $session->getDocument()->querySelector('#f input');
        $session->focus($name);
        $widget->handleInput("\r");
        $this->assertCount(1, $events);
        $this->assertSame('save', $events[0]->getValues()['action']);
        $this->assertSame($name, $session->getFocusedElement());
    }

    public function testAnInvalidFormIsNotSubmitted()
    {
        [$session, $widget, $events] = $this->build('<form id="f"><input id="a" name="a" aria-label="A" required><input id="b" name="b" aria-label="B" value="ok"><button id="go">Go</button></form>');
        $this->press($session, $widget, 'go');
        $this->assertCount(0, $events);
        $a = $session->getDocument()->getElementById('a');
        $this->assertState($session, $a, 'user-invalid', true);
        $this->assertSame($a, $session->getFocusedElement(), 'The first invalid control takes the focus.');
        $session->setValue($a, 'filled');
        $widget->handleInput('!');
        $this->press($session, $widget, 'go');
        $this->assertCount(1, $events);
    }

    public function testNovalidate()
    {
        [$session, $widget, $events] = $this->build('<form novalidate><input name="a" aria-label="A" required><button id="go">Go</button></form>');
        $this->press($session, $widget, 'go');
        $this->assertSame(['a' => ''], $events[0]->getValues());
        [$session, $widget, $events] = $this->build('<form><input name="a" aria-label="A" required><button id="go" formnovalidate>Go</button></form>');
        $this->press($session, $widget, 'go');
        $this->assertCount(1, $events);
    }

    public function testASingleFieldSubmitsImplicitly()
    {
        [$session, $widget, $events] = $this->build('<form id="f"><input name="q" aria-label="Search" value="tui"></form>');
        $session->focus($session->getDocument()->querySelector('input'));
        $widget->handleInput("\r");
        $this->assertSame([['q' => 'tui']], \array_map(static fn (FormSubmitEvent $event) => $event->getValues(), $events->getArrayCopy()));
        $this->assertNull($events[0]->getSubmitter());
        [$session, $widget, $events] = $this->build('<form id="f"><input name="a" aria-label="A"><input name="b" aria-label="B"></form>');
        $session->focus($session->getDocument()->querySelector('input'));
        $widget->handleInput("\r");
        $this->assertCount(0, $events);
    }

    public function testColorAndFileFields()
    {
        [$session, $widget, $events] = $this->build('<form id="f"><input type="color" id="c" name="accent" aria-label="Accent" value="#2563EB"><input type="file" id="p" name="avatar" aria-label="Avatar"><button id="go">Go</button></form>');
        $color = $session->getDocument()->getElementById('c');
        $this->assertSame('#2563eb', $session->getValue($color));
        $this->assertStringContainsString('██ ', $this->screen($widget), 'The selected color is painted as a swatch.');
        $session->setValue($session->getDocument()->getElementById('p'), '/home/ada/me.png', true);
        $this->press($session, $widget, 'go');
        $this->assertSame(['accent' => '#2563eb', 'avatar' => '/home/ada/me.png'], $events[0]->getValues());
        $session->setValue($color, 'blue', true);
        $this->assertState($session, $color, 'invalid', true);
        $this->assertStringContainsString('░░ ', $this->screen($widget), 'An invalid color paints the dim empty swatch.');
    }

    public function testAResetButtonRestoresTheInitialValues()
    {
        [$session, $widget, $events] = $this->build('<form id="f">
            <input id="name" name="name" aria-label="Name" value="Ada" required>
            <input id="box" type="checkbox" name="b" aria-label="B" checked>
            <select id="lang" name="lang" aria-label="Lang"><option>en</option><option selected>fr</option></select>
            <button type="reset" id="reset">Reset</button>
            <input type="reset" id="reset2">
        </form>');
        $name = $session->getDocument()->getElementById('name');
        $box = $session->getDocument()->getElementById('box');
        $lang = $session->getDocument()->getElementById('lang');
        $session->setValue($name, '', true);
        $session->setChecked($box, false);
        $session->select($lang, ['en']);
        $this->assertState($session, $name, 'user-invalid', true);
        $this->press($session, $widget, 'reset');
        $this->assertSame(['Ada', true, ['fr']], [$session->getValue($name), $session->isChecked($box), $session->getSelectedValues($lang)]);
        $this->assertState($session, $name, 'valid', true);
        $this->assertState($session, $name, 'user-invalid', false);
        $this->assertCount(0, $events);
        $session->setValue($name, 'Grace', true);
        $this->press($session, $widget, 'reset2');
        $this->assertSame('Ada', $session->getValue($name));
    }

    public function testArrowsStepANumberField()
    {
        [$session, $widget] = $this->build('<input id="n" type="number" aria-label="N" value="8" min="0" max="10" step="2"><input id="f" type="number" aria-label="F" step="0.5">');
        $n = $session->getDocument()->getElementById('n');
        $f = $session->getDocument()->getElementById('f');
        $session->focus($n);
        $widget->handleInput("\x1b[A");
        $this->assertSame('10', $session->getValue($n));
        $widget->handleInput("\x1b[A");
        $this->assertSame('10', $session->getValue($n));
        $widget->handleInput("\x1b[B");
        $this->assertSame('8', $session->getValue($n));
        $session->setValue($n, '3');
        $widget->handleInput("\x1b[A");
        $this->assertSame('4', $session->getValue($n));
        $this->assertState($session, $n, 'user-valid', true);
        $session->focus($f);
        $widget->handleInput("\x1b[A");
        $this->assertSame('0.5', $session->getValue($f));
        $widget->handleInput("\x1b[B");
        $widget->handleInput("\x1b[B");
        $this->assertSame('-0.5', $session->getValue($f));
        $widget->handleInput('a');
        $this->assertSame('', $session->getValue($f), 'A value that is not a number is sanitized to the empty string.');
        $this->assertState($session, $f, 'invalid', true);
    }

    public function testControlsOfTheFormAttributeWhereverTheyAre()
    {
        [$session, $widget, $events] = $this->build('<input name="before" value="1" form="f"><form id="f"><input name="inside" value="2"><input name="elsewhere" value="x" form="other"><button id="go">Go</button></form><input name="after" value="3" form="f"><button id="outside" form="f" name="b" value="out">Out</button><form id="other"></form>');
        $this->press($session, $widget, 'go');
        $this->assertSame(['before' => '1', 'inside' => '2', 'after' => '3'], $events[0]->getValues());
        $this->press($session, $widget, 'outside');
        $this->assertSame('out', $events[1]->getValues()['b']);
    }

    public function testControlsBeforeAFormNestedInAnotherElement()
    {
        [$session, $widget, $events] = $this->build('<input name="before" value="1" form="f"><div><form id="f"><input name="inside" value="2"><button id="go">Go</button></form></div>');
        $this->press($session, $widget, 'go');
        $this->assertSame(['before' => '1', 'inside' => '2'], $events[0]->getValues());
    }

    public function testActionAndMethod()
    {
        [$session, $widget, $events] = $this->build('<form action="/save" method="POST"><input name="a" value="1"><button id="save">Save</button><button id="draft" formaction="/draft" formmethod="get">Draft</button><button id="odd" formmethod="put">Odd</button></form>');
        $this->press($session, $widget, 'save');
        $this->assertSame(['/save', 'post'], [$events[0]->getAction(), $events[0]->getMethod()]);
        $this->press($session, $widget, 'draft');
        $this->assertSame(['/draft', 'get'], [$events[1]->getAction(), $events[1]->getMethod()]);
        $this->press($session, $widget, 'odd');
        $this->assertSame('get', $events[2]->getMethod());
    }

    public function testAFormOfMethodDialogClosesItsDialog()
    {
        [$session, $widget, $events] = $this->build('<dialog id="d" open><form method="dialog"><button id="ok" name="answer" value="yes">OK</button></form></dialog>');
        $dialog = $session->getDocument()->getElementById('d');
        $this->assertTrue($dialog->hasAttribute('open'));
        $submitted = null;
        $session->on('submit', static function (DocumentEvent $event) use (&$submitted): void { $submitted = $event->data['submission']; });
        $this->press($session, $widget, 'ok');
        $this->assertSame(['dialog', ['answer' => 'yes']], [$submitted->method, $submitted->values]);
        $this->assertFalse($dialog->hasAttribute('open'));
        $this->assertSame('yes', $session->getReturnValue($dialog));
        $this->assertCount(0, $events, 'Dialog submission is handled locally rather than dispatched as a terminal network submission.');
    }

    private function build(string $html): array
    {
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(480, 480, new TerminalTextMeasurer()));
        $widget = new DocumentWidget($session);
        $widget->setMediaContext(new \Symfony\Component\TuiHtml\Style\MediaContext());
        $events = new \ArrayObject();
        $widget->on(FormSubmitEvent::class, static function (FormSubmitEvent $event) use ($events): void { $events[] = $event; });

        return [$session, $widget, $events];
    }

    private function assertState(RenderSession $session, \Dom\Element $element, string $state, bool $expected): void
    {
        $style = $session->getDocument()->createElement('style');
        $style->textContent = '* { --test-state: no } :'.$state.' { --test-state: yes }';
        $session->getDocument()->head->appendChild($style);
        $this->assertSame($expected ? 'yes' : 'no', $session->render()->getComputedStyle($element)['--test-state'] ?? null, $state);
        $style->remove();
    }

    private function screen(DocumentWidget $widget): string
    {
        return implode("\n", \array_map(AnsiUtils::stripAnsiCodes(...), $widget->render(new RenderContext(60, 30))));
    }

    private function press(RenderSession $session, DocumentWidget $widget, string $id): void
    {
        $element = $session->getDocument()->getElementById($id);
        $this->assertInstanceOf(\Dom\Element::class, $element);
        $session->focus($element);
        $widget->handleInput("\r");
    }
}
