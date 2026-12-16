<?php
/* The Plan tab and the collectors it relies on, against tests/fixtures/busy: example data shaped like a server
 * with a parity check in increments, btrfs scrubs and balances, Mover Tuning with a threshold, an appdata backup of a
 * pool to a remote share, and Plex, Jellyfin, Bazarr and nightscan containers whose config files hold example secrets
 * (FIXTURE-SECRET-n) that must never reach the model or the page.
 * Run: php tests/plan-test.php  (exit 0 = all passed). */
date_default_timezone_set('Europe/Helsinki');
$P = dirname(__DIR__) . '/src/usr/local/emhttp/plugins/unraid-timetable/include';
require_once "$P/Render.php";
$fail = 0; $n = 0;
function ok(bool $c, string $what, $got = null): void
{
    global $fail, $n; $n++;
    if ($c) return;
    $fail++;
    echo "FAIL $what" . ($got === null ? '' : ' -> ' . substr(json_encode($got, JSON_UNESCAPED_SLASHES), 0, 800)) . "\n";
}
$warnings = [];
set_error_handler(function ($no, $str, $file, $line) use (&$warnings) { if (error_reporting() & $no) $warnings[] = "$str ($file:$line)"; return true; });

$root = __DIR__ . '/fixtures/busy';
$now = strtotime('2026-12-10 12:00');   // a Thursday
$c = (new TtCollect($root, $now))->collect();
$jobs = $c['jobs'];
TtAnalyse::prepare($jobs);
$by = [];
foreach ($jobs as $j) $by[$j['id']] = $j;

// ---- collectors ----
ok(!preg_match('/FIXTURE-SECRET/', json_encode($c)), 'no token or API key from an app config reaches the model');
$apps = array_filter($jobs, fn($j) => $j['category'] === 'app');
$names = array_map(fn($j) => $j['title'], $apps);
foreach (['Plex', 'Jellyfin', 'Bazarr', 'Sonarr', 'Radarr'] as $a) ok((bool)array_filter($names, fn($t) => stripos($t, $a) !== false), "app task from $a", array_values($names));
$plex = $by['plex-maintenance-window-plex'] ?? null;
ok($plex && $plex['schedule']['expr'] === '0 3 * * *' && ($plex['duration']['sec'] ?? 0) === 3 * 3600, 'Plex maintenance window from ButlerStartHour/EndHour (3-6)', $plex['schedule'] ?? null);
ok($plex && in_array('plex', $by['appdata-backup']['stops'] ?? [], true), 'the backup stops the Plex container', $by['appdata-backup']['stops'] ?? null);
$jt = $by['jellyfin-generate-trickplay-images-example-jellyfin'] ?? null;
ok($jt && $jt['schedule']['expr'] === '30 1 * * *', 'Jellyfin trigger file 01:30 wins over the default 03:00', $jt['schedule'] ?? null);
$rad = $by['radarr-library-rescan-nightscan-example-radarr'] ?? null;
ok($rad && $rad['schedule']['expr'] === '30 3 * * 1,3,5', 'nightscan template NIGHTSCAN_TIME/DAYS win over nightscan.env', $rad['schedule'] ?? null);
ok(TtCollect::dayWords('mon,wed,fri') === '1,3,5' && TtCollect::dayWords('daily') === '*' && TtCollect::dayWords('sun') === '0', 'NIGHTSCAN_DAYS to a cron field');
ok((bool)array_filter($c['context']['appNotes'], fn($s) => stripos($s, 'jellyfin-old') !== false && str_contains($s, 'is on the array (share archive keeps its files there)')), 'an app folder on the array gets a note, not a read', $c['context']['appNotes']);
ok((bool)array_filter($c['context']['appNotes'], fn($s) => stripos($s, 'Emby') !== false), 'Emby is named as not read', $c['context']['appNotes']);
$mv = $by['mover-mover-tuning'] ?? null;
ok($mv && ($mv['threshold'] ?? 0) === 75, 'Mover Tuning threshold 75 % is read', $mv['threshold'] ?? null);
$bk = $by['appdata-backup'] ?? null;
ok($bk && ($bk['storage']['array'] ?? true) === false && !in_array('array_io', $bk['impact'], true), 'backup of a pool to a remote share does not touch the array', $bk['storage'] ?? null);

// ---- the two false positives are gone ----
$w = TtAnalyse::warnings($jobs, $now, 35, $c['context']);
$rules = array_count_values(array_column($w, 'rule'));
ok(!isset($rules['pool-backup']), 'no pool-backup warning when the backup reads a pool and writes a remote share', $rules);
ok(!array_filter($w, fn($x) => $x['rule'] === 'spinup' && str_contains($x['title'], 'Mover')), 'no hourly spin-up count for a mover with a fill threshold', $rules);
$isApp = fn($id) => ($by[$id]['category'] ?? '') === 'app';
ok(!array_filter($w, fn($x) => $x['rule'] === 'overlap-any' && $isApp($x['jobs'][0]) && $isApp($x['jobs'][1])), 'two app tasks at once are no finding', $rules);
$grp = array_values(array_filter($w, fn($x) => $x['rule'] === 'app-overlap' && $x['jobs'][0] === 'parity-check'));
ok($grp && count($grp[0]['jobs']) >= 4 && str_contains($grp[0]['why'], 'Plex maintenance window'), 'app tasks that meet the parity check are one finding naming them', $grp[0]['title'] ?? $rules);
ok(!array_filter($w, fn($x) => $x['rule'] === 'overlap-any' && in_array('parity-check', $x['jobs'], true) && ($isApp($x['jobs'][0]) || $isApp($x['jobs'][1]))), 'no pair finding left beside the group', $rules);
ok(isset($rules['app-stopped']), 'the backup stopping Plex during its maintenance window is a finding', $rules);

