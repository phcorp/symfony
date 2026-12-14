<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\Gui\Application;
use Symfony\Component\Gui\Event\FormSubmitEvent;
use Symfony\Component\Gui\Event\LinkEvent;
use Symfony\Component\Gui\Html\HtmlWidget;

/*
 * An HTML document in the window of a host:
 *
 *     <host> --dev -- php tools/html-demo.php [<page.html>]
 *
 * HTML_DEMO=dialog opens its dialog at the start.
 */

require getenv('GUI_AUTOLOAD') ?: (is_file($file = __DIR__.'/autoload.php') ? $file : __DIR__.'/../../../../../../vendor/autoload.php');

$app = new Application();
$page = HtmlWidget::fromString(file_get_contents($argv[1] ?? __DIR__.'/html-demo.html'));
$session = $page->getSession();
$document = $session->getDocument();

$log = static function (string $text) use ($document, $session): void {
    if (null === $list = $document->getElementById('log')) {
        return;
    }
    $line = $document->createElement('div');
    $line->textContent = $text;
    $list->append($line);
    $session->invalidate();
    $session->scrollIntoView($line);
};

$page->on(FormSubmitEvent::class, static fn (FormSubmitEvent $event) => $log($event->getMethod().' '.$event->getAction().' '.json_encode($event->getValues())));
$page->on(LinkEvent::class, static fn (LinkEvent $event) => $log('link '.$event->getHref()));
if (null !== $dialog = $document->getElementById('dialog')) {
    $open = static fn () => $session->showModal($dialog);
    $session->on('click', $open, $document->getElementById('open'));
    if ('dialog' === getenv('HTML_DEMO')) {
        $open();
    }
}

$app->getTui()->add($page);
$app->run();
