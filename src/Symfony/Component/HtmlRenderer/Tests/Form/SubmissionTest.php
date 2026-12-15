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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Form\Submission;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class SubmissionTest extends TestCase
{
    public function testSettingsNormalizeOnlyKnownMethodKeywordsAndHonorSubmitterAttributes()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><form action="/save" method="POST"><button formaction="" formmethod="invalid">Go</button></form>');
        $form = $document->querySelector('form');
        $button = $document->querySelector('button');
        $this->assertSame(['/save', 'post'], Submission::settings($form));
        $this->assertSame(['', 'get'], Submission::settings($form, $button));
        $button->setAttribute('formmethod', 'dialog');
        $this->assertSame(['', 'dialog'], Submission::settings($form, $button));
        $button->setAttribute('formmethod', ' post ');
        $this->assertSame(['', 'get'], Submission::settings($form, $button));
    }

    public function testActionsAreResolvedAgainstTheBaseUrlAndDefaultToTheDocumentUrl()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><base href="https://example.com/app/"><form action="sub?x=1"><button formaction="../up">Go</button></form><form id="g"></form><form id="h" action=" "></form>');
        $document->documentURI = 'https://example.com/page?q=1';
        $form = $document->querySelector('form');
        $this->assertSame(['https://example.com/app/sub?x=1', 'get'], Submission::settings($form));
        $this->assertSame(['https://example.com/up', 'get'], Submission::settings($form, $document->querySelector('button')));
        $this->assertSame(['https://example.com/page?q=1', 'get'], Submission::settings($document->getElementById('g')));
        $this->assertSame(['https://example.com/app/', 'get'], Submission::settings($document->getElementById('h')));
    }

    public function testBlankAndFragmentActionsResolveToTheBaseUrlItself()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><form id="blank" action=" "></form><form id="fragment" action="#top"></form>');
        $document->documentURI = 'https://x.test/a/page.html?q=1#old';
        $this->assertSame(['https://x.test/a/page.html?q=1', 'get'], Submission::settings($document->getElementById('blank')));
        $this->assertSame(['https://x.test/a/page.html?q=1#top', 'get'], Submission::settings($document->getElementById('fragment')));
    }

    public function testSuccessfulControlsExcludeNonSubmitButtonsAndRespectInputElementTypes()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><form><button id="s" type="invalid" name="send">Go</button><button id="b" type="button" name="ignore">No</button><input id="r" type="reset" name="reset"><textarea id="t" name="text" type="checkbox">hello</textarea></form>');
        $submit = $document->getElementById('s');
        $this->assertTrue(Submission::isSubmitButton($submit));
        $this->assertSame([], Submission::values($submit, 'yes'));
        $this->assertSame(['send' => 'yes'], Submission::values($submit, 'yes', $submit));
        $this->assertSame([], Submission::values($document->getElementById('b'), 'no', $submit));
        $this->assertSame([], Submission::values($document->getElementById('r'), 'reset', $submit));
        $this->assertSame(['text' => 'hello'], Submission::values($document->getElementById('t'), 'hello', $submit));
        $this->assertSame([], Submission::values($document->getElementById('t'), [], $submit));
        $this->assertSame(['text' => '0'], Submission::values($document->getElementById('t'), '0', $submit));
    }

    public function testSelectChildButtonRequiresAnExplicitSubmitType()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><form><select></select><button name="pick">Choose</button></form>');
        $button = $document->querySelector('button');
        $document->querySelector('select')->appendChild($button);
        $this->assertFalse(Submission::isSubmitButton($button));
        $this->assertSame([], Submission::values($button, 'choice', $button));
        $button->setAttribute('type', 'submit');
        $this->assertTrue(Submission::isSubmitButton($button));
        $this->assertSame(['pick' => 'choice'], Submission::values($button, 'choice', $button));
    }

    public function testImageSubmitterCoordinatesUseTheNameOrUnprefixedCoordinateNames()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><form><input id="image" type="image" name="pick"></form>');
        $image = $document->getElementById('image');
        $this->assertSame([], Submission::values($image, 'ignored'));
        $this->assertSame(['pick.x' => '0', 'pick.y' => '0'], Submission::values($image, 'ignored', $image));
        $image->removeAttribute('name');
        $this->assertSame(['x' => '0', 'y' => '0'], Submission::values($image, 'ignored', $image));
    }

    public function testSessionUsesSharedSubmissionRulesWithoutChangingGroupedSelectValues()
    {
        $html = '<form action="/save" method="invalid"><textarea name="text" type="checkbox">hello</textarea><select name="choice" multiple><option selected value="a">A</option></select><input name="repeat" value="one"><input name="repeat" value="two"><input id="image" type="image" name="pick"></form>';
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(300, 200));
        $document = $session->getDocument();
        $submission = $session->submit($document->querySelector('form'), $document->getElementById('image'));
        $this->assertSame('/save', $submission->action);
        $this->assertSame('get', $submission->method);
        $this->assertSame(['text' => 'hello', 'choice' => ['a'], 'repeat' => ['one', 'two'], 'pick.x' => '0', 'pick.y' => '0'], $submission->values);
    }

    public function testDatalistDescendantsAreNotSuccessfulControls()
    {
        $session = new HtmlRenderer()->createSession('<form><input name="kept" value="yes"><datalist><input name="ignored" value="no"></datalist></form>', new RenderingContext(300, 200));
        $this->assertSame(['kept' => 'yes'], $session->submit($session->getDocument()->querySelector('form'))?->values);
    }

    public function testDatalistDescendantsDoNotBlockValidation()
    {
        $session = new HtmlRenderer()->createSession('<form><input name="kept" value="yes"><datalist><input name="ignored" required></datalist></form>', new RenderingContext(300, 200));
        $this->assertSame(['kept' => 'yes'], $session->submit($session->getDocument()->querySelector('form'))?->values);
    }
}
