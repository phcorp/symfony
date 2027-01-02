Gui Component
================

The Gui component runs a [Tui](../Tui/README.md) application as a desktop
or mobile application: the same widget tree draws with the native controls of
macOS (AppKit), Linux (GTK 4), Windows (WPF), iOS (UIKit) and Android. The
application ships with its own PHP, as a desktop package, an iOS app or an
Android APK.

**This Component is experimental**.
[Experimental features](https://symfony.com/doc/current/contributing/code/experimental.html)
are not covered by Symfony's
[Backward Compatibility Promise](https://symfony.com/doc/current/contributing/code/bc.html).

Getting Started
---------------

```bash
composer require symfony/gui
```

```php
use Symfony\Component\Tui\Event\SubmitEvent;
use Symfony\Component\Tui\Widget\InputWidget;
use Symfony\Component\Tui\Widget\TextWidget;
use Symfony\Component\Gui\Application;

$app = new Application();

$title = new TextWidget('What is your name?');
$name = new InputWidget();
$name->onSubmit(static function (SubmitEvent $event) use ($title): void {
    $title->setText('Hello '.$event->getValue().'!');
});

$app->getTui()->add($title)->add($name);
$app->run();
```

Started by a native host, the title is a label and the name a text field of
the window. Started from a terminal, the same code runs as a terminal UI.

How it works
------------

A native host owns the window or mobile screen. Desktop hosts start a PHP
process; mobile hosts run embedded PHP on a worker thread. Both give it the
address of a loopback socket and a token, which the application removes from its
environment once read, so that the processes it starts do not get them. It
connects with `HostConnection` and draws through `NativeRenderer`, a Tui
rendering backend, which draws with the renderer given to `Application`:

 * Each frame, mappers turn widgets into nodes (a text field, a list, tabs...),
   and only what changed since the last frame goes to the host.
 * What the user does on a native control goes back to its widget, which
   dispatches the events it dispatches when the same happens from the
   keyboard: `ChangeEvent`, `SubmitEvent`, `SelectEvent`, `TabChangeEvent`...
   A disabled widget takes nothing, and when the widget keeps another value
   than the one the user gave, the control shows the value of the widget.
 * A widget without a native control, like `MarkdownWidget`, draws as styled
   text on a canvas; the keys typed in it reach it like in a terminal.

| Widget                                 | Native control           |
|----------------------------------------|--------------------------|
| `ContainerWidget`                      | a stack                  |
| `TextWidget`                           | a label                  |
| `InputWidget`                          | a text field             |
| `EditorWidget`                         | a text area              |
| `SelectListWidget`                     | a list                   |
| `SettingsListWidget`                   | a form                   |
| `TabsWidget`                           | tabs                     |
| `CollapsibleWidget`                    | a disclosure             |
| `ProgressBarWidget`                    | a progress bar           |
| `LoaderWidget`, `CancellableLoaderWidget` | a spinner             |
| `HtmlWidget`                           | a document, see below    |
| others                                 | a canvas of styled text  |

The protocol between the application and the host is described in
`Resources/contract/protocol.json`, with fixtures every host tests against.

Widgets of your own
-------------------

Give the application a mapper to draw a widget of your own with a native
control, or a built-in one otherwise:

```php
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Gui\Mapper\HostEvent;
use Symfony\Component\Gui\Mapper\MapContext;
use Symfony\Component\Gui\Mapper\Node;
use Symfony\Component\Gui\Mapper\WidgetMapperInterface;

final class DownloadMapper implements WidgetMapperInterface
{
    public function supports(AbstractWidget $widget): bool
    {
        return $widget instanceof DownloadWidget;
    }

    public function map(AbstractWidget $widget, MapContext $context): Node
    {
        return new Node('progress', $context->getCommonProps($widget) + [
            'progress' => $widget->getRatio(),
            'text' => $widget->getFileName(),
        ]);
    }

    public function handle(AbstractWidget $widget, HostEvent $event): void
    {
    }
}

$app = new Application(mappers: [new DownloadMapper()]);
```

HTML documents
--------------

`HtmlWidget` draws an HTML document, laid out and styled by the
[HtmlRenderer](../HtmlRenderer/README.md) component, in pixels: the host
measures and draws the text with its own fonts, and draws the boxes, borders,
gradients, shadows and images with its own graphics.

```bash
composer require symfony/html-renderer
```

```php
use Symfony\Component\Gui\Event\FormSubmitEvent;
use Symfony\Component\Gui\Event\LinkEvent;
use Symfony\Component\Gui\Html\HtmlWidget;

$page = HtmlWidget::fromString(<<<'HTML'
    <style>
        :root { color-scheme: light dark }
        form { display: grid; gap: 12px; padding: 16px; border-radius: 12px; box-shadow: 0 2px 12px #0003 }
    </style>
    <form method="post">
        <label>Name <input name="name"></label>
        <button>Save</button>
    </form>
    <a href="https://symfony.com/">Documentation</a>
    HTML);

$page->on(FormSubmitEvent::class, static function (FormSubmitEvent $event): void {
    save($event->getValues());
});
$page->on(LinkEvent::class, static function (LinkEvent $event): void { /* $event->getHref() */ });

$app->getTui()->add($page);
```

The widget fills the room it has and scrolls the document in it. Text fields,
passwords, numbers, text areas, check boxes, radio buttons, selects, ranges
and buttons are native controls placed over the document, as long as it leaves
them their look: one with a border, a background or `appearance: none` of its
own, or that is turned, translucent or under something else, is drawn with the
document, and works the same.

The document is a `Dom\HTMLDocument`. Change it, then tell the session:

```php
$session = $page->getSession();
$session->getDocument()->getElementById('status')->textContent = 'Saved';
$session->invalidate();
```

A document loads `data:` URLs only, unless `fromString()` gets a resource
loader. It has no JavaScript. Some things are not drawn the way browsers do:

 * HTML needs a window: in a terminal, the widget throws a `LogicException`.
   `Application::isNative()` tells which one the application runs in;
 * filters, masks, blend modes, `border-image` and the blur of text shadows
   have no effect, and a background clipped to the text gives it one color;
 * SVG images are drawn on macOS and Linux only, and color emoji are not on
   Windows;
 * links in an `iframe` are not followed;
 * a `select` with disabled options or with two options of the same value, and a
   `textarea` with a placeholder, are drawn by the document, not as the native
   controls;
 * a document whose drawing is larger than about 6 MB, once encoded, is cut;
 * layout takes time and memory with the length of the document: show long
   ones by parts.

The window
----------

```php
use Symfony\Component\Gui\Event\ContextMenuEvent;
use Symfony\Component\Gui\Event\ContextMenuItem;
use Symfony\Component\Gui\Event\MenuSelectEvent;
use Symfony\Component\Gui\Event\OpenEvent;
use Symfony\Component\Gui\Event\PointerEvent;
use Symfony\Component\Gui\Event\WindowCloseEvent;

$app->setMenus([
    ['title' => 'File', 'items' => [
        ['id' => 'save', 'label' => 'Save', 'shortcut' => 'ctrl+s'],
        ['separator' => true],
        ['id' => 'wrap', 'label' => 'Wrap lines', 'checked' => true],
    ]],
]);

$tui = $app->getTui();
$tui->addListener(static function (MenuSelectEvent $event): void { /* $event->getId() */ });
// What the mouse does on a canvas: stopPropagation() keeps the right button from opening a menu
$tui->addListener(static function (PointerEvent $event): void { /* $event->getAction(), getWidget(), getRow()... */ });
// The items of the menu of the right button
$tui->addListener(static function (ContextMenuEvent $event): void {
    $event->addItem(ContextMenuItem::separator());
    $event->addItem(new ContextMenuItem('Inspect', static fn () => inspect($event->getWidget())));
});
$tui->addListener(static function (OpenEvent $event): void { /* $event->getPaths() */ });
$tui->addListener(static function (WindowCloseEvent $event) use ($document): void {
    if ($document->isModified()) {
        $event->keepOpen();
    }
});

$app->notify('Export finished', '3 files written');
$tui->getTerminal()->setTitle('Acme Notes — draft.acme');
```

Building the application
------------------------

The configuration says what the application is, how its window looks, what
runs it and how it is built. In a Symfony application, it goes under
`framework.gui` (or `gui`); without a kernel, in a `gui.yaml` or
`gui.php` file at the root of the project or in `config/`, which may use
`%env(NAME)%` and `%kernel.project_dir%` too:

```yaml
# config/packages/gui.yaml
framework:
    gui:
        app:
            name: Acme Notes
            id: com.acme.notes
            version: '%env(APP_VERSION)%'
            icon: assets/icon.png # an SVG, or a PNG of at least 512×512 pixels, 1024×1024 for Retina displays
            entry: bin/app.php
            file_associations:
                - { extension: acme, name: Acme note }
            url_schemes: [acme]
        window: { width: 900, height: 640, theme: system }
        runtime:
            mode: embedded # embedded, custom, system or elephc (beta)
            php:
                version: '8.5'
                extensions: [ctype, iconv, mbstring, pcntl, posix, tokenizer]
                ini: { memory_limit: 256M }
        build:
            targets: [macos-arm64, linux-x86_64, windows-x64]
```

`bin/console config:dump-reference gui` lists every option.

An SVG icon needs `rsvg-convert` (librsvg) to build for Windows. Windows only
looks at the last part of a file extension, so it does not associate one with a
dot, like `tar.gz`. The deb and rpm packages name `app.publisher` as their
maintainer, or the application without one.

Then build the packages, an app bundle and a disk image on macOS, deb, rpm and
tar packages on Linux, an installer on Windows:

```bash
bin/console gui:build          # in a Symfony application
vendor/bin/gui build           # without a kernel
```

The native hosts and their packaging scripts are bundled in the component’s
`Resources` directory. A target builds on its own system; Linux targets can build in a
virtual machine or a container (`build.hosts.linux_runners`).

What runs the application:

 * `embedded`: a static PHP built with static-php-cli for the application,
   with the extensions it needs, shipped with it: those of `php.extensions`,
   and those the project and the packages it installs require (`ext-*`), like
   `sqlite3`;
 * `custom`: a PHP binary you give, which must not need libraries of its
   installation, and must have those extensions;
 * `system`: the PHP installed on the computer, at least `php.min_version`;
 * `elephc` (beta): the application compiled to a native executable with
   [elephc](https://elephc.dev), on macOS arm64 and Linux only. elephc
   compiles a subset of PHP: the build lists what it does not support. Tui
   itself is not in that subset yet.

What `build.include` lists is shipped, but what `build.exclude` and its
defaults (tests, Markdown files, `var/`, `.env.local`...) match. The local
`.env` files (`.env.local`, `.env.*.local`) and Composer's `auth.json` never
ship, even when `build.include` lists them. Their PHP dumps (`.env.local.php`,
`.env.*.local.php`, written by `composer dump-env prod`) ship only when
`build.include` lists their path; or set `APP_ENV` with `runtime.env.set`
instead. A warning tells each time. A key that decrypts the secrets of the
application stops the build.

Mobile applications
-------------------

Build the same application for iOS devices, the iOS simulator and Android:

```yaml
build:
    targets: [ios-arm64, ios-simulator-arm64, android-arm64]
```

The widget tree draws locally, with native form controls.
The UI stays on the platform's main thread; PHP runs on its own thread and
pauses at a VM safe point while the application is in the background. Native
text fields use the system keyboard, including composition and Unicode input.
Vertical swipes scroll; horizontal drags reach the canvas or the document.
Native controls keep their own touch gestures. An application's normal PHP
exit ends its process, so opening it again starts a fresh session.

The mobile runtime uses PHP 8.5.13 (`runtime.php.version: '8.5'`), with ctype,
filter, iconv, mbstring, tokenizer, Phar, DOM and libxml. The desktop defaults
pcntl and posix are omitted on mobile. Explicit requests for unsupported
extensions, including Composer requirements, stop the build. Mobile targets
require `runtime.mode: embedded`. Startup INI options, application arguments
and `runtime.env.set` are passed to the embedded application. Mobile PHP shares
the platform process environment; `runtime.env.pass` filters desktop processes. PHP diagnostics
go to `gui-php.log` in the application's cache or temporary directory.

Build iOS targets on macOS with Xcode. For Android, install a JDK, CMake, the
Android SDK and NDK on macOS or Linux, then set `ANDROID_HOME` and
`ANDROID_NDK_HOME`. The host defaults to Android platform 34 and build-tools
35.0.0; `GUI_ANDROID_API` and `GUI_ANDROID_BUILD_TOOLS` select other
installed versions. Android applications require API 26 or later. iOS
applications require iOS 18 or later. The initial mobile targets are arm64.

`app.id` must also be a valid Java package name for Android: use letters,
digits and dots, with each component starting with a letter. `app.icon`
provides the launcher icon; SVG icons require `rsvg-convert` (librsvg).
Window geometry, desktop menus, desktop notifications and desktop file
associations belong to the desktop hosts. Mobile hosts advertise appearance,
clipboard and touch input.

The build writes `Application.app` for iOS and a debug-signed `application.apk`
for Android, under the target's output directory. The Android debug key is cached under `~/.cache/gui/signing`;
`GUI_ANDROID_DEBUG_KEYSTORE` selects an existing debug key. The simulator app is signed
ad hoc. To install the iOS device app, configure a development identity and a
matching provisioning profile:

```yaml
signing:
    ios:
        identity: 'Apple Development: Your Name (TEAMID)'
        provisioning_profile: build/profiles/App.mobileprovision
```

The host checks the profile's expiry, application identifier and signing
certificate. Without that configuration, the device app is built with an ad
hoc signature for compile and link validation. Store submission is a separate
release workflow. Use `xcrun simctl install booted path/to/Application.app` for
the simulator and `adb install -r path/to/application.apk` for Android.

The mobile PHP builds are cached under `~/.cache/gui/mobile`, or under
`GUI_MOBILE_CACHE`; the cache key includes the target, toolchain metadata,
source checksums and runtime build recipe. Each app keeps its data in its
platform sandbox. Android installs the bundled PHP source payload into its
private files directory, keyed by its content digest.

Development benchmarks
----------------------

From a Symfony source checkout with dependencies installed, run:

```bash
php src/Symfony/Component/Gui/Tests/Benchmark/runtime.php
```

The benchmark checks batched frame decoding and removal of synthetic nodes,
then reports the median, minimum and maximum duration of five samples.
Compare revisions with the same PHP binary and machine, without concurrent
builds or tests. These measurements cover PHP processing; they do not measure
native layout, painting or input latency. No timing threshold is enforced.

Resources
---------

 * [Contributing](https://symfony.com/doc/current/contributing/index.html)
 * [Report issues](https://github.com/symfony/symfony/issues) and
   [send Pull Requests](https://github.com/symfony/symfony/pulls)
   in the [main Symfony repository](https://github.com/symfony/symfony)
