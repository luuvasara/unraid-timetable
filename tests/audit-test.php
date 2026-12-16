<?php
/* Cases the page showed wrong before 2026.12.11d, each as a test on example data of a server with that setup:
 * tests/fixtures/cumulative (Unraid's cumulative parity check, no check unfinished, 24 TB parity with an older
 * 16 TB history, an Appdata Backup list with gone and idle containers) and tests/fixtures/noparity (pools only, no parity
 * disk and no array, an old parity schedule and history left on the flash drive).
 * Run: php tests/audit-test.php  (exit 0 = all passed). */
date_default_timezone_set('Europe/Helsinki');
$P = dirname(__DIR__) . '/src/usr/local/emhttp/plugins/unraid-timetable/include';
require_once "$P/Render.php";

$fail = 0; $n = 0;
function ok(bool $c, string $what, $got = null): void
{
    global $fail, $n; $n++;
    if ($c) return;
    $fail++;
    echo "FAIL $what" . ($got === null ? '' : ' -> ' . json_encode($got, JSON_UNESCAPED_SLASHES)) . "\n";
}
$work = dirname(__DIR__) . '/tests/.work';
@mkdir($work, 0755, true);
/** A copy of a fixture with some files replaced, for a variant of the same server. */
function variant(string $from, string $name, array $files): string
{
    global $work;
    $d = "$work/fixture-$name";
    if (is_dir($d)) exec('rm -rf ' . escapeshellarg($d));
    exec('cp -a ' . escapeshellarg($from) . ' ' . escapeshellarg($d));
    foreach ($files as $f => $text) file_put_contents("$d$f", $text);
    return $d;
}
/** Jobs, warnings and the rendered pages of a fixture at a time. TtView keeps its model per request, so it is reset. */
function look(string $root, int $now): array
{
    global $work;
    (new ReflectionProperty(TtView::class, 'model'))->setValue(null, null);
    $doc = "$work/docroot-audit";
    foreach (['dynamix/ParityCheck.page' => 'Menu="Scheduler:1"', 'dynamix/MoverSettings.page' => 'Menu="Scheduler:2"', 'appdata.backup/AB.Main.page' => 'Menu="Utilities"'] as $f => $menu) {
        @mkdir(dirname("$doc/plugins/$f"), 0755, true);
        file_put_contents("$doc/plugins/$f", "$menu\nTitle=\"x\"\n---\n");
    }
    $v = new TtView($doc, ['time' => '%R']);
    $m = $v->model($root, $now);
    $by = [];
    foreach ($m['jobs'] as $j) $by[$j['title']] = $j;
    return ['m' => $m, 'by' => $by, 'timeline' => $v->timeline(), 'list' => $v->listView()];
}
function runs(array $j, int $from, int $to): array
{
    return TtCron::expand($j['schedule']['parsed'], $from, $to, 1000, $j['schedule']['guard'] ?? null, $j['schedule']['every7Base'] ?? null);
}
$F = dirname(__DIR__) . '/tests/fixtures';

/* ---------- T1: the cumulative part only on the days a check can be unfinished ---------- */
$now = strtotime('2026-12-11 18:09');   // a Friday; the last check (Dec 7) finished on Dec 9, the next starts Jan 7
$r = look("$F/cumulative", $now);
$win = $r['by']['Parity check, cumulative part'] ?? null;
$chk = $r['by']['Parity check'] ?? null;
ok($win !== null && $chk !== null, 'the check and its cumulative part are jobs', array_keys($r['by']));
$w35 = $win ? runs($win, $now, $now + 35 * 86400) : [];
ok(array_map(fn($t) => date('Y-m-d H:i', $t), $w35) === ['2027-01-08 00:30', '2027-01-09 00:30'],
    'the cumulative part runs only on the two days after the Jan 7 start that the 44 h check needs, not every day', array_map(fn($t) => date('Y-m-d H:i', $t), $w35));
