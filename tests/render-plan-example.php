<?php
/* Prints the Timeline, List and Plan HTML for example data as JSON, for screenshots of the Plan tab.
 * Run: php tests/render-plan-example.php [fixture dir] [Y-m-d H:i]
 * (default: tests/fixtures/busy on Thursday 2026-12-10 12:00). The Plan tab is rendered for no quiet hours,
 * quiet nights and quiet days; on a release without the Plan tab only the Timeline and List are printed. */
date_default_timezone_set('Europe/Helsinki');
require_once dirname(__DIR__) . '/src/usr/local/emhttp/plugins/unraid-timetable/include/Render.php';
$doc = dirname(__DIR__) . '/tests/.work/docroot-example';
foreach (['dynamix/ParityCheck.page' => 'Menu="Scheduler:1"', 'dynamix/MoverSettings.page' => 'Menu="Scheduler:2"', 'dynamix/TrimSettings.page' => 'Menu="Scheduler"',
          'parity.check.tuning/Parity.check.tuning.page' => 'Menu="Scheduler:1b"', 'user.scripts/Userscripts.page' => 'Menu="Utilities"',
          'appdata.backup/AB.Main.page' => 'Menu="Utilities"', 'ca.mover.tuning/Mover.tuning.page' => 'Menu="Scheduler:2b"'] as $f => $menu) {
    if (!is_dir(dirname("$doc/plugins/$f"))) mkdir(dirname("$doc/plugins/$f"), 0755, true);
    file_put_contents("$doc/plugins/$f", "$menu\nTitle=\"x\"\n---\n");
}
$v = new TtView($doc, ['time' => '%R']);
$v->model($argv[1] ?? dirname(__DIR__) . '/tests/fixtures/busy', strtotime($argv[2] ?? '2026-12-10 12:00'));
$out = ['timeline' => $v->timeline() . $v->offClock(), 'list' => $v->listView()];
if (method_exists($v, 'planView')) {
    $out['plan-none'] = $v->planView(['quiet' => 'none']);
    $out['plan-nights'] = $v->planView(['quiet' => 'nights']);
    $out['plan-days'] = $v->planView(['quiet' => 'days']);
}
echo json_encode($out);