// ---- planner ----
ok(TtPlan::quietHours('nights') === [22, 8] && TtPlan::quietHours('days') === [7, 23], 'presets');
ok(TtPlan::quietHours('custom', '1', '6') === [1, 6], 'custom hours');
foreach ([['custom', '25', '6'], ['custom', 'x', '6'], ['custom', '5', '5'], ['custom', '-1', '3'], ['bogus', null, null], ['custom', '1e1', '3'], ['custom', ['1'], '3']] as $bad) {
    ok(TtPlan::quietHours(...$bad) === null, 'bad input is refused: ' . json_encode($bad), TtPlan::quietHours(...$bad));
}
foreach (['nights' => [22, 8], 'days' => [7, 23], 'custom' => [0, 6]] as $k => $q) {
    $t0 = microtime(true);
    $p = (new TtPlan($jobs, $now, $q))->plan();
    $ms = (microtime(true) - $t0) * 1000;
    ok($ms < 3000, "$k: plans in under 3 s", round($ms));
    ok(!array_diff_key($p['after'], $p['before']), "$k: no two jobs meet that did not meet before", array_diff_key($p['after'], $p['before']));
    $worse = [];
    foreach ($p['after'] as $key => $cnt) if (TtPlan::TIERS[explode('|', $key)[0]] <= 2 && $cnt > $p['before'][$key]) $worse[$key] = [$p['before'][$key], $cnt];
    ok(!$worse, "$k: no meeting that puts data or containers at risk happens on more days", $worse);
    ok(array_sum($p['after']) < array_sum($p['before']), "$k: fewer meetings than before", [array_sum($p['before']), array_sum($p['after'])]);
    ok($p['afterQuiet'] < $p['beforeQuiet'] || $p['conflicts'], "$k: less heavy disk work in the quiet hours, or the plan says where the meetings won", [$p['beforeQuiet'], $p['afterQuiet'], count($p['conflicts'])]);
    $ids = array_column($p['moves'], 'id');
    ok(count($ids) === count(array_unique($ids)), "$k: one move per job", $ids);
    ok(!in_array('mover-mover-tuning', $ids, true), "$k: a mover with a threshold is left where it is");
    $tiers = array_column($p['moves'], 'tier');
    $sorted = $tiers; sort($sorted);
    ok($tiers === $sorted, "$k: moves are listed by tier", $tiers);
    foreach ($p['moves'] as $mv) ok($mv['old'] != $mv['new'], "$k: {$mv['id']} actually changes");
}
// quiet nights: the parity check leaves 00:30 and starts after 08:00
$p = (new TtPlan($jobs, $now, [22, 8]))->plan();
$pm = array_values(array_filter($p['moves'], fn($m) => $m['id'] === 'parity-check'))[0] ?? null;
ok($pm && $pm['tier'] === 1 && min(array_keys($pm['new']['parsed']['hour'])) >= 8, 'nights: parity check moves into the day, first', $pm['new']['parsed']['hour'] ?? null);
// no quiet hours (the default): step 1 is skipped, nothing counts as quiet, the plan only spreads jobs apart
ok(TtPlan::quietHours('none') === [0, 0] && TtPlan::noQuiet([0, 0]) && !TtPlan::noQuiet([22, 8]), 'none: no quiet hours');
$pn = (new TtPlan($jobs, $now, TtPlan::PRESETS['none']))->plan();
ok($pn['beforeQuiet'] === 0 && $pn['afterQuiet'] === 0, 'none: no time counts as quiet', [$pn['beforeQuiet'], $pn['afterQuiet']]);
ok($pn['moves'] && !array_filter($pn['moves'], fn($m) => isset($m['quietFrom']) || $m['tier'] === 4), 'none: no move is made for quiet hours', array_map(fn($m) => [$m['id'], $m['tier'], $m['quietFrom'] ?? null], $pn['moves']));
ok(array_sum($pn['after']) < array_sum($pn['before']) && !array_diff_key($pn['after'], $pn['before']), 'none: fewer meetings, and no new pair', [array_sum($pn['before']), array_sum($pn['after'])]);
ok(!array_filter($pn['residual'], fn($r) => str_starts_with($r['key'], 'quiet|')), 'none: nothing is left over for quiet hours');
// no quiet hours, a heard job may go to any hour: a daily 1-hour scrub at 03:00 inside a daily 12-hour check at 00:00
// has no free time within 3 hours of its own, but has one in the afternoon (CodeRabbit, 2026.12.11a)
$sj = [['id' => 'chk', 'title' => 'Parity check', 'owner' => 't', 'category' => 'parity', 'schedule' => ['type' => 'cron', 'expr' => '0 0 * * *'], 'impact' => ['array_io', 'wakes_disks', 'needs_array'], 'duration' => ['sec' => 12 * 3600, 'basis' => 'default']],
    ['id' => 'scr', 'title' => 'Scrub, array disk disk2 (btrfs)', 'owner' => 't', 'category' => 'pool', 'pool' => 'disk2', 'schedule' => ['type' => 'cron', 'expr' => '0 3 * * *'], 'impact' => ['array_io', 'wakes_disks', 'needs_array'], 'duration' => ['sec' => 3600, 'basis' => 'default']]];
TtAnalyse::prepare($sj);
$ps = (new TtPlan($sj, $now, TtPlan::PRESETS['none']))->plan();
ok(array_sum($ps['before']) > 0 && array_sum($ps['after']) === 0 && count($ps['moves']) === 1, 'none: a heard job moves to any free hour, not only within 3 hours of its own', [array_sum($ps['before']), array_sum($ps['after']), array_map(fn($m) => [$m['id'], TtPlan::short($m['new'], $sj[$m['id'] === 'chk' ? 0 : 1])], $ps['moves'])]);
// a job that is not heard keeps within 3 hours of its own time, with or without quiet hours: a backup at 03:00 inside a
// check that cannot move (00:00-12:00) has no free time that near, so it stays, though 14:00 would be free
$sb = [['id' => 'chk', 'title' => 'Parity check', 'owner' => 't', 'category' => 'parity', 'source' => ['via' => 'test'], 'schedule' => ['type' => 'cron', 'expr' => '0 0 * * *'], 'impact' => ['array_io', 'wakes_disks', 'needs_array'], 'duration' => ['sec' => 12 * 3600, 'basis' => 'default']],
    ['id' => 'bak', 'title' => 'Appdata backup', 'owner' => 't', 'category' => 'backup', 'schedule' => ['type' => 'cron', 'expr' => '0 3 * * *'], 'impact' => ['stops_containers', 'pool_io'], 'duration' => ['sec' => 3600, 'basis' => 'default']]];