ok($win && TtAnalyse::nextRun($win, $now) === strtotime('2027-01-08 00:30'), 'its next run is the day after the next check, not tonight', $win ? date('Y-m-d H:i', (int)TtAnalyse::nextRun($win, $now)) : null);
$today = array_filter($r['m']['windows'], fn($x) => $x[0] === ($win['id'] ?? ''));
ok(!$today, 'no bar for it in the next 7 days (no check is unfinished)', array_values($today));
$mine = array_filter($r['m']['warnings'], fn($w) => in_array($win['id'] ?? '', $w['jobs'], true) && $w['rule'] !== 'array-manual');
ok($mine && !array_filter($mine, fn($w) => ($w['days'] ?? $w['count']) > 2), 'its findings happen on 2 days at most in 35, not every day', array_map(fn($w) => [$w['rule'], $w['count'], $w['days'] ?? null], array_values($mine)));
ok($win && str_contains($win['conditional'], 'on the days after each scheduled check'), 'the list says on which days it is counted', $win['conditional'] ?? null);
ok($win && $win['schedule']['text'] === 'every day at 00:30', 'its cron schedule is still said as written', $win['schedule']['text'] ?? null);
// a check that is done is done: three days after the Dec 7 start, mdResyncPos=0, no part on Dec 9
$r2 = look("$F/cumulative", strtotime('2026-12-08 18:00'));
$w2 = $r2['by']['Parity check, cumulative part'];
ok(!runs($w2, strtotime('2026-12-08 18:00'), strtotime('2026-12-10 00:00')), 'a check that var.ini says is not unfinished has no parts left after its start (Dec 9)', array_map(fn($t) => date('Y-m-d H:i', $t), runs($w2, strtotime('2026-12-08 18:00'), strtotime('2026-12-10 00:00'))));
// a check that is unfinished now (paused half way): its parts from tomorrow until what is left is used up
$half = variant("$F/cumulative", 'paused', ['/var/local/emhttp/var.ini' => str_replace('mdResyncPos="0"', 'mdResyncPos="11718885350"', file_get_contents("$F/cumulative/var/local/emhttp/var.ini"))]);
$r3 = look($half, $now);
$w3 = $r3['by']['Parity check, cumulative part'];
ok(array_map(fn($t) => date('Y-m-d H:i', $t), runs($w3, $now, $now + 7 * 86400)) === ['2026-12-12 00:30', '2026-12-13 00:30'],
    'a paused check half done: the parts of the next two days (79200 s left in 16 h windows)', array_map(fn($t) => date('Y-m-d H:i', $t), runs($w3, $now, $now + 7 * 86400)));
ok(str_contains($w3['conditional'], 'unfinished now (50 % done, paused)'), 'the list says a check is unfinished now', $w3['conditional']);
// without var.ini the state is not known: the days after a start that may still run are kept
$nov = variant("$F/cumulative", 'novar', []);
unlink("$nov/var/local/emhttp/var.ini");
$r4 = look($nov, strtotime('2026-12-08 18:00'));
ok(count(runs($r4['by']['Parity check, cumulative part'], strtotime('2026-12-08 18:00'), strtotime('2026-12-10 00:00'))) === 1, 'without var.ini, the Dec 9 part of the Dec 7 check is kept (not known to be done)');

/* ---------- T6: measured length of the current parity size; a capped check says so ---------- */
$d = $chk['duration'] ?? [];
ok(($d['total'] ?? 0) === 158400 && ($d['samples'] ?? 0) === 1, 'measured: the one finished check of the 24 TB parity (158400 s), not the median of older 16 TB ones', $d);
ok(($d['sec'] ?? 0) === 16 * 3600, 'its first part ends at the 16:30 pause', $d);
ok(str_contains($d['note'] ?? '', '4 finished checks of another size left out') && str_contains($d['note'] ?? '', 'pauses at 16:30 (the cumulative parity check setting)'), 'the note says what was left out and what caps it', $d['note'] ?? null);
ok(str_contains($r['list'], '16 h per part, 44 h in total (measured)'), 'the list says 16 h per part and 44 h in total, not "16 h (measured)"', null);
ok(!str_contains($r['list'], '>16 h (measured)'), 'no bare "16 h (measured)" in the list');
// Appdata Backup: only containers that exist and run are stopped
$ab = $r['by']['Appdata backup'] ?? [];
ok(($ab['stops'] ?? null) === ['plex', 'example-jellyfin', 'example-sonarr', 'example-radarr', 'bazarr', 'example-emby', 'jellyfin-old', 'example-unlisted'],
    'backup stops the running containers that exist (its own order, then the ones it has no entry for), not gone, created, exited or paused ones', $ab['stops'] ?? null);
