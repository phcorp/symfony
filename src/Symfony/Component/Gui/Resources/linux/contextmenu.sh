#!/bin/sh
# The context menu of a real Gui application, end to end: contextmenu.sh <meson build dir>.
# Run under: dbus-run-session -- xvfb-run -a -s '-screen 0 1280x1024x24' ./contextmenu.sh <build>
# Needs xdotool and xclip, and a PHP 8.4 or newer with dom that loads the symfony/symfony checkout with Gui and
# HtmlRenderer: CONTEXTMENU_PHP, else GUI_TEST_PHP (the project's embedded runtime: runtime/build-php.sh --version 8.5
# --extensions dom --out <path>), else php, or "mac php" in an OrbStack machine whose own php cannot, and
# GUI_AUTOLOAD (default the bundled autoloader helper/vendor/autoload.php). The host logs what it waits for with
# G_MESSAGES_DEBUG=gui and GUI_TEST=1 (GLib writes its debug messages to stdout).
#  tools/html-demo.php: a real right-click (xdotool, button 3) on the link "a link" opens the host's context menu,
#  Open Link and Copy Link Address, which the application sent (contextmenu), its first item focused; Down, Return chooses Copy Link
#  Address (contextmenu-select), and the application puts the href on the clipboard (clipboard): xclip, another X
#  client, reads it. Then Return on a second menu chooses Open Link (contextmenu-select): the demo lists the LinkEvent
#  in its page, "link https://symfony.com/", as the surface draws it.
set -eu