TtAnalyse::prepare($sb);
foreach (['none' => TtPlan::PRESETS['none'], 'nights' => [22, 8]] as $k => $q) {
    $pb = (new TtPlan($sb, $now, $q))->plan();
    ok(array_sum($pb['before']) > 0 && $pb['moves'] === [], "$k: a job that wakes no array disk is not moved more than 3 hours", [array_sum($pb['before']), array_map(fn($m) => [$m['id'], TtPlan::short($m['new'], $sb[1])], $pb['moves'])]);
}
foreach (['none' => TtPlan::PRESETS['none'], 'nights' => [22, 8]] as $k => $q) {
    $pq = (new TtPlan($jobs, $now, $q))->plan();
    $far = [];
    foreach ($pq['moves'] as $mv) {
        $j = $by[$mv['id']] ?? null;
        if ($j === null || array_intersect(['array_io', 'wakes_disks'], $j['impact'] ?? []) || !empty($mv['new']['inc'])) continue;
        $a = array_key_first($mv['old']['parsed']['hour']) * 60 + array_key_first($mv['old']['parsed']['min']);
        $b = array_key_first($mv['new']['parsed']['hour']) * 60 + array_key_first($mv['new']['parsed']['min']);
        $d = abs($a - $b) % 1440; if (min($d, 1440 - $d) > 180) $far[] = [$mv['id'], $a, $b];
    }
    ok(!$far, "$k: a job that wakes no array disk moves at most 3 hours", $far);
}
// a server with nothing to move gets no moves
$p0 = (new TtPlan([], $now, [22, 8]))->plan();
ok($p0['moves'] === [] && $p0['before'] === [], 'no jobs: empty plan');

// ---- page ----
$doc = '/nonexistent';
$v = new TtView($doc, []);
$v->model($root, $now);
foreach (['nights' => ['quiet' => 'nights'], 'days' => ['quiet' => 'days'], 'custom' => ['quiet' => 'custom', 'from' => '1', 'to' => '6']] as $k => $get) {
    $h = $v->planView($get);
    ok(str_contains($h, '<form method="get"') && !str_contains(strtolower($h), 'method="post"'), "$k: the choice is a GET form, nothing is posted");
    ok(substr_count($h, 'class="tt-pm ') >= 3, "$k: moves are listed", substr_count($h, 'class="tt-pm '));
    ok(str_contains($h, 'Settings') && str_contains($h, 'class="tt-wl">Where:'), "$k: each move says where to change it");
    ok(str_contains($h, 'class="tt-mw"') && substr_count($h, 'tt-quiet') >= 7, "$k: week before and after, quiet hours shaded");
    ok(!preg_match('/FIXTURE-SECRET/', $h), "$k: no secret on the page");
}
$h = $v->planView(['quiet' => 'days']);
ok(preg_match('/id="tt-q-days"[^>]*checked/', $h) === 1, 'the chosen preset is checked');
$h = $v->planView(['quiet' => '"><script>x</script>', 'from' => '"><b>', 'to' => '<i>']);
ok(!str_contains($h, '<script>x') && !str_contains($h, '<b>') && preg_match('/id="tt-q-none"[^>]*checked/', $h) === 1, 'hostile GET values are not echoed and fall back to no quiet hours');
foreach (['nothing chosen' => [], 'none' => ['quiet' => 'none']] as $k => $get) {
    $h = $v->planView($get);
    ok(preg_match('/id="tt-q-none"[^>]*checked/', $h) === 1, "$k: no quiet hours is the choice");
    ok(str_contains($h, 'Quiet hours: none</span></h3>') && str_contains($h, 'Quiet hours now: none.'), "$k: the header says Quiet hours: none");
    ok(!str_contains($h, 'run in your quiet hours') && !str_contains($h, 'in the quiet hours') && !str_contains($h, 'class="tt-quiet"') && !str_contains($h, 'Shaded: your quiet hours'), "$k: no quiet-hours line, shading or note");
    ok(substr_count($h, 'class="tt-pm ') >= 1 && str_contains($h, 'class="tt-mw"'), "$k: moves and the week are shown", substr_count($h, 'class="tt-pm '));
    ok(preg_match('/<option value="22" selected>.*<option value="8" selected>/s', $h) === 1, "$k: the custom hour lists start at 22:00-08:00");
}
ok(preg_match_all('/id="tt-q-(\w+)"/', $h, $mm) && $mm[1] === ['none', 'nights', 'days', 'custom'], 'no quiet hours is the first option', $mm[1] ?? null);
ok(preg_match_all('/<p class="tt-muted" id="tt-qd-\w+">[^<]*Ex\. /', $h) === 4, 'each option has a reason with an example');
$h = $v->planView(['quiet' => 'nights']);
ok(str_contains($h, 'Quiet hours: 22:00-08:00</span></h3>') && str_contains($h, 'run in your quiet hours'), 'nights: the header names the hours and the quiet-hours line is shown');

// ---- hostile app files: markup, an XML entity, wrong types and out-of-range values must give no job, no warning,
//      no file read outside the folder and nothing unescaped on the page ----
$bad = sys_get_temp_dir() . '/tt-plan-hostile-' . getmypid();
exec('cp -a ' . escapeshellarg($root) . ' ' . escapeshellarg($bad));
$A = "$bad/mnt/fast/appdata";
file_put_contents("$A/plex/Library/Application Support/Plex Media Server/Preferences.xml",
    '<?xml version="1.0"?><!DOCTYPE p [<!ENTITY x SYSTEM "file:///etc/passwd">]><Preferences ButlerStartHour="&x;" ButlerEndHour="99" PlexOnlineToken="FIXTURE-SECRET-9"/>');