ok(str_contains($ab['note'] ?? '', 'Stops 8 containers') && str_contains($ab['note'] ?? '', '(the running ones of the 11 containers it backs up, as they run now;') && str_contains($ab['note'] ?? '', '3 that are not running now (created, exited or paused) are left as they are'), 'the note counts the running ones and says why the others are left', $ab['note'] ?? null);
ok(!str_contains($ab['note'] ?? '', 'example-imageonly') && !str_contains($ab['note'] ?? '', 'tracker'), 'a name in its settings with no container is not named');

// a check that pauses is compared with the next start by when it ends, not its first part: Sunday and Tuesday ticked,
// 44 h of work from Sunday 00:30 in 16 h windows ends Tuesday 12:30, after the next start (with 16 h it looked 32 h apart)
$st = variant("$F/cumulative", 'suntue', ['/boot/config/plugins/dynamix/parity-check.cron' => str_replace('30 0 7 * *', '30 0 * * 0,2', file_get_contents("$F/cumulative/boot/config/plugins/dynamix/parity-check.cron")),
    '/etc/cron.d/root' => str_replace('30 0 7 * *', '30 0 * * 0,2', file_get_contents("$F/cumulative/etc/cron.d/root"))]);
$rs = look($st, $now);
$rep = array_values(array_filter($rs['m']['warnings'], fn($w) => $w['rule'] === 'parity-repeat'));
preg_match('/a check takes about [^.;]*? here/', $rs['timeline'], $said);
ok($rep && ($said[0] ?? '') === 'a check takes about 44 h (60 h from start to end, with its pauses) here', 'Sunday and Tuesday ticked: the 44 h check is still running into the next start, and the text says how long it runs with its pauses', [array_column($rep, 'title'), $said[0] ?? null]);

/* ---------- M7: repeats are counted in days ---------- */
$mp = array_values(array_filter($r['m']['warnings'], fn($w) => $w['rule'] === 'mover-parity' && in_array($chk['id'], $w['jobs'], true)));
ok($mp && ($mp[0]['days'] ?? 0) === 1 && $mp[0]['count'] > 1, 'the check meets many mover runs on one day: one day', $mp[0] ?? null);
// the text between a finding's title and its reason: when it happens next, and on how many more days
$next = function (string $title) use ($r): ?string {
    $t = strip_tags($r['timeline']);
    $i = strpos($t, $title);
    return $i === false ? null : substr($t, $i + strlen($title), (int)strpos($t, 'A running check', $i) - $i - strlen($title));
};
ok($next('Parity check and Mover (Mover Tuning) run at the same time') === 'Next: Thu 7 Jan 00:30&ndash;01:17 (47 min)', 'the check meets the mover 17 times in one night: no "and 16 more times"', $next('Parity check and Mover (Mover Tuning) run at the same time'));
ok($next('Parity check, cumulative part and Mover (Mover Tuning) run at the same time') === 'Next: Fri 8 Jan 00:30&ndash;01:17 (47 min), and on 1 more day in the next 35 days', 'the cumulative part meets the mover on two days, many times each: "and on 1 more day"', $next('Parity check, cumulative part and Mover (Mover Tuning) run at the same time'));
ok(!str_contains($r['timeline'], 'more time'), 'no "N more times" anywhere', null);

