<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Resource;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

class TwigDocumentTest extends TestCase
{
    protected function setUp(): void
    {
        if (!class_exists(Environment::class)) {
            $this->markTestSkipped('The optional Twig package is not installed.');
        }
    }

    public function testTemplateCreatesNativeInteractiveDocumentSession()
    {
        $twig = new Environment(new ArrayLoader(['form.html.twig' => '<style>.field{font-weight:bold}</style><form><input class="field" name="name" value="{{ name }}"></form>']));
        $session = new HtmlRenderer()->createSession($twig->render('form.html.twig', ['name' => 'Ada']), new RenderingContext(400, 200));
        $input = $session->getDocument()->querySelector('input');
        $this->assertSame('Ada', $session->getValue($input));
        $this->assertSame('700', $session->render()->getComputedStyle($input)['font-weight']);
        $session->focus($input);
        $session->handleKey(new \Symfony\Component\HtmlRenderer\Event\KeyboardEvent('End'));
        $session->handleKey(new \Symfony\Component\HtmlRenderer\Event\KeyboardEvent('Unidentified', '!'));
        $this->assertSame('Ada!', $session->getValue($input));
        $this->assertSame(['name' => 'Ada!'], $session->submit($session->getDocument()->querySelector('form'))->values);
    }

    public function testBlockRenderingKeepsTwigEscapingAndExcludesOtherBlocks()
    {
        $twig = new Environment(new ArrayLoader(['page.html.twig' => '{% block header %}<h1>{{ title }}</h1>{% endblock %}<p>body</p>']));
        $session = new HtmlRenderer()->createSession($twig->load('page.html.twig')->renderBlock('header', ['title' => '<b>Hello</b>']), new RenderingContext(400, 200));
        $this->assertSame('<b>Hello</b>', $session->getDocument()->querySelector('h1')->textContent);
        $this->assertNull($session->getDocument()->querySelector('b'));
        $this->assertNull($session->getDocument()->querySelector('p'));
    }
}