file_put_contents("$A/example-jellyfin/data/data/ScheduledTasks/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa1.js", '{"Key":"<img src=x onerror=1>","Name":["x"]}');
file_put_contents("$A/example-jellyfin/data/config/ScheduledTasks/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa2.js", '[{"Type":"DailyTrigger","TimeOfDayTicks":"<b>"},{"Type":"WeeklyTrigger","DayOfWeek":"<i>","TimeOfDayTicks":-5}, "x", 7]');
file_put_contents("$A/bazarr/config/config.yaml", "general:\n  upgrade_frequency: <script>\n  apikey: FIXTURE-SECRET-8\nsonarr:\n  full_update: Daily\n  full_update_hour: 77\n  apikey: FIXTURE-SECRET-7\nradarr: [1, 2]\n");
file_put_contents("$A/example-radarr/scripts/nightscan/nightscan.env", "NIGHTSCAN_TIME=\"25:99\"\nNIGHTSCAN_DAYS=\"<svg onload=1>\"\nAPI_KEY=FIXTURE-SECRET-6\n");
$tpl = "$bad/boot/config/plugins/dockerMan/templates-user/my-example-radarr.xml";
file_put_contents($tpl, str_replace('mon,wed,fri', '<svg onload=1>', file_get_contents($tpl)));
$cb = (new TtCollect($bad, $now))->collect();
ok(!preg_match('/FIXTURE-SECRET|root:x:0/', json_encode($cb)), 'hostile app files: no secret and no entity expansion in the model');
$bt = array_column(array_filter($cb['jobs'], fn($j) => $j['category'] === 'app'), 'schedule', 'id');
if (getenv('TT_SHOW')) { echo json_encode($bt), "\n"; foreach ($cb['context']['appNotes'] as $x) echo "  $x\n"; }
ok(isset($bt['sonarr-library-rescan-nightscan-example-sonarr']) && isset($bt['plex-maintenance-window-plex']), 'hostile app files: the jobs with sound values are still read', $bt);
ok(!isset($bt['jellyfin-generate-trickplay-images-example-jellyfin']), 'hostile app files: a trigger with a bad time or day gives no job', $bt);
ok(!array_filter($bt, fn($s) => !preg_match('/^[0-9*,\/ -]+$/', $s['expr'] ?? '')), 'hostile app files: every app job has a plain cron expression', $bt);
$r = new ReflectionProperty(TtView::class, 'model'); $r->setValue(null, null);
$vb = new TtView($doc, []);
$vb->model($bad, $now);
$hb = $vb->planView(['quiet' => 'nights']) . $vb->listView();
ok(!preg_match('/<(img|svg|script|b|i)[ >]/', str_replace(['<b>', '<i>'], '', strip_tags($hb, '<img><svg><script>'))) && !str_contains($hb, '<svg onload') && !str_contains($hb, '<img src=x'), 'hostile app files: page holds no injected markup');
exec('rm -rf ' . escapeshellarg($bad));

// ---- review fixes: per-setting fallback, unreadable files, links, partly known backup storage ----
$b2 = sys_get_temp_dir() . '/tt-plan-review-' . getmypid();
exec('cp -a ' . escapeshellarg($root) . ' ' . escapeshellarg($b2));
$A = "$b2/mnt/fast/appdata";
$tpl = "$b2/boot/config/plugins/dockerMan/templates-user/my-example-radarr.xml";
file_put_contents($tpl, preg_replace('#<Config Name="nightscan days"[^>]*>[^<]*</Config>#', '', file_get_contents($tpl)));
file_put_contents("$A/example-radarr/scripts/nightscan/nightscan.env", "NIGHTSCAN_TIME=01:00\nNIGHTSCAN_DAYS=sat\n");
file_put_contents("$A/plex/Library/Application Support/Plex Media Server/Preferences.xml", '<Preferences ButlerStartHour="1" ButlerEndHour="2" x="' . str_repeat('a', TtCollect::MAX_FILE) . '"/>');
@mkdir("$b2/mnt/disk2/elsewhere", 0777, true);
rename("$A/bazarr/config/config.yaml", "$b2/mnt/disk2/elsewhere/config.yaml");
symlink("$b2/mnt/disk2/elsewhere/config.yaml", "$A/bazarr/config/config.yaml");
$cfg = json_decode(file_get_contents("$b2/boot/config/plugins/appdata.backup/config.json"), true);
$cfg['allowedSources'] = "/mnt/disk2/appdata\r\n/mnt/user/legacy";
file_put_contents("$b2/boot/config/plugins/appdata.backup/config.json", json_encode($cfg));
$c2 = (new TtCollect($b2, $now))->collect();
$by2 = array_column($c2['jobs'], null, 'id');
ok(($by2['radarr-library-rescan-nightscan-example-radarr']['schedule']['expr'] ?? '') === '30 3 * * 6', 'nightscan: the template time wins, the days come from nightscan.env', $by2['radarr-library-rescan-nightscan-example-radarr']['schedule'] ?? null);
ok(!isset($by2['plex-maintenance-window-plex']) && array_filter($c2['context']['appNotes'], fn($x) => str_contains($x, 'could not be read')), 'Plex: a Preferences.xml that cannot be read gives a note, not the default window', $c2['context']['appNotes']);
ok(!array_filter($c2['jobs'], fn($j) => str_starts_with($j['id'], 'bazarr-')), 'Bazarr: a config.yaml that is a link (it can lead to an array disk) is not read', array_keys($by2));
ok(in_array('array_io', $by2['appdata-backup']['impact'] ?? [], true), 'backup: a source on disk2 counts as array work even when another source is unknown', $by2['appdata-backup']['impact'] ?? null);
exec('rm -rf ' . escapeshellarg($b2));

// ---- review fixes: run windows ----
$pl = new TtPlan([], $now, [22, 8]);
$wo = new ReflectionMethod(TtPlan::class, 'windowsOf');
$ent = fn(string $expr, int $dur, $inc = null) => ['ids' => ['x'], 'parsed' => TtCron::parse($expr), 'guard' => null, 'base' => null, 'dur' => $dur, 'inc' => $inc];
$w2 = $wo->invoke($pl, $ent('0 1,13 * * *', 3600));
$today = array_values(array_filter($w2, fn($x) => date('Y-m-d', $x[0]) === '2026-12-10'));
ok(count($today) === 2 && date('H:i', $today[1][0]) === '13:00', 'a fixed job at 01:00 and 13:00 has both windows', array_map(fn($x) => date('H:i', $x[0]), $today));
$w3 = $wo->invoke($pl, $ent('0 23 6 * *', 96 * 3600));
ok((bool)array_filter($w3, fn($x) => $x[0] < $now && $x[1] > $now), 'a 96-hour job started three days before today is still drawn today', count($w3));
// a 20-hour check on Saturday 12 December in 8-hour parts on Saturdays and Sundays: Sat 8 h, Sun 8 h, next Sat 4 h
$w4 = $wo->invoke($pl, $ent('0 1 12 12 *', 20 * 3600, ['parsed' => TtCron::parse('0 1 * * 0,6'), 'dur' => 8 * 3600]));
$run = array_values(array_filter($w4, fn($x) => $x[0] >= strtotime('2026-12-12') && $x[0] < strtotime('2026-12-20')));
ok(array_map(fn($x) => date('D H:i', $x[0]) . '+' . (($x[1] - $x[0]) / 3600), $run) === ['Sat 01:00+8', 'Sun 01:00+8', 'Sat 01:00+4'], 'parts run only on their days and the last one is as long as what is left', array_map(fn($x) => date('D H:i', $x[0]) . '+' . (($x[1] - $x[0]) / 3600), $run));