/* ---------- M6: no parity disk ---------- */
$kn = strtotime('2026-12-11 18:12');
$k = look("$F/noparity", $kn);
$par = array_filter($k['m']['jobs'], fn($j) => $j['category'] === 'parity');
ok(!$par, 'no parity check on a server with no parity disk and no array disk', array_column($par, 'title'));
ok((bool)array_filter($k['m']['notes'], fn($x) => str_contains($x, 'No parity check is shown') && str_contains($x, '/boot/config/plugins/dynamix/parity-check.cron:2')), 'a note says why the schedule is not shown, with its file', $k['m']['notes']);
$hit = array_filter($k['m']['warnings'], fn($w) => (bool)array_filter($w['jobs'], fn($id) => str_contains($id, 'parity')));
ok(!$hit, 'no finding names a parity check', array_column($hit, 'title'));
ok(!str_contains($k['timeline'], 'Parity check (') && !str_contains($k['list'], '<strong>Parity check</strong>') && !str_contains($k['list'], '10 h 27 min'), 'no parity check in Later this month or the list');
// no parity disk but data disks: the check is a read-check of those disks
$rc = variant("$F/noparity", 'readcheck', ['/var/local/emhttp/disks.ini' => file_get_contents("$F/noparity/var/local/emhttp/disks.ini") . "[\"disk1\"]\nname=\"disk1\"\nsize=\"3907018532\"\nstatus=\"DISK_OK\"\ntype=\"Data\"\nfsType=\"xfs\"\n"]);
$k2 = look($rc, $kn);
ok(isset($k2['by']['Read-check']) && str_contains($k2['by']['Read-check']['description'] ?? '', 'no parity disk'), 'no parity but a data disk: shown as a read-check of the array disks', array_keys($k2['by']));

/* ---------- R16: review of 2026.12.16a (each positive case is the input the page showed wrong) ---------- */
$cron = file_get_contents("$F/cumulative/etc/cron.d/root"); $pcron = file_get_contents("$F/cumulative/boot/config/plugins/dynamix/parity-check.cron");
$var = file_get_contents("$F/cumulative/var/local/emhttp/var.ini");
$dates = fn(array $j, int $a, int $b) => array_map(fn($t) => date('Y-m-d H:i', $t), runs($j, $a, $b));
// a check running now inside its window: only the rest of today's window is left to work in. 70 % done at 10:00 in the
// 00:30-16:30 window of a 44 h check: 13.2 h left, 6.5 h of them today, so tomorrow's part is needed too
$v = variant("$F/cumulative", 'r16-running', ['/var/local/emhttp/var.ini' => str_replace(['mdResync="0"', 'mdResyncPos="0"'], ['mdResync="1"', 'mdResyncPos="16406439490"'], $var)]);
$t16 = strtotime('2026-12-16 10:00');
$w = look($v, $t16)['by']['Parity check, cumulative part'];
ok($dates($w, $t16 - 86400, $t16 + 7 * 86400) === ['2026-12-16 00:30', '2026-12-17 00:30'], 'a check 70 % done at 10:00 in its window: the window of today and of tomorrow (13.2 h left, 6.5 h fit today)', $dates($w, $t16 - 86400, $t16 + 7 * 86400));
// Unraid's every-7th-day resume counts from the start of the check it resumes, not from the last check's sbSynced
$e7 = '[[ $(((($(date +%s)-$(grep -Pom1 "^sbSynced=\K.*" /proc/mdstat))/86400)%7)) -eq 0 ]] && /usr/local/emhttp/webGui/scripts/parity_control resume &> /dev/null || :';
$plain = '30 0 * * * /usr/local/emhttp/webGui/scripts/parity_control resume &> /dev/null';
$v = variant("$F/cumulative", 'r16-every7', ['/etc/cron.d/root' => str_replace($plain, "30 0 * * * $e7", $cron), '/boot/config/plugins/dynamix/parity-check.cron' => str_replace($plain, "30 0 * * * $e7", $pcron),
    '/var/local/emhttp/var.ini' => preg_replace('/^sbSynced=.*$/m', 'sbSynced="' . mktime(0, 30, 1, 11, 7, 2026) . '"', $var)]);
