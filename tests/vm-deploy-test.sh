#!/bin/bash
# vm-deploy-test.sh - tests/vm-deploy.sh must fail when the install on the server fails. ssh and scp are stand-ins that run
# the "remote" command here with bash, and plugin is a stand-in that fails (or succeeds); nothing leaves this machine.
set -uo pipefail
HERE=$(cd "$(dirname "$0")/.." && pwd); fail=0
if ! T=$(mktemp -d) || [ -z "$T" ] || [ ! -d "$T" ]; then echo "FAIL vm-deploy-test: no temp folder"; exit 1; fi
trap 'rm -rf "$T"' EXIT
mkdir -p "$T/repo/tests" "$T/repo/packages" "$T/bin"
cp "$HERE/tests/vm-deploy.sh" "$T/repo/tests/"
printf '<!ENTITY version   "2000.01.01a">\n' > "$T/repo/unraid-timetable.plg"
: > "$T/repo/packages/unraid-timetable-2000.01.01a-x86_64-1.txz"
# ssh -p PORT DEST CMD: run the install command here (only that one: the mkdir on /boot is skipped); scp: do nothing
# shellcheck disable=SC2016  # the stub script is written literally; its $1 is expanded when it runs
printf '#!/bin/bash\nshift 3; case "$1" in *"plugin install"*) exec bash -c "$1" ;; esac\nexit 0\n' > "$T/bin/ssh"
printf '#!/bin/bash\nexit 0\n' > "$T/bin/scp"
chmod +x "$T/bin/ssh" "$T/bin/scp"
for want in fail ok; do
  if [ $want = fail ]; then printf '#!/bin/bash\necho "plugin: install failed"\nexit 1\n' > "$T/bin/plugin"; else printf '#!/bin/bash\necho "plugin: installed"\n' > "$T/bin/plugin"; fi
  chmod +x "$T/bin/plugin"
  PATH="$T/bin:$PATH" bash "$T/repo/tests/vm-deploy.sh" 22 root@test >/dev/null 2>&1; rc=$?
  if { [ $want = fail ] && [ $rc -ne 0 ]; } || { [ $want = ok ] && [ $rc -eq 0 ]; }; then :; else echo "FAIL vm-deploy: plugin $want gave exit $rc"; fail=1; fi
done
[ $fail = 0 ] && echo "ok   vm-deploy: a failed install on the server fails the script, a good one passes"
exit $fail