// ---- 2026.12.11a: only containers that exist, one job per settings file, notes that say why a folder was not read ----
$b3 = sys_get_temp_dir() . '/tt-plan-exist-' . getmypid();
exec('cp -a ' . escapeshellarg($root) . ' ' . escapeshellarg($b3));
$T = "$b3/boot/config/plugins/dockerMan/templates-user";
$tplX = fn(string $name, string $repo, string $cfg) => "<?xml version=\"1.0\"?>\n<Container version=\"2\">\n  <Name>$name</Name>\n  <Repository>$repo</Repository>\n  <Config Name=\"Config\" Target=\"/config\" Default=\"\" Mode=\"rw\" Type=\"Path\" Display=\"advanced\">$cfg</Config>\n</Container>\n";
// templates left behind: a Plex repair tool pointed at Plex's own appdata, a poster tool, an old Plex server; no containers
file_put_contents("$T/my-plex-dbrepair.xml", $tplX('plex-dbrepair', 'bmmbmm01/plex-dbrepair', '/mnt/fast/appdata/plex'));
file_put_contents("$T/my-plex-utills.xml", $tplX('plex-utills', 'jkirkcaldy/plex-utills', '/mnt/user/appdata/plex-utills'));
file_put_contents("$T/my-old-plex.xml", $tplX('old-plex', 'lscr.io/linuxserver/plex', '/mnt/user/appdata/plex'));
$list = json_decode(file_get_contents("$b3/var/run/docker.sock"), true);
$ct = fn(string $name, string $image, ?string $cfg, string $state = 'running') => ['Names' => ["/$name"], 'Image' => $image, 'State' => $state,
    'Mounts' => $cfg === null ? [] : [['Type' => 'bind', 'Source' => $cfg, 'Destination' => '/config', 'Mode' => 'rw', 'RW' => true]]];
$list[] = $ct('plex-second', 'ghcr.io/hotio/plex:release', '/mnt/fast/appdata/plex');             // the same Preferences.xml as plex
$list[] = $ct('poster-tool', 'jkirkcaldy/plex-utills:latest', '/mnt/fast/appdata/plex');           // a Plex helper, not a server
$list[] = $ct('jellyfin-new', 'jellyfin/jellyfin', '/mnt/user/appdata/jellyfin-new');               // folder not on the pool-only share's pool
$list[] = $ct('jellyfin-pool', 'jellyfin/jellyfin', '/mnt/fast/appdata/no-such-folder');            // pool path that does not exist
$list[] = $ct('bazarr-off', 'lscr.io/linuxserver/bazarr', '/mnt/user/appdata/bazarr', 'exited');    // stopped, no autostart
$list[] = $ct('sonarr-auto', 'binhex/arch-sonarr', '/mnt/user/appdata/example-sonarr', 'exited');   // stopped, autostart on
file_put_contents("$b3/var/run/docker.sock", json_encode($list));
file_put_contents("$b3/var/lib/docker/unraid-autostart", "plex\nsonarr-auto 5\n");
$c3 = (new TtCollect($b3, $now))->collect();
$apps3 = array_values(array_filter($c3['jobs'], fn($j) => $j['category'] === 'app'));
$n3 = $c3['context']['appNotes'];
$hasNote = fn(string $s) => (bool)array_filter($n3, fn($x) => str_contains($x, $s));
if (getenv('TT_SHOW')) { foreach ($apps3 as $j) echo "  job {$j['title']}\n"; foreach ($n3 as $x) echo "  note $x\n"; }
$plexJobs = array_values(array_filter($apps3, fn($j) => $j['app'] === 'plex'));
ok(!array_filter($apps3, fn($j) => preg_match('/dbrepair|utills|old-plex|poster-tool/', $j['title'] . $j['owner'])), 'templates without a container and Plex helper images give no job', array_column($apps3, 'title'));
ok($hasNote('Templates without a container, not read: old-plex.') && !$hasNote('dbrepair') && !$hasNote('utills'), 'an app template without a container is named once; helper templates are not apps', $n3);
ok(count($plexJobs) === 1 && $plexJobs[0]['containers'] === ['plex', 'plex-second'] && $plexJobs[0]['title'] === 'Plex maintenance window (plex, plex-second)'
    && $plexJobs[0]['owner'] === 'Plex (containers plex, plex-second)' && $plexJobs[0]['id'] === 'plex-maintenance-window-plex', 'two containers on one Plex Preferences.xml are one job naming both', $plexJobs);
ok(TtAnalyse::pairRule(['category' => 'app', 'container' => 'plex', 'containers' => ['plex', 'plex-second']], ['category' => 'backup', 'stops' => ['plex-second']]) === 'app-stopped', 'a merged app job meets a backup that stops its second container');
ok($hasNote('jellyfin-new: Jellyfin scheduled tasks not read. Its /config folder (/mnt/user/appdata/jellyfin-new) was not found on pool fast; not read from the array (that could wake a disk).'), 'a folder missing from a pool-only share says so, and does not claim the array', $n3);
ok(!$hasNote('jellyfin-new: Jellyfin scheduled tasks not read. Its /config folder (/mnt/user/appdata/jellyfin-new) is on the array'), 'missing folder: no "on the array" claim', $n3);
ok($hasNote('jellyfin-pool: Jellyfin scheduled tasks not read. Its /config folder (/mnt/fast/appdata/no-such-folder) does not exist on pool fast.'), 'a pool path that does not exist says so', $n3);
ok($hasNote('bazarr-off: the container is stopped and not set to start with the array') && !array_filter($apps3, fn($j) => $j['container'] === 'bazarr-off'), 'a stopped container without autostart gives a note, no job', $n3);
$sa = array_values(array_filter($apps3, fn($j) => $j['container'] === 'sonarr-auto'));
ok(count($sa) === 1 && str_contains($sa[0]['duration']['note'], 'stopped now and starts with the array'), 'a stopped container with autostart keeps its job, said so', $sa);
foreach (['plexinc/pms-docker' => 'plex', 'lscr.io/linuxserver/plex:latest' => 'plex', 'ghcr.io/hotio/plex@sha256:abc' => 'plex', 'binhex/arch-plexpass' => 'plex',
          'jkirkcaldy/plex-utills' => null, 'bmmbmm01/plex-dbrepair' => null, 'tautulli/tautulli' => null, 'kometateam/kometa' => null, 'meisnate12/plex-meta-manager' => null,
          'binhex/arch-jellyfin' => 'jellyfin', 'fallenbagel/jellyseerr' => null, 'lscr.io/linuxserver/emby' => 'emby', 'binhex/arch-sonarr' => 'nightscan', 'localhost:5000/bazarr:1' => 'bazarr'] as $img => $want)
    ok(TtCollect::appKind($img) === $want, "image $img is " . ($want ?? 'no app'), TtCollect::appKind($img));