$t1 = strtotime('2026-12-01 12:00');
$w = look($v, $t1)['by']['Parity check, cumulative part'];
ok(($w['schedule']['guard']['inner']['kind'] ?? '') === 'every7', 'the resume line has the every-7th-day guard', $w['schedule']['guard'] ?? null);
ok($dates($w, $t1, strtotime('2027-01-01')) === ['2026-12-14 00:30', '2026-12-21 00:30'], 'every 7th day from the Dec 7 start (Dec 14, 21), not from the Nov 7 sbSynced (Dec 12, 19)', $dates($w, $t1, strtotime('2027-01-01')));
// Jellyfin names its task files new Guid(Id) + ".js", the dashed form
$jf = variant("$F/busy", 'r16-jellyfin', []);
foreach (glob("$jf/mnt/fast/appdata/example-jellyfin/data/*/ScheduledTasks/*.js") as $f) {
    $h = basename($f, '.js');
    rename($f, dirname($f) . '/' . substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20) . '.js');
}
$jt = fn(string $root) => array_values(array_map(fn($j) => $j['title'] . ' ' . $j['schedule']['expr'], array_filter((new TtCollect($root, strtotime('2026-12-10 12:00')))->collect()['jobs'], fn($j) => str_starts_with($j['title'], 'Jellyfin: '))));
ok(count($jt("$F/busy")) === 2 && $jt($jf) === $jt("$F/busy"), 'Jellyfin task files with dashed names (as Jellyfin writes them) give the same jobs as the 32-digit form', [$jt($jf), $jt("$F/busy")]);
// a share whose cache mode is missing or not one Unraid writes: where its data lives is not known
$sh = fn(string $file, string $text) => (new TtCollect(variant("$F/busy", 'r16-share', [$file => $text]), strtotime('2026-12-10 12:00')))->storageOf('/mnt/user/exampleshare/x');
ok($sh('/boot/config/shares/exampleshare.cfg', "shareUseCache=\"\"\nshareCachePool=\"fast\"\n") === null, 'shareUseCache="" in the share\'s .cfg: not known (was: on pool fast only)');
ok($sh('/boot/config/shares/exampleshare.cfg', "shareUseCache=\"auto\"\nshareCachePool=\"fast\"\n") === null, 'an unknown cache mode word: not known');
ok(($sh('/boot/config/shares/exampleshare.cfg', "shareUseCache=\"only\"\nshareCachePool=\"fast\"\n")['pools'] ?? null) === ['fast'], 'control: "only" is on its pool');
ok(($sh('/var/local/emhttp/shares.ini', "[\"exampleshare\"]\nname=\"exampleshare\"\nuseCache=\"only\"\ncachePool=\"fast\"\n")['pools'] ?? null) === ['fast'], 'shares.ini as emhttpd writes it (quoted section names) is read: the share is found');
// a stale scrub in a .cron file that holds another schedule: remove the line, keep the file
$scrub = '0 3 * * 1 /usr/local/emhttp/plugins/dynamix/scripts/btrfs_scrub start /mnt/oldpool &> /dev/null';
$trim = '0 5 * * * /usr/local/emhttp/plugins/dynamix/scripts/ssd_trim &> /dev/null';
$gone = function (array $lines) use ($F, $cron) {
    $v = variant("$F/cumulative", 'r16-gone', ['/boot/config/plugins/dynamix/my-jobs.cron' => "# example\n" . implode("\n", $lines) . "\n", '/etc/cron.d/root' => $cron . implode("\n", $lines) . "\n"]);
    $c = (new TtCollect($v, strtotime('2026-12-10 12:00')))->collect();
    $j = $c['jobs']; TtAnalyse::prepare($j);
    $w = array_values(array_filter(TtAnalyse::warnings($j, strtotime('2026-12-10 12:00'), 35, $c['context']), fn($x) => $x['rule'] === 'pool-gone'));
    return [$w[0]['example'] ?? '', (bool)array_filter($j, fn($x) => $x['category'] === 'trim')];
};
[$ex, $live] = $gone([$scrub, $trim]);
ok($live && str_contains($ex, 'remove line 2 from /boot/config/plugins/dynamix/my-jobs.cron') && !str_contains($ex, 'delete'), 'a gone pool\'s scrub in a file that also holds a TRIM schedule: remove the line, not the file', $ex);
[$ex] = $gone([$scrub]);
ok(str_contains($ex, 'delete /boot/config/plugins/dynamix/my-jobs.cron') && str_contains($ex, 'holds no other schedule line'), 'control: the file holds only that line: delete it', $ex);
// a check that pauses is still running when its next start comes: 8 h in 4 h parts, Monday and Tuesday ticked
$pj = function (string $id, string $cat, string $expr, int $sec, array $extra = [], string $cmd = '') {
    return array_replace_recursive(['id' => $id, 'title' => $id, 'owner' => 'Unraid', 'category' => $cat, 'impact' => $cat === 'parity' ? ['array_io', 'wakes_disks', 'needs_array'] : ($cat === 'mover' ? ['array_io', 'pool_io', 'wakes_disks', 'needs_array'] : ['pool_io', 'needs_array']), 'link' => null,
        'schedule' => ['type' => 'cron', 'expr' => $expr, 'macro' => null, 'guard' => TtCron::guard($cmd)], 'duration' => ['sec' => $sec, 'basis' => 'history', 'note' => ''], 'source' => ['file' => 'x', 'line' => 1]], $extra);
};
$part = fn(string $cmd) => $pj('part', 'parity', '0 1 * * *', 4 * 3600, ['conditional' => 'Runs only while a parity check is unfinished.', 'duration' => ['basis' => 'config']], $cmd);
foreach (['0 1 * * 1,2' => [$plain, true, 'daily resume, Monday and Tuesday'], '0 1 * * 1,5' => [$e7, true, 'every-7th-day resume, Monday and Friday'], '0 1 * * 1' => [$plain, false, 'control: Monday only']] as $expr => [$cmd, $want, $label]) {
    $jobs = [$pj('check', 'parity', $expr, 4 * 3600, ['duration' => ['total' => 8 * 3600]]), $part($cmd)];
    TtAnalyse::prepare($jobs);
    $rep = TtAnalyse::parityRepeats($jobs, strtotime('2026-12-14 00:00'), strtotime('2027-01-18 00:00'));
    ok(isset($rep['check']) === $want, "an 8 h check in 4 h parts, $label: " . ($want ? 'still running at the next start' : 'done before the next start'), $rep['check'] ?? null);
}
// a resume line with two times a day: the guard can pass at 00:00 and not at 12:00 of one date (check Dec 7 06:00)
$v = variant("$F/cumulative", 'r16-twice', ['/etc/cron.d/root' => str_replace([$plain, '30 0 7 * *'], ["0 0,12 * * * $e7", '0 6 7 * *'], $cron),
    '/boot/config/plugins/dynamix/parity-check.cron' => str_replace([$plain, '30 0 7 * *'], ["0 0,12 * * * $e7", '0 6 7 * *'], $pcron)]);
