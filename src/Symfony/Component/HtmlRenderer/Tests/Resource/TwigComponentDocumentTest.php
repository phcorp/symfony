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
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\UX\TwigComponent\ComponentAttributes;
use Symfony\UX\TwigComponent\ComponentFactory;
use Symfony\UX\TwigComponent\ComponentProperties;
use Symfony\UX\TwigComponent\ComponentRenderer;
use Symfony\UX\TwigComponent\ComponentStack;
use Symfony\UX\TwigComponent\ComponentTemplateFinder;
use Symfony\UX\TwigComponent\Twig\ComponentExtension;
use Symfony\UX\TwigComponent\Twig\ComponentLexer;
use Symfony\UX\TwigComponent\Twig\ComponentRuntime;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\LoaderInterface;
use Twig\Runtime\EscaperRuntime;
use Twig\RuntimeLoader\FactoryRuntimeLoader;

final class TwigComponentDocumentTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        if (!class_exists(ComponentFactory::class)) {
            self::markTestSkipped('The optional Symfony UX TwigComponent package is not installed.');
        }
    }

    public function testAnonymousComponentPropsAttributesAndBlocksProduceAnInteractiveDocument()
    {
        $twig = $this->environment(new ArrayLoader([
            'page.html.twig' => '<twig:Card title="Files" id="files" class="wide"><input name="name" value="{{ name }}"><twig:block name="footer"><p id="foot">Custom footer</p></twig:block></twig:Card>',
            'components/Card.html.twig' => '{% props title %}<form{{ attributes.defaults({class: "card"}) }}><h2>{{ title }}</h2>{% block content %}{% endblock %}<footer>{% block footer %}Default footer{% endblock %}</footer><style>.card h2{font-weight:bold}</style></form>',
        ]));
        $session = new HtmlRenderer()->createSession($twig->render('page.html.twig', ['name' => 'Ada']), new RenderingContext(800, 400));
        $document = $session->getDocument();
        $form = $document->getElementById('files');
        $this->assertEqualsCanonicalizing(['card', 'wide'], iterator_to_array($form->classList));
        $this->assertSame('Files', $form->querySelector('h2')->textContent);
        $this->assertSame('Custom footer', $document->getElementById('foot')->textContent);
        $this->assertStringNotContainsString('Default footer', $form->textContent);
        $this->assertSame('700', $session->render()->getComputedStyle($form->querySelector('h2'))['font-weight']);
        $this->assertSame('Ada', $session->getValue($form->querySelector('input')));
        $session->setValue($form->querySelector('input'), 'Grace');
        $this->assertSame(['name' => 'Grace'], $session->submit($form)->values);
        $this->assertSame('Ada', $form->querySelector('input')->getAttribute('value'));
    }

    public function testComponentTemplateOverridesPreserveTwigEscaping()
    {
        $twig = $this->environment(new ChainLoader([
            new ArrayLoader(['components/Card.html.twig' => '{% props title %}<aside{{ attributes.defaults({class: "custom-card"}) }}><p>{{ title }}</p></aside>']),
            new ArrayLoader(['page.html.twig' => '<twig:Card :title="title" id="files" class="wide"/>', 'components/Card.html.twig' => '{% props title %}<section>{{ title }}</section>']),
        ]));
        $session = new HtmlRenderer()->createSession($twig->render('page.html.twig', ['title' => '<b>Ada</b>']), new RenderingContext(800, 400));
        $document = $session->getDocument();
        $card = $document->getElementById('files');
        $this->assertSame('aside', $card->localName);
        $this->assertEqualsCanonicalizing(['custom-card', 'wide'], iterator_to_array($card->classList));
        $this->assertSame('<b>Ada</b>', $card->querySelector('p')->textContent);
        $this->assertNull($card->querySelector('b'));
        $this->assertNull($document->querySelector('section'));
    }

    private function environment(LoaderInterface $loader): Environment
    {
        $twig = new Environment($loader);
        $twig->setLexer(new ComponentLexer($twig));
        $twig->addExtension(new ComponentExtension());
        $twig->getRuntime(EscaperRuntime::class)->addSafeClass(ComponentAttributes::class, ['html']);
        $dispatcher = new EventDispatcher();
        $accessor = PropertyAccess::createPropertyAccessor();
        $stack = new ComponentStack();
        $factory = new ComponentFactory(new ComponentTemplateFinder($loader, 'components'), new ServiceLocator([]), $accessor, $dispatcher, [], [], $twig);
        $renderer = new ComponentRenderer($twig, $dispatcher, $factory, new ComponentProperties($accessor), $stack);
        $twig->addRuntimeLoader(new FactoryRuntimeLoader([ComponentRuntime::class => static fn () => new ComponentRuntime($renderer, new ServiceLocator([]), $stack)]));

        return $twig;
    }
}