// Docker not running: no socket, so no app jobs and one note
unlink("$b3/var/run/docker.sock");
$c4 = (new TtCollect($b3, $now))->collect();
ok(!array_filter($c4['jobs'], fn($j) => $j['category'] === 'app') && in_array('Docker is not running, so no app schedules (Plex, Jellyfin, Bazarr, nightscan) were read.', $c4['context']['appNotes'], true), 'Docker not running: no app jobs, one note', $c4['context']['appNotes']);
file_put_contents("$b3/var/run/docker.sock", '{"message":"x"}');
$c5 = (new TtCollect($b3, $now))->collect();
ok(!array_filter($c5['jobs'], fn($j) => $j['category'] === 'app') && (bool)array_filter($c5['context']['appNotes'], fn($x) => str_contains($x, 'could not be read')), 'an unreadable container list: no app jobs, a note', $c5['context']['appNotes']);
exec('rm -rf ' . escapeshellarg($b3));

// ---- 2026.12.11a: a scrub or balance of a pool or disk that is gone is a finding, not a job ----
$b6 = sys_get_temp_dir() . '/tt-plan-gone-' . getmypid();
exec('cp -a ' . escapeshellarg($root) . ' ' . escapeshellarg($b6));
$Dy = "$b6/boot/config/plugins/dynamix";
$goneLines = ['scrub_archive' => "# Generated zfs scrub archive schedule:\n0 9 * * 2 /usr/local/emhttp/plugins/dynamix/scripts/zfs_scrub start archive &> /dev/null\n",
    'scrub_ssd120a' => "# Generated btrfs scrub ssd120a schedule:\n0 14 * * 4 /usr/local/emhttp/plugins/dynamix/scripts/btrfs_scrub start /mnt/ssd120a -r &> /dev/null\n",
    'balance_ssd120a' => "# Generated btrfs balance ssd120a schedule:\n0 4 1 * * /usr/local/emhttp/plugins/dynamix/scripts/btrfs_balance start /mnt/ssd120a -dusage=50 &> /dev/null\n",
    'scrub_fast' => "# Generated btrfs scrub fast schedule:\n0 5 * * 6 /usr/local/emhttp/plugins/dynamix/scripts/btrfs_scrub start /mnt/fast -r &> /dev/null\n"];
foreach ($goneLines as $f => $txt) { file_put_contents("$Dy/$f.cron", $txt); file_put_contents("$b6/etc/cron.d/root", $txt, FILE_APPEND); }
// a line only in the crontab, for a gone pool, and an array slot that is empty (disk3) next to one in use (disk2)
file_put_contents("$b6/etc/cron.d/root", "0 6 * * 0 /usr/local/emhttp/plugins/dynamix/scripts/btrfs_scrub start /mnt/oldpool &> /dev/null\n", FILE_APPEND);
file_put_contents("$b6/var/local/emhttp/disks.ini", "[\"parity\"]\nstatus=\"DISK_OK\"\n[\"disk1\"]\nstatus=\"DISK_OK\"\nfsType=\"xfs\"\n[\"disk2\"]\nstatus=\"DISK_OK\"\nfsType=\"btrfs\"\n[\"disk3\"]\nstatus=\"DISK_NP\"\n[\"fast\"]\nstatus=\"DISK_OK\"\nfsType=\"btrfs\"\n");
// a btrfs scrub and balance of disk1, which is xfs now (the disk was reformatted and the old .cron files stayed)
foreach (['scrub_disk1' => "# Generated btrfs scrub disk1 schedule:\n0 3 * * 3 /usr/local/emhttp/plugins/dynamix/scripts/btrfs_scrub start /mnt/disk1 &> /dev/null\n",
    'balance_disk1' => "# Generated btrfs balance disk1 schedule:\n0 3 20 * * /usr/local/emhttp/plugins/dynamix/scripts/btrfs_balance start /mnt/disk1 -dusage=50 &> /dev/null\n"] as $f => $txt) { file_put_contents("$Dy/$f.cron", $txt); file_put_contents("$b6/etc/cron.d/root", $txt, FILE_APPEND); }
// a zfs scrub of a pool that is btrfs: wrong file system for the job
file_put_contents("$b6/etc/cron.d/root", "0 7 * * 0 /usr/local/emhttp/plugins/dynamix/scripts/zfs_scrub start fast &> /dev/null\n", FILE_APPEND);
$c6 = (new TtCollect($b6, $now))->collect();
$j6 = $c6['jobs'];
TtAnalyse::prepare($j6);
$t6 = array_column($j6, 'title');
$w6 = TtAnalyse::warnings($j6, $now, 35, $c6['context']);
$g6 = array_values(array_filter($w6, fn($x) => $x['rule'] === 'pool-gone'));
if (getenv('TT_SHOW')) foreach ($g6 as $x) echo "  {$x['severity']} {$x['title']} | {$x['why']} | {$x['example']}\n";
ok(!array_filter($t6, fn($t) => preg_match('/archive|ssd120a|oldpool|disk3|disk1/', $t)) && !array_filter($t6, fn($t) => str_contains($t, 'pool fast') && str_starts_with($t, 'Scrub') && $t !== 'Scrub, pool fast (btrfs)'), 'scrubs and balances of gone pools, an empty disk slot and a disk or pool of another file system are no jobs', $t6);
ok(in_array('Scrub, pool fast (btrfs)', $t6, true) && in_array('Scrub, array disk disk2 (btrfs)', $t6, true), 'a scrub of a pool and a disk that exist stays a job', $t6);
ok(count($g6) === 9 && !array_filter($g6, fn($x) => $x['severity'] !== 'warning' || $x['jobs'] !== []), 'one warning per stale schedule (archive, ssd120a x2, oldpool, disk3 x2, disk1 x2, zfs on fast), linked to no job', array_column($g6, 'title'));
$gx = array_values(array_filter($g6, fn($x) => $x['title'] === 'Schedule for btrfs scrub on disk1, which is now xfs'));
ok($gx && str_contains($gx[0]['why'], 'Scrub, array disk disk1, ') && str_contains($gx[0]['why'], 'disk1 is formatted xfs now and a btrfs scrub works only on btrfs') && str_contains($gx[0]['example'], 'delete /boot/config/plugins/dynamix/scrub_disk1.cron'), 'a btrfs scrub of a disk that is xfs now: the finding says so and how to remove it', $gx[0] ?? array_column($g6, 'title'));
ok(in_array('Schedule for btrfs balance on disk1, which is now xfs', array_column($g6, 'title'), true) && in_array('Schedule for zfs scrub on fast, which is now btrfs', array_column($g6, 'title'), true), 'balance and zfs scrub of the wrong file system', array_column($g6, 'title'));
$ga = array_values(array_filter($g6, fn($x) => $x['title'] === 'Schedule for zfs scrub on a pool that no longer exists: archive'));
ok($ga && str_contains($ga[0]['why'], 'Scrub, pool archive, ') && str_contains($ga[0]['why'], 'from /boot/config/plugins/dynamix/scrub_archive.cron')
    && str_contains($ga[0]['example'], 'delete /boot/config/plugins/dynamix/scrub_archive.cron and run /usr/local/sbin/update_cron') && ($ga[0]['file']['text'] ?? '') !== '', 'the archive finding names the job, its time, its file and how to remove it', $ga[0] ?? $g6);
