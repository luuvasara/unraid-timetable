#!/bin/bash
# shellcheck disable=SC2016  # the mutations are literal PHP code
# Mutation controls: each mutation puts a fixed bug back into a copy of the shipped code and the tests must FAIL on it;
# a mutation the tests do not catch means the test above it proves nothing. Run inside the build image:
# tests/in-container.sh tests/mutation-test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")/.." && pwd); fail=0
C=src/usr/local/emhttp/plugins/unraid-timetable/include/Collect.php
A=src/usr/local/emhttp/plugins/unraid-timetable/include/Analyse.php
R=src/usr/local/emhttp/plugins/unraid-timetable/include/Render.php
PL=src/usr/local/emhttp/plugins/unraid-timetable/include/Plan.php
mutate() {   # mutate <name> <file> <php expression on $s> <test command>
  local name=$1 file=$2 expr=$3 test=$4 w
  # a failed mktemp would leave w empty and the copy and the rm below would act on the wrong folder
  if ! w=$(mktemp -d) || [ -z "$w" ] || [ ! -d "$w" ]; then echo "FAIL mutation $name: no temp folder"; fail=1; return; fi
  cp -a "$HERE/." "$w/"
  php -r '$f = $argv[1]; $s = file_get_contents($f); $o = $s; '"$expr"'; if ($s === $o) { fwrite(STDERR, "mutation did not apply\n"); exit(3); } file_put_contents($f, $s);' "$w/$file" || { echo "FAIL mutation $name did not apply"; fail=1; rm -rf "$w"; return; }
  if (cd "$w" && eval "$test") >/dev/null 2>&1; then echo "FAIL mutation $name: tests still pass"; fail=1; else echo "ok   mutation $name: caught"; fi
  rm -rf "$w"
}
# baseline: unmutated, the tests must pass, or every mutation below would count as caught for nothing
if (cd "$HERE" && tests/run-tests.sh) >/dev/null 2>&1; then echo "ok   baseline: the tests pass unmutated"; else echo "FAIL baseline: the tests fail unmutated, the mutations prove nothing"; exit 1; fi
# 2026.12.11a: phantom jobs from templates whose container is gone
mutate templates-as-containers "$C" '$s = str_replace("\$emby = null;", "\$emby = null; foreach (\$tpl as \$n0 => \$t0) \$list[\$n0] ??= [\"image\" => \$t0[\"repo\"], \"running\" => true, \"config\" => \$t0[\"config\"]];", $s)' 'php tests/plan-test.php'
# 2026.12.11a: two containers on one settings file must be one job
mutate no-merge "$C" '$s = str_replace("if (\$merge && isset(\$this->appKeys", "if (false && isset(\$this->appKeys", $s)' 'php tests/plan-test.php'
# 2026.12.11a: the old note that called every folder off the pool an array folder
mutate old-note "$C" '$s = str_replace("\" . \$this->notOnPoolWords(\$c[\x27config\x27]) . \x27.\x27;", "is not on a pool, and reading it from an array disk would wake that disk.\";", $s)' 'php tests/plan-test.php'
# 2026.12.11a: Plex matched by substring (plex-utills, plex-dbrepair taken for Plex servers)
mutate plex-substring "$C" '$s = str_replace("if (in_array(\$last, \$names, true)) return \$k;", "if (\$k === \"plex\" ? str_contains(\$i, \"plex\") : in_array(\$last, \$names, true)) return \$k;", $s)' 'php tests/plan-test.php'
# 2026.12.11a: a stopped container without autostart must not count
mutate stopped-counts "$C" '$s = str_replace("if (!\$k[\x27running\x27] && !\$this->autostarts(\$name))", "if (false)", $s)' 'php tests/plan-test.php'
# 2026.12.11a: a merged app job must meet a backup that stops any of its containers
mutate first-container-only "$A" '$s = str_replace("\$x[\x27containers\x27] ?? ", "null ?? ", $s)' 'php tests/plan-test.php'
# 2026.12.11a: a scrub or balance of a gone pool must not be a job
mutate gone-pool-is-job "$C" '$s = str_replace("if (\$this->deviceGone(\$name, \$disk))", "if (false)", $s)' 'php tests/plan-test.php'
# 2026.12.11a: an array slot that is empty (DISK_NP) counts as gone
mutate empty-slot-exists "$C" '$s = str_replace("!str_starts_with((string)(\$d[\x27status\x27] ?? \x27\x27), \x27DISK_NP\x27)", "true", $s)' 'php tests/plan-test.php'
# 2026.12.11a: a scrub or balance of a device with another file system must not be a job, and the label takes the device's own
mutate fs-from-cron-line "$C" '$s = str_replace("elseif (\$fs !== null && \$fs !== \$want)", "elseif (false)", $s)' 'php tests/plan-test.php'
mutate label-from-cron-line "$C" '$s = str_replace("(\$fs === \$want ? \" (\$fs)\" : \x27\x27)", "\" (\$want)\"", $s)' 'php tests/plan-test.php'
# 2026.12.11a: emhttpd quotes the section names of disks.ini; unquoted lookups called every array disk gone
mutate quoted-sections "$C" '$s = str_replace("[trim((string)\$n, \x27\"\x27)]", "[(string)\$n]", $s)' 'php tests/plan-test.php'
# 2026.12.11a (CodeRabbit): the last pool removed leaves an empty pools folder; a line outside /etc/cron.d/root is not removed by update_cron
mutate empty-pools-unknown "$C" '$s = str_replace("elseif (\$f === [] && is_dir(", "elseif (false && is_dir(", $s)' 'php tests/plan-test.php'
mutate spool-told-update-cron "$A" '$s = str_replace("(\$g[\x27file\x27] === \x27/etc/cron.d/root\x27 ?", "(true ?", $s)' 'php tests/plan-test.php'
# 2026.12.11a: no quiet hours is the default and a real choice
mutate quiet-job-any-hour "$PL" '$s = str_replace("fn(\$x) => \$noisy || self::circ(\$x, \$cur) <= 180", "fn(\$x) => true", $s)' 'php tests/plan-test.php'
mutate none-heard-near-only "$PL" '$s = str_replace("fn(\$x) => \$noisy || self::circ(", "fn(\$x) => !\$noisy || self::circ(", $s)' 'php tests/plan-test.php'
mutate default-nights "$R" '$s = str_replace("\x27quiet\x27] : \x27none\x27", "\x27quiet\x27] : \x27nights\x27", $s)' 'php tests/plan-test.php'
mutate none-is-nights "$PL" '$s = str_replace("\x27none\x27 => [0, 0]", "\x27none\x27 => [22, 8]", $s)' 'php tests/plan-test.php'
mutate none-keeps-quiet-line "$R" '$s = str_replace("if (!\$none) \$o .= \x27<li>Hours a week", "\$o .= \x27<li>Hours a week", $s)' 'php tests/plan-test.php'
# 2026.12.11b: a plan is never worse than doing nothing: the per-move cost guard, and the guard on the whole plan (a safety net behind the first, so only removing both is caught)
mutate no-move-cost-guard "$PL" '$s = str_replace("if (!\$free && self::score(\$pairs) > self::score(\$cur)) return false;", "", $s)' 'php tests/plan-test.php'
mutate no-either-guard "$PL" '$s = str_replace("if (!\$free && self::score(\$pairs) > self::score(\$cur)) return false;", "", $s); $s = str_replace("if (\$moves && (\$sa > \$sb ||", "if (false && (\$sa > \$sb ||", $s)' 'php tests/plan-test.php'
mutate no-tradeoff-line "$R" '$s = str_replace("\$o .= \$this->tradeoff(\$m, \$p, \$mv[\x27id\x27]);", "", $s)' 'php tests/plan-test.php'
# 2026.12.11c (CodeRabbit F21/F28): the 7-day parity guard is read at each start (+1 s, when crond runs it), not at noon
CR=src/usr/local/emhttp/plugins/unraid-timetable/include/Cron.php
mutate every7-at-noon "$CR" '$s = str_replace("intdiv(\$t + self::START_DELAY - \$every7Base, 86400)", "intdiv(strtotime(\"12:00\", \$t) - \$every7Base, 86400)", $s)' 'php tests/unit.php'
mutate every7-no-delay "$CR" '$s = str_replace("public const START_DELAY = 1;", "public const START_DELAY = 0;", $s)' 'php tests/unit.php'
# 2026.12.11c (F25): a single value with a step is that value alone in dcron, not value-to-end
mutate step-to-end "$CR" '$s = str_replace("\$a = \$b = self::value(\$part,", "\$b = \$hi; \$a = self::value(\$part,", $s)' 'php tests/unit.php'
# 2026.12.11c (U7): a range may wrap (23-7/2)
mutate no-wrap "$CR" '$s = str_replace("if (\$a > \$top) \$a = \$lo;", "throw new InvalidArgumentException(\"runs backwards\");", $s)' 'php tests/unit.php'
mutate wrap-step-restarts "$CR" '$s = str_replace("for (\$i = 0; \$i < count(\$seq); \$i += \$step) \$set[\$seq[\$i]] = true;", "foreach (\$seq as \$v) if ((\$v - \$seq[0]) % \$step === 0) \$set[\$v] = true;", $s)' 'php tests/unit.php'
# 2026.12.11c (U9): a line with both day fields set never runs in Unraid's crond (other crons: either day)
mutate both-days-either "$CR" '$s = str_replace("else \$ok = false;   // both set", "else \$ok = \$domHit || \$dowHit;   // both set", $s)' 'php tests/unit.php'
# 2026.12.11c (U8): @daily and the like are periods from the last run, not clock times; refused without ID=
mutate macro-at-midnight "$CR" '$s = str_replace("\$l = [\x27expr\x27 => \$macro,", "\$l = [\x27expr\x27 => [\"@hourly\" => \"0 * * * *\", \"@daily\" => \"0 0 * * *\", \"@weekly\" => \"0 0 * * 0\", \"@monthly\" => \"0 0 1 * *\", \"@yearly\" => \"0 0 1 1 *\", \"@noauto\" => \"0 0 1 1 *\"][\$macro],", $s)' 'php tests/unit.php'
mutate macro-drawn "$C" '$s = str_replace("if ((\$l[\x27macro\x27] ?? null) !== null) {", "if (false) {", $s)' 'php tests/collect-test.php'
mutate macro-unnamed-runs "$CR" '$s = str_replace("return \$id !== null ? \$l : \$l + [\x27error\x27", "return true ? \$l : \$l + [\x27error\x27", $s)' 'php tests/unit.php && php tests/collect-test.php'
# 2026.12.11c (U4): run-parts runs only executable regular files without a backup suffix
mutate runparts-any-mode "$C" '$s = str_replace("if (!is_executable(\$f)) return \x27not executable\x27;", "", $s)' 'php tests/collect-test.php'
mutate runparts-no-suffixes "$C" '$s = str_replace("if (strlen(\$b) > strlen(\$sfx) && str_ends_with", "if (false && str_ends_with", $s)' 'php tests/collect-test.php'
# 2026.12.11c (F15): overlaps are counted as they are found, never kept as one list of every pair
mutate overlaps-listed "$A" '$s = str_replace("if (\$each !== null) \$each(...\$t); else \$out[] = \$t;", "\$out[] = \$t; if (\$each !== null) \$each(...\$t);", $s)' 'php tests/hostile-test.php'
mutate bands-all-pairs "$R" '$s = str_replace("if (\$bands[\$k][5]++ < self::BAND_PAIRS)", "\$bands[\$k][5]++; if (true)", $s)' 'php tests/hostile-test.php'
# 2026.12.11c (F11, F14): focus ring after the day-button reset, day headings back in print
mutate focus-before-reset src/usr/local/emhttp/plugins/unraid-timetable/assets/timetable.css '$s = str_replace("  .tt .tt-daypick .tt-dp:focus-visible { outline: 3px solid var(--tt-warn); outline-offset: 2px; }\n", "", $s); $s = str_replace(".tt .tt-scroll:focus-visible {", ".tt .tt-scroll:focus-visible, .tt .tt-dp:focus-visible {", $s)' 'php tests/render-test.php'
mutate print-no-headings src/usr/local/emhttp/plugins/unraid-timetable/assets/timetable.css '$s = str_replace("    .tt.tt-js .tt-dayh { position: static;", "    .tt.tt-js .tt-dayx { position: static;", $s)' 'php tests/render-test.php'
# 2026.12.11c (F27): a failed install on the server must fail vm-deploy.sh
mutate deploy-no-pipefail tests/vm-deploy.sh '$s = str_replace("\"bash -o pipefail -c \x27plugin install /tmp/\$NAME.plg 2>&1 | tail -n 25\x27\"", "\"plugin install /tmp/\$NAME.plg 2>&1 | tail -n 25\"", $s)' 'bash tests/vm-deploy-test.sh'
# 2026.12.11d (audit T1): the cumulative part only on the days a check can be unfinished, from var.ini and the schedule
mutate window-every-day "$CR" '$s = str_replace("case \x27dates\x27: return isset(", "case \x27dates\x27: return true || isset(", $s)' 'php tests/audit-test.php'
mutate window-ignores-resync "$C" '$s = str_replace("if ((\$resync[\x27pos\x27] ?? 0) > 0) {", "if (false) {", $s)' 'php tests/audit-test.php'
mutate window-past-starts "$C" '$s = str_replace("\$resync !== null ? \$this->now : \$this->now - 62 * 86400", "\$this->now - 62 * 86400", $s)' 'php tests/audit-test.php'
# 2026.12.11d (audit M6): no parity disk and no array disk: no parity check
mutate parity-without-parity "$C" '$s = str_replace("if (\$a === null || \$a[\x27parity\x27]) return;", "return;", $s)' 'php tests/audit-test.php'
# 2026.12.11d (audit T6): parity length on the current parity size, a capped check says per part and in total
mutate history-any-size "$C" '$s = str_replace("if (\$size > 0 && (int)trim(\$f[6] ?? \x270\x27) !== \$size)", "if (false)", $s)' 'php tests/audit-test.php'
mutate capped-as-measured "$R" '$s = str_replace("return \$total > \$sec ? self::dur(\$sec) . \x27 per part, \x27", "return false ? self::dur(\$sec) . \x27 per part, \x27", $s)' 'php tests/audit-test.php'
# 2026.12.11d (audit T6): Appdata Backup stops the running containers Docker lists, not the names in its settings
mutate ab-settings-names "$C" '$s = str_replace("\$names = \$docker !== null ? array_map(", "\$names = false ? array_map(", $s)' 'php tests/audit-test.php'
mutate ab-idle-stopped "$C" '$s = str_replace("if (\$docker !== null && (\$docker[\$n][\x27state\x27] ?? \x27\x27) !== \x27running\x27)", "if (false)", $s)' 'php tests/audit-test.php'
# 2026.12.11d (audit T6 kind): a check that pauses is compared with the next start by its whole length
mutate repeat-first-part "$A" '$s = str_replace("(int)(\$j[\x27duration\x27][\x27sec\x27] ?? 0), (int)(\$j[\x27duration\x27][\x27total\x27] ?? 0));", "(int)(\$j[\x27duration\x27][\x27sec\x27] ?? 0));", $s)' 'php tests/audit-test.php'
# 2026.12.11d (audit M7): repeats counted in days, not in runs
mutate repeats-in-runs "$R" '$s = str_replace("\$n = isset(\$w[\x27days\x27]) ? \$w[\x27days\x27] - 1 : \$w[\x27count\x27] - 1;", "\$n = \$w[\x27count\x27] - 1;", $s)' 'php tests/audit-test.php'
# the read-only check must still see exec( and a curl POST next to the allowed curl_exec
mutate lint-exec "$C" '$s = str_replace("private function containers(): ?array\n    {", "private function containers(): ?array\n    {\n        exec(\"true\");", $s)' 'bash tests/run-tests.sh'
mutate lint-curl-post "$C" '$s = str_replace("CURLOPT_RETURNTRANSFER => true,", "CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,", $s)' 'bash tests/run-tests.sh'
[ $fail = 0 ] && echo "ALL MUTATIONS CAUGHT" || echo "MUTATION CONTROLS FAILED"
exit $fail