build=$(CDPATH= cd -- "$1" && pwd -P)
here=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd -P)
root=$(dirname -- "$here")
host=$build/gui-host
autoload=${GUI_AUTOLOAD:-$root/tools/autoload.php}
work=$(mktemp -d)
[ -n "$work" ] && [ -d "$work" ] || exit 1
pid=
log=$work/none.host.log
cleanup() {
    [ -n "$pid" ] && kill "$pid" 2> /dev/null || true
    case $work in /*/tmp.*) rm -rf "$work" ;; esac
}
trap cleanup EXIT
# GUI_TEST=1: the host logs the texts of the surface too, and where they are, which point_of reads
export GDK_BACKEND=x11 GTK_A11Y=none G_MESSAGES_DEBUG=gui GUI_TEST=1 XDG_CONFIG_HOME="$work/config" XDG_DATA_HOME="$work/data"
cd "$here"

fail() {
    echo "contextmenu: FAIL: $*" >&2
    [ -f "$log" ] && grep -v 'surface [0-9]* text' "$log" | tail -n 30 | sed 's/^/contextmenu:   host: /' >&2
    exit 1
}

# The PHP to run the application with: one that loads the checkout and has the dom extension HtmlRenderer
# needs (Dom\HTMLDocument, PHP 8.4)
loads() { # loads <php command...>: it runs the checkout's HTML views
    "$@" -r 'require $argv[1]; exit(class_exists(Dom\HTMLDocument::class) ? 0 : 1);' "$autoload" > /dev/null 2>&1
}
how='runtime/build-php.sh --version 8.5 --extensions dom --out <path> builds one (the embedded runtime, static)'
php=${CONTEXTMENU_PHP:-${GUI_TEST_PHP:-}}
if [ -n "$php" ]; then
    # The command's first word: "mac php", "/path/to/php -n" are commands with arguments
    command -v "${php%% *}" > /dev/null 2>&1 || fail "no PHP at ${php%% *} (CONTEXTMENU_PHP, GUI_TEST_PHP): $how"
    # shellcheck disable=SC2086
    loads $php || fail "$php ($($php -r 'echo PHP_VERSION;' 2> /dev/null)) cannot run $autoload's HTML views: it needs PHP 8.4 with dom; $how"
elif loads php; then
    php=php
elif command -v mac > /dev/null 2>&1 && loads mac php; then
    php='mac php'
else
    fail "no php here runs $autoload's HTML views (PHP 8.4 with dom): set CONTEXTMENU_PHP or GUI_TEST_PHP; $how"
fi
echo "contextmenu: php: $php ($($php -r 'echo PHP_VERSION;'))"

tries=0
until xdotool getdisplaygeometry > /dev/null 2>&1; do
    tries=$((tries + 1))
    [ "$tries" -lt 40 ] || fail 'the virtual display never came up'
    sleep 0.25
done

# await <what> <grep -E pattern>: the host's log has it within 30 s
await() {
    started=$(date +%s)
    until grep -Eq "$2" "$log"; do
        kill -0 "$pid" 2> /dev/null || fail "$1: the host exited"
        [ $(($(date +%s) - started)) -lt 30 ] || fail "$1: not in the host's log after 30 s"
        sleep 0.2
    done
}

# start <name> <php args...>: the host running the application with $php, which `mac` reaches through the address
# the host gives (OrbStack forwards the machine's localhost); `mac` passes no environment, so the address and token
# go on its command line
start() {
    name=$1
    shift
    # A log per run, all of them checked for criticals at the end
    log=$work/$name.host.log
    : > "$log"
    "$host" --dev -- sh -c 'exec '"$run"' -d display_errors=stderr "$@"' sh "$@" > "$log" 2>&1 &
    pid=$!
    await 'the hello' 'sent hello, cell'
    started=$(date +%s)
    xid=
    until [ -n "$xid" ]; do
        xid=$(xdotool search --onlyvisible --pid "$pid" 2> /dev/null | tail -n 1 || true)
        [ $(($(date +%s) - started)) -lt 30 ] || fail "$name: no window"
        sleep 0.2
    done
}

# The command the host runs: `mac` passes no environment, so the address and token go on its command line (the inner
# sh expands them)
case $php in
    mac\ *) run="mac env GUI_ADDR=\"\$GUI_ADDR\" GUI_TOKEN=\"\$GUI_TOKEN\" ${php#mac }" ;;
    *) run=$php ;;
esac

# point_of <text>: where the surface draws <text>, the start of its baseline in pixels, as last drawn (GUI_TEST=1)
point_of() {
    sed -n "s/.*surface [0-9]* text at \(-*[0-9]*\),\(-*[0-9]*\): $1\$/\1 \2/p" "$log" | tail -n 1
}

# menu_ready <n>: the n-th context menu of this run is mapped and has the focus, for the keys (the host's log)
menu_ready() {
    started=$(date +%s)
    until [ "$(grep -c 'context menu mapped, the focus in it' "$log" || true)" -ge "$1" ]; do
        grep -q 'context menu .*, the focus not in it' "$log" && fail "context menu $1 did not take the focus"
        [ $(($(date +%s) - started)) -lt 30 ] || fail "context menu $1 not mapped with the focus after 30 s"
        sleep 0.1
    done
}

# right_click <x> <y>: xdotool, button 3, on that point of the surface, found from the point a move is sent at
right_click() {
    # The window the key one: a move is sent only then (or with a button held). A probe at the left edge, where the
    # surface has no control (a move onto one is a leave)
    xdotool windowfocus --sync "$xid" 2> /dev/null || true
    moves=$(grep -c 'sent pointer move' "$log" || true)
    xdotool mousemove --window "$xid" 25 300
    started=$(date +%s)
    until [ "$(grep -c 'sent pointer move' "$log" || true)" -gt "$moves" ]; do
        [ $(($(date +%s) - started)) -lt 10 ] || fail 'no pointer move sent for the mouse at 25,300 in the window'
        sleep 0.1
    done
    at=$(sed -n 's/.*sent pointer move .* at \(-*[0-9]*\),\(-*[0-9]*\)$/\1 \2/p' "$log" | tail -n 1)
    xdotool mousemove --window "$xid" $((25 + $1 - ${at% *})) $((300 + $2 - ${at#* })) click 3
}

start demo "$root/tools/html-demo.php"
await 'the link "a link"' 'surface [0-9]+ text at [0-9]+,[0-9]+: a link$'
link=$(point_of 'a link')
[ -n "$link" ] || fail 'no link "a link" on the surface'
echo "contextmenu: html-demo.php: the link \"a link\" at ${link% *},${link#* }"
right_click $((${link% *} + 8)) $((${link#* } - 4))
await 'the context menu of the link' 'context menu shown on canvas [0-9]+ at .*=Open Link; [^;]*=Copy Link Address'
menu=$(grep -E 'context menu shown on canvas' "$log" | tail -n 1 | sed 's/.*context menu shown on //')
echo "contextmenu:    a right-click (xdotool) on it showed the context menu: $menu"
copy_id=$(echo "$menu" | sed -n 's/.*; \([^;=]*\)=Copy Link Address.*/\1/p')
menu_ready 1
# The menu opens with its first item focused (GtkPopoverMenu): Down goes to the second
xdotool key --clearmodifiers Down Return
await 'Copy Link Address chosen' "sent contextmenu-select $copy_id\$"
await 'the clipboard message' 'clipboard: 20 characters'
copied=$(timeout 10 xclip -o -selection clipboard 2> /dev/null || true)
[ "$copied" = 'https://symfony.com/' ] || fail "xclip read \"$copied\" from the clipboard, not https://symfony.com/"
echo "contextmenu:    Down, Return chose Copy Link Address (contextmenu-select $copy_id): xclip reads $copied"
right_click $((${link% *} + 8)) $((${link#* } - 4))
started=$(date +%s)
until [ "$(grep -c 'context menu shown on canvas' "$log")" -ge 2 ]; do
    [ $(($(date +%s) - started)) -lt 30 ] || fail 'no second context menu'
    sleep 0.2
done
menu_ready 2
open_id=$(grep -E 'context menu shown on canvas' "$log" | tail -n 1 | sed -n 's/.*: \([^;=]*\)=Open Link.*/\1/p')
[ "$open_id" != "$(echo "$menu" | sed -n 's/.*: \([^;=]*\)=Open Link.*/\1/p')" ] || fail "the second menu has the ids of the first: $open_id"
xdotool key --clearmodifiers Return
await 'Open Link chosen' "sent contextmenu-select $open_id\$"
await 'the link followed' 'surface [0-9]+ text at .*: link https://symfony.com/$'
echo "contextmenu:    Return on a second menu chose Open Link (contextmenu-select $open_id): the application followed it (LinkEvent)"
kill "$pid"
wait "$pid" 2> /dev/null || true
pid=
if grep -H -e '-CRITICAL \*\*' -e '-WARNING \*\*' "$work"/*.host.log | grep -v libEGL >&2; then
    fail 'the host printed GTK or GLib criticals or warnings'
fi
echo 'contextmenu: PASS'