$go = array_values(array_filter($g6, fn($x) => str_ends_with($x['title'], ': oldpool')));
ok($go && str_contains($go[0]['why'], 'from /etc/cron.d/root') && !str_contains($go[0]['example'], 'delete') && str_contains($go[0]['example'], 'update_cron'), 'a crontab-only line for a gone pool is not told to delete the crontab', $go[0] ?? null);
ok(!array_filter($w6, fn($x) => $x['rule'] !== 'pool-gone' && preg_grep('/archive|ssd120a|oldpool/', array_map(fn($id) => $id, $x['jobs']))), 'no meeting names a gone pool', array_column($w6, 'title'));
$r = new ReflectionProperty(TtView::class, 'model'); $r->setValue(null, null);
$v6 = new TtView($doc, []);
$v6->model($b6, $now);
$h6 = $v6->planView(['quiet' => 'nights']) . $v6->listView();
preg_match_all('/Device\?name=(archive|ssd120a|oldpool|disk3|disk1)\b|Move [^\n<]*(archive|ssd120a|oldpool)/', $h6, $mm);
ok(!$mm[0], 'no link to a gone pool\'s page and no move for it', $mm[0]);
ok(str_contains($h6, 'Device?name=fast'), 'control: the pool that exists keeps its link');
// a gone pool's line in root's own crontab: update_cron does not touch that file, so the fix is to remove the line there;
// a line with an hour cron refuses does not stop the collection
@mkdir("$b6/var/spool/cron/crontabs", 0755, true);
file_put_contents("$b6/var/spool/cron/crontabs/root", "0 2 * * 1 /usr/local/emhttp/plugins/dynamix/scripts/btrfs_scrub start /mnt/sparepool &> /dev/null\n0 25 * * * /usr/local/emhttp/plugins/dynamix/scripts/btrfs_balance start /mnt/badpool &> /dev/null\n", FILE_APPEND);
$c7 = (new TtCollect($b6, $now))->collect();
$j7 = $c7['jobs']; TtAnalyse::prepare($j7);
$g7 = array_values(array_filter(TtAnalyse::warnings($j7, $now, 35, $c7['context']), fn($x) => $x['rule'] === 'pool-gone'));
$gs = array_values(array_filter($g7, fn($x) => str_ends_with($x['title'], ': sparepool')));
ok($gs && str_contains($gs[0]['example'], 'remove the line from /var/spool/cron/crontabs/root (crontab -e as root)') && !str_contains($gs[0]['example'], 'run /usr/local/sbin/update_cron'), 'a gone pool in root\'s own crontab: remove the line there, update_cron would not', $gs[0]['example'] ?? array_column($g7, 'title'));
ok(count(array_filter($g7, fn($x) => str_ends_with($x['title'], ': badpool'))) === 1, 'a gone pool line with an hour cron refuses: still one finding, the collection goes on', array_column($g7, 'title'));
// the last pool removed: the pools folder is there and empty, so a scrub of "fast" is stale, not unknown
foreach (glob("$b6/boot/config/pools/*.cfg") as $f) unlink($f);
$c8 = (new TtCollect($b6, $now))->collect();
$j8 = $c8['jobs']; TtAnalyse::prepare($j8);
ok(!in_array('Scrub, pool fast (btrfs)', array_column($j8, 'title'), true) && (bool)array_filter(TtAnalyse::warnings($j8, $now, 35, $c8['context']), fn($x) => $x['title'] === 'Schedule for btrfs scrub on a pool that no longer exists: fast'), 'an empty pools folder: every pool is gone', array_column($j8, 'title'));
exec('rm -rf ' . escapeshellarg("$b6/boot/config/pools"));
$c9 = (new TtCollect($b6, $now))->collect();
ok(in_array('Scrub, pool fast', array_column($c9['jobs'], 'title'), true) || (bool)preg_grep('/^Scrub, pool fast/', array_column($c9['jobs'], 'title')), 'control: no pools folder at all (before Unraid 6.9): not known, the job stays', array_column($c9['jobs'], 'title'));
exec('rm -rf ' . escapeshellarg($b6));

// ---- 2026.12.11a: Where: texts match the pages as they are (Bazarr 1.6.2, plugin pages under User Utilities) ----
$bz = array_values(array_filter($jobs, fn($j) => ($j['app'] ?? '') === 'bazarr'));
ok($bz && !array_filter($bz, fn($j) => $j['where']['page'] !== 'Bazarr > Settings > Application, tab Scheduler' || !preg_match('/^section Disk Indexing: Update All (Episode|Movie) Subtitles from Disk/', $j['where']['field'])), 'Bazarr: Settings > Application, tab Scheduler, Disk Indexing labels', array_map(fn($j) => $j['where'], $bz));
ok(TtPlan::where(['category' => 'backup'])[0] === 'Settings > User Utilities > Backup/Restore Appdata, tab Settings', 'Appdata Backup lives under User Utilities', TtPlan::where(['category' => 'backup']));
ok(TtPlan::where(['category' => 'update', 'title' => 'Docker auto update'])[1] === 'Update Check Frequency, and its time' && str_ends_with(TtPlan::where(['category' => 'update', 'title' => 'Plugin auto update'])[0], 'tab Plugin Auto Update Settings'), 'auto updates name their own tab', null);
ok(TtPlan::where(['category' => 'scripts'])[0] === 'Settings > User Utilities > User Scripts', 'User Scripts lives under User Utilities');