$w = look($v, $t1)['by']['Parity check, cumulative part'];
$got = $dates($w, strtotime('2026-12-07'), strtotime('2026-12-31'));
ok($got && !array_filter($got, fn($d) => !TtCron::every7Ok(['kind' => 'every7'], strtotime($d), mktime(6, 0, 1, 12, 7, 2026))), 'a resume at 00:00 and 12:00: only the times the every-7th-day guard passes, counted from the Dec 7 06:00 start', $got);
// an hourly check that pauses: the starts before the 12 months looked at do not use up the search
$jobs = [$pj('check', 'parity', '0 * * * *', 5 * 3600, ['duration' => ['total' => 8 * 3600]]), $part($plain)];
TtAnalyse::prepare($jobs);
ok(isset(TtAnalyse::parityRepeats($jobs, strtotime('2026-12-14 00:00'), strtotime('2027-01-18 00:00'))['check']), 'an hourly 8 h check that pauses: still running at the next start', null);
// the Plan: a check that starts before its increment window runs from its start until the pause (as the Timeline)
$jobs = [$pj('check', 'parity', '0 1 * * 2', 6 * 3600), $pj('inc', 'parity', '0 3 * * *', 4 * 3600, ['owner' => 'Parity Check Tuning', 'conditional' => 'x', 'duration' => ['basis' => 'config']]), $pj('trim', 'trim', '30 1 * * 2', 600)];
TtAnalyse::prepare($jobs);
$pl = (new TtPlan($jobs, strtotime('2026-12-14 12:00'), [0, 0]))->plan();
$wd = fn(array $wins, string $a, string $b) => array_values(array_map(fn($x) => date('D d H:i', $x[0]) . '-' . date('H:i', $x[1]), array_filter($wins, fn($x) => $x[1] > strtotime($a) && $x[0] < strtotime($b))));
ok($wd($pl['origWins']['check'], '2026-12-15', '2026-12-17') === ['Tue 15 01:00-07:00'], 'the Plan has the check from its 01:00 start to the 07:00 pause, not from the 03:00 window on', $wd($pl['origWins']['check'], '2026-12-15', '2026-12-17'));
ok(isset($pl['before']['trim-parity|check|trim']), 'the Plan counts the TRIM at 01:30 that runs inside that first part', $pl['before']);
// the Plan: Unraid's every-7th-day resume, counted from each check's start
$jobs = [$pj('check', 'parity', '30 0 7 * *', 8 * 3600, ['duration' => ['total' => 24 * 3600]]), $pj('part', 'parity', '30 0 * * *', 8 * 3600, ['conditional' => 'x', 'duration' => ['basis' => 'config']], $e7)];
TtAnalyse::prepare($jobs);
$pl = (new TtPlan($jobs, strtotime('2026-12-01 12:00'), [0, 0]))->plan();
ok($wd($pl['origWins']['check'], '2026-12-01', '2027-01-01') === ['Mon 07 00:30-08:30', 'Mon 14 00:30-08:30', 'Mon 21 00:30-08:30'], 'the Plan has the parts every 7th day from the start (Dec 7, 14, 21), not daily', $wd($pl['origWins']['check'], '2026-12-01', '2027-01-01'));
// a job's runs are marked only where that job meets another one, also when its overlap joined a band that grew
$jobs = [$pj('parity-check', 'parity', '0 0 * * 0', 3600), $pj('trim', 'trim', '30 0 * * *', 600, ['impact' => []])];
for ($i = 0; $i < 10; $i++) $jobs[] = $pj("mover-$i", 'mover', "$i * * * *", 7200);
TtAnalyse::prepare($jobs);
$byJ = []; foreach ($jobs as $j) $byJ[$j['id']] = $j;
$days = []; for ($i = 0; $i < 7; $i++) $days[] = [strtotime("2026-12-14 +$i day"), strtotime('2026-12-14 +' . ($i + 1) . ' day')];
$wins = TtAnalyse::windows($jobs, $days[0][0], $days[6][1]);
$hits = [];
$bands = (new ReflectionMethod(TtView::class, 'bands'))->invokeArgs(null, [$wins, $byJ, &$hits]);
(new ReflectionProperty(TtView::class, 'model'))->setValue(null, ['now' => strtotime('2026-12-14 12:00'), 'jobs' => $jobs, 'byId' => $byJ, 'days' => $days, 'windows' => $wins,
    'overlaps' => $bands, 'hits' => $hits, 'warnings' => [], 'context' => ['timeZone' => 'Europe/Helsinki'], 'notes' => []]);
