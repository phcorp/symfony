#!/usr/bin/env bash
# Runs a guest script in the logged-on user's session of the Windows VM, where windows can open and take
# the foreground, and prints what it wrote. Over ssh: the ssh session is session 0, so the script runs as a
# scheduled task (LogonType Interactive) in session 1, and this waits for its done.txt.
#
# Usage: vm/session1.sh <script.ps1> [arguments for it…]
# The script is copied to C:\gui-vm\ and gets -Out C:\gui-vm\out; it writes <its name>.txt there,
# <its name>.exit (its exit code) and done.txt last. This exits with that code.
#
# GUI_VM_SSH (default user@192.168.64.3; `utmctl ip-address gui-windows` gives the address) and
# GUI_VM_KEY (default ~/.ssh/utm_windows) say how to reach the VM; the user is the logged-on one.
set -euo pipefail
target="${GUI_VM_SSH:-user@192.168.64.3}"
key="${GUI_VM_KEY:-$HOME/.ssh/utm_windows}"
wait_seconds="${GUI_VM_WAIT:-600}"
ssh_opts=(-i "$key" -o IdentitiesOnly=yes -o ConnectTimeout=15 -o ServerAliveInterval=30)
script="$1"
shift
name="$(basename "$script" .ps1)"
user="${target%@*}"

# Each goes into a single-quoted PowerShell string and a scheduled task's command line, split at spaces: only
# characters that mean nothing to either (no spaces, no quotes, no $ or ;), else this stops
plain() {
    case "$1" in
        '' | *[!A-Za-z0-9_.,:=+@\\/-]*) echo "session1: '$1': only letters, digits and _ . , : = + @ \\ / - please" >&2; exit 2 ;;
    esac
}
plain "$name"
plain "$user"
for argument in "$@"; do
    plain "$argument"
done

ssh "${ssh_opts[@]}" "$target" 'if not exist C:\gui-vm\out mkdir C:\gui-vm\out' > /dev/null
scp -q "${ssh_opts[@]}" "$script" "$target:C:/gui-vm/$name.ps1"

# The task's action: the script, -Out and the arguments as they are (checked above)
register="$(mktemp "${TMPDIR:-/tmp}/gui-vm.XXXXXX")"
[ -n "$register" ] || exit 1
trap 'rm -f -- "$register"' EXIT
cat > "$register" <<PS
Remove-Item -Force -ErrorAction SilentlyContinue C:\\gui-vm\\out\\done.txt, C:\\gui-vm\\out\\$name.txt, C:\\gui-vm\\out\\$name.exit
\$a = New-ScheduledTaskAction -Execute 'powershell.exe' -Argument '-NoProfile -ExecutionPolicy Bypass -WindowStyle Hidden -File C:\\gui-vm\\$name.ps1 -Out C:\\gui-vm\\out $*'
\$p = New-ScheduledTaskPrincipal -UserId $user -LogonType Interactive
Register-ScheduledTask -TaskName GuiVm -Action \$a -Principal \$p -Force | Out-Null
Start-ScheduledTask -TaskName GuiVm
PS
scp -q "${ssh_opts[@]}" "$register" "$target:C:/gui-vm/register.ps1"
ssh "${ssh_opts[@]}" "$target" 'powershell -NoProfile -ExecutionPolicy Bypass -File C:\gui-vm\register.ps1' > /dev/null

finished=
for _ in $(seq 1 $((wait_seconds / 5))); do
    sleep 5
    if ssh "${ssh_opts[@]}" "$target" 'if exist C:\gui-vm\out\done.txt echo done' 2> /dev/null | grep -q done; then
        finished=1
        break
    fi
done
ssh "${ssh_opts[@]}" "$target" "schtasks /delete /tn GuiVm /f > nul & type C:\\gui-vm\\out\\$name.txt" | tr -d '\r' || true
[ -n "$finished" ] || { echo "session1: $name did not finish within $wait_seconds s" >&2; exit 1; }
code="$(ssh "${ssh_opts[@]}" "$target" "type C:\\gui-vm\\out\\$name.exit" 2> /dev/null | tr -dc '0-9-')"
exit "${code:-1}"