// ---- 2026.12.11b: a plan is never worse than doing nothing ----
// cost = meetings weighted by kind (data safety 1000, stopped containers 100, speed 10, per day a year); the quiet-hours
// goal ranks after it. towerdays: example data of a server where "quiet days" raised the meetings in 11a (the check
// moved into the night met the nightly Plex window and the nightscans).
$wt = [1 => 1000, 2 => 100, 3 => 10];
$cost = function (array $pp) use ($wt): int { $s = 0; foreach ($pp as $k => $n) $s += $wt[TtPlan::TIERS[explode('|', $k)[0]]] * $n; return $s; };
$cls = function (array $pp) { $c = [1 => 0, 2 => 0, 3 => 0]; foreach ($pp as $k => $n) $c[TtPlan::TIERS[explode('|', $k)[0]]] += $n; return $c; };
$planFor = function (string $root, array $q) use ($now) {
    $cc = (new TtCollect($root, $now))->collect(); $jj = $cc['jobs']; TtAnalyse::prepare($jj);
    return (new TtPlan($jj, $now, $q))->plan();
};
$checked = 0;
foreach (glob(__DIR__ . '/fixtures/*', GLOB_ONLYDIR) as $fx) {
    foreach (TtPlan::PRESETS as $pk => $q) {
        $pl = $planFor($fx, $q);
        $nm = basename($fx) . "/$pk";
        $cb = $cost($pl['before']); $ca = $cost($pl['after']);
        $checked++;
        ok($ca <= $cb, "$nm: the weighted cost of meetings after the plan is not above now ($cb now, $ca after)");
        $b = $cls($pl['before']); $a = $cls($pl['after']);
        foreach ([1, 2, 3] as $t) {
            $up = $a[$t] > $b[$t];
            $higher = false; foreach ($wt as $t2 => $_) if ($t2 < $t && $a[$t2] < $b[$t2]) $higher = true;
            ok(!$up || $higher, "$nm: meetings of kind $t rise only when a higher kind falls ({$b[$t]} now, {$a[$t]} after)");
        }
        ok(!$pl['moves'] || $ca < $cb || ($ca === $cb && $pl['afterQuiet'] < $pl['beforeQuiet']), "$nm: moves are shown only when the plan is strictly better than now");
        ok($pl['moves'] || $pl['after'] === $pl['before'], "$nm: no moves leaves the meetings as they are");
    }
}
ok($checked >= 12, 'the property ran over every fixture and every choice', $checked);
$tdir = __DIR__ . '/fixtures/towerdays';
$pd = $planFor($tdir, TtPlan::PRESETS['days']);
ok($pd['moves'] && $cost($pd['after']) < $cost($pd['before']) && array_sum($pd['after']) <= array_sum($pd['before']), 'towerdays/days: the plan improves the schedule and does not add meetings (11a added some)', [array_sum($pd['before']), array_sum($pd['after']), $cost($pd['before']), $cost($pd['after'])]);
$pc = array_values(array_filter($pd['moves'], fn($mv) => ($mv['old']['ids'][0] ?? '') === 'parity-check'));
ok(!$pc, 'towerdays/days: the parity check stays out of the night, where it would meet the nightly jobs', array_column($pd['moves'], 'id'));
ok(count($pd['conflicts']) === 1 && $pd['conflicts'][0]['id'] === 'parity-check' && $pd['conflicts'][0]['cost'] > 0 && $pd['conflicts'][0]['quietIf'] < $pd['conflicts'][0]['quietNow'], 'towerdays/days: the plan names the check as the one that quiet hours and meetings pull apart on', $pd['conflicts']);
$r = new ReflectionProperty(TtView::class, 'model'); $r->setValue(null, null);
$vt = new TtView($doc, []);
$vt->model($tdir, $now);
$ht = $vt->planView(['quiet' => 'days']);
ok(str_contains($ht, 'Quiet hours or fewer meetings') && str_contains($ht, 'The meetings won') && preg_match('~<strong>Parity check</strong> stays at day 7 00:30-16:30: at day 7 23:00-07:00 it would run [0-9.]+ h a week less in the quiet hours, but it would meet~', $ht) === 1, 'towerdays/days: the page says the meetings won and why', null);
ok(substr_count($ht, '<strong>Trade-off:</strong>') === substr_count($ht, 'class="tt-pm '), 'towerdays/days: every move states its trade-off', [substr_count($ht, 'Trade-off'), substr_count($ht, 'class="tt-pm ')]);
// a move that adds speed meetings states them and what it removes
$ph = new ReflectionMethod(TtView::class, 'tradeoff');
$fake = ['before' => ['overlap-any|a|b' => 10, 'parity-parity|a|c' => 3], 'after' => ['overlap-any|a|b' => 14, 'parity-parity|a|c' => 1]];
$mm = ['byId' => ['a' => ['title' => 'Job A', 'category' => 'backup'], 'b' => ['title' => 'Job B', 'category' => 'backup'], 'c' => ['title' => 'Job C', 'category' => 'backup']]];
$tt = $ph->invoke($vt, $mm, $fake, 'a');
ok(str_contains($tt, 'Trade-off') && str_contains($tt, 'Job B on 14 days, now 10') && str_contains($tt, '2 meeting days that put data at risk'), 'trade-off text: what it adds and what it removes', $tt);
// "No change suggested" with its reason when the whole plan is not better
$pm = new ReflectionMethod(TtView::class, 'planMoves');
$hn = $pm->invoke($vt, $mm, ['moves' => [], 'noChange' => ['before' => 100, 'after' => 140], 'quiet' => [7, 23]]);
ok(str_contains($hn, 'No change suggested.') && str_contains($hn, '100 now, 140 with them'), 'a plan that is not better shows No change suggested with the costs', $hn);
$hn = $pm->invoke($vt, $mm, ['moves' => [], 'noChange' => null, 'quiet' => [7, 23]]);
ok(str_contains($hn, 'No change suggested.'), 'nothing to move also says No change suggested', $hn);

ok($warnings === [], 'no PHP warnings', $warnings);
echo ($fail ? "FAIL $fail of $n" : "ok   plan: $n checks") . "\n";
exit($fail ? 1 : 0);