preg_match_all('/aria-label="trim, [^"]*?(overlaps another job, \w+)?"/', (new TtView('/nonexistent', ['time' => '%R']))->timeline(), $mm);
(new ReflectionProperty(TtView::class, 'model'))->setValue(null, null);
ok(count($mm[0]) === 7 && count(array_filter($mm[1])) === 1, 'a daily trim that meets the Sunday check only: 1 of its 7 runs is marked, also past ' . count($bands) . ' bands', ['drawn' => count($mm[0]), 'marked' => count(array_filter($mm[1]))]);
// the Plan lists its moves so that each can be made with only the ones above it made
$jobs = [$pj('parity-check', 'parity', '30 8 * * 2', 9 * 3600), $pj('mover', 'mover', '30 23 * * *', 5400), $pj('scrub-fast', 'pool', '30 1 * * 2', 5400, ['pool' => 'fast', 'poolOp' => 'scrub']),
    $pj('balance-fast', 'pool', '0 1 * * 2', 3600, ['pool' => 'fast', 'poolOp' => 'balance']), $pj('scrub-disk1', 'pool', '30 19 * * 0', 5400, ['pool' => 'disk1', 'poolOp' => 'scrub', 'impact' => ['array_io', 'wakes_disks', 'needs_array']]),
    $pj('backup', 'backup', '0 5 * * *', 1800, ['stops' => true, 'impact' => ['stops_containers', 'pool_io', 'needs_array']]), $pj('trim', 'trim', '0 0 * * *', 600)];
TtAnalyse::prepare($jobs);
$now16 = strtotime('2026-12-10 12:00');
$pl = (new TtPlan($jobs, $now16, TtPlan::PRESETS['nights']))->plan();
$exprOf = fn(array $p) => implode(',', array_keys($p['min'])) . ' ' . implode(',', array_keys($p['hour'])) . ' ' . ($p['domStar'] ? '*' : implode(',', array_keys($p['dom']))) . ' * ' . ($p['dowStar'] ? '*' : implode(',', array_keys($p['dow'])));
ok(count($pl['moves']) === 2, 'the example plan has two moves', array_column($pl['moves'], 'id'));
for ($k = 1; $k < count($pl['moves']); $k++) {
    $j2 = $jobs;
    foreach (array_slice($pl['moves'], 0, $k) as $mv) foreach ($j2 as &$j) if ($j['id'] === $mv['id']) { $j['schedule']['expr'] = $exprOf($mv['new']['parsed']); unset($j['schedule']['parsed']); }
    unset($j);
    TtAnalyse::prepare($j2);
    $after = (new TtPlan($j2, $now16, [0, 0]))->plan()['before'];
    $new = array_diff_key($after, $pl['before']);
    ok(!$new, "only the first $k listed move" . ($k > 1 ? 's' : '') . ' made: no pair meets that does not meet now', ['listed' => array_column($pl['moves'], 'id'), 'new' => $new]);
}
// the Timeline's overlap bands stay bounded when many heavy jobs start a little apart
$jobs = [];
for ($i = 0; $i < 10; $i++) $jobs[] = $pj("job-$i", 'other', "$i * * * *", 7200, ['impact' => ['array_io']]);
TtAnalyse::prepare($jobs);
$byJ = []; foreach ($jobs as $j) $byJ[$j['id']] = $j;
$wins = TtAnalyse::windows($jobs, strtotime('2026-12-10'), strtotime('2026-12-17'));
$bands = (new ReflectionMethod(TtView::class, 'bands'))->invoke(null, $wins, $byJ);
ok(count($bands) <= count($wins), '10 hourly 2 h heavy jobs a minute apart: bands stay in proportion to the runs (' . count($wins) . ' runs), not to the pairs', count($bands));

// a run that goes on past midnight is marked on each day only for the overlaps of that day (Saturday check of 30 h,
// a TRIM at 12:00 that meets it on Saturday only: Sunday's part of the same run is not marked)
$jobs = [$pj('parity-check', 'parity', '0 0 * * 6', 30 * 3600), $pj('trim', 'trim', '0 12 * * *', 600, ['impact' => []])];
TtAnalyse::prepare($jobs);
$byJ = []; foreach ($jobs as $j) $byJ[$j['id']] = $j;
$days = []; for ($i = 0; $i < 7; $i++) $days[] = [strtotime("2026-12-14 +$i day"), strtotime('2026-12-14 +' . ($i + 1) . ' day')];
$wins = TtAnalyse::windows($jobs, $days[0][0], $days[6][1]);
$hits = [];
$bands = (new ReflectionMethod(TtView::class, 'bands'))->invokeArgs(null, [$wins, $byJ, &$hits]);
(new ReflectionProperty(TtView::class, 'model'))->setValue(null, ['now' => strtotime('2026-12-14 12:00'), 'jobs' => $jobs, 'byId' => $byJ, 'days' => $days, 'windows' => $wins,
    'overlaps' => $bands, 'hits' => $hits, 'warnings' => [], 'context' => ['timeZone' => 'Europe/Helsinki'], 'notes' => []]);
preg_match_all('/aria-label="parity-check, [^"]*?(overlaps another job, \w+)?"/', (new TtView('/nonexistent', ['time' => '%R']))->timeline(), $mm);
(new ReflectionProperty(TtView::class, 'model'))->setValue(null, null);
ok(count($mm[0]) === 2 && $mm[1][0] !== '' && $mm[1][1] === '', 'a Saturday check of 30 h that meets the TRIM on Saturday only: marked on Saturday, not on Sunday', ['drawn' => count($mm[0]), 'marked' => array_map(fn($x) => $x !== '', $mm[1])]);

echo $fail ? "FAILED $fail of $n audit checks\n" : "ok   audit: $n checks (cumulative part days, parity length, Appdata Backup stops, repeats in days, no parity disk, the 2026.12.16a review)\n";
exit($fail ? 1 : 0);
