<?php
/* Timetable: the HTML of the Timeline and List tabs, rendered on the server from the same model, so the picture and
 * the text list always agree and both work without JavaScript. Every value from a file goes through h().
 * Read-only: there is no form, no POST and no button that changes anything; links lead to the page where a job is
 * set up. */

require_once __DIR__ . '/Collect.php';
require_once __DIR__ . '/Analyse.php';
require_once __DIR__ . '/Plan.php';

final class TtView
{
    public const CATS = [
        'parity' => ['Parity check', 1], 'mover' => ['Mover', 2], 'backup' => ['Backup', 3], 'update' => ['Updates', 4],
        'scripts' => ['User Scripts', 5], 'trim' => ['TRIM', 6], 'pool' => ['Pool maintenance', 7], 'checks' => ['Checks and reports', 8],
        'app' => ['App tasks', 9], 'other' => ['Other', 0], 'sleep' => ['Sleep', 0],
    ];
    /** Settings pages of other plugins, shown as links only when that plugin is installed. */
    private const NEEDS = ['/Settings/Userscripts' => 'user.scripts', '/Settings/AB.Main' => 'appdata.backup', '/Settings/AB.Beta.Main' => 'appdata.backup.beta',
        '/Settings/AutoUpdateApps' => 'ca.update.applications', '/Settings/FixProblems' => 'fix.common.problems',
        '/Settings/SleepSettings' => 'dynamix.s3.sleep', '/Settings/FanSettings' => 'dynamix.system.autofan', '/Main' => null];
    public const HORIZON_DAYS = 35;

    private static ?array $model = null;
    private string $docroot;
    private bool $h12;

    public function __construct(string $docroot = '/usr/local/emhttp', array $display = [])
    {
        $this->docroot = $docroot;
        $this->h12 = ($display['time'] ?? '%R') === '%I:%M %p';
    }

    public static function h($s): string
    {
        return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    }

    /** Collect once per request; the Timeline and List tabs share it. */
    public function model(string $root = '', ?int $now = null): array
    {
        if (self::$model !== null) return self::$model;
        $now ??= time();
        $c = (new TtCollect($root, $now))->collect();
        $jobs = $c['jobs'];
        TtAnalyse::prepare($jobs);
        $byId = [];
        foreach ($jobs as $j) $byId[$j['id']] = $j;
        $today = mktime(0, 0, 0, (int)date('n', $now), (int)date('j', $now), (int)date('Y', $now));
        $days = [];
        for ($i = 0; $i < 7; $i++) {
            $s = mktime(0, 0, 0, (int)date('n', $today), (int)date('j', $today) + $i, (int)date('Y', $today));
            $e = mktime(0, 0, 0, (int)date('n', $today), (int)date('j', $today) + $i + 1, (int)date('Y', $today));
            $days[] = [$s, $e];   // a day with a clock change is 23 or 25 hours long
        }
        $win = TtAnalyse::windows($jobs, $days[0][0], $days[6][1]);
        $hits = [];
        $bands = self::bands($win, $byId, $hits);
        return self::$model = [
            'now' => $now, 'jobs' => $jobs, 'byId' => $byId, 'days' => $days, 'windows' => $win,
            'overlaps' => $bands, 'hits' => $hits,
            'warnings' => TtAnalyse::warnings($jobs, $now, self::HORIZON_DAYS, $c['context']),
            'context' => $c['context'], 'notes' => $c['notes'],
        ];
    }

    /** The overlaps of the 7 days as bands: one per time span and severity, [severity, start, end, job ids, pairs, number
     *  of pairs]. Pairs that share a span exactly (many jobs on one schedule) make one band that names the first
     *  BAND_PAIRS of them. Jobs that start a little apart make spans that differ: past BAND_SPANS bands, an overlap that
     *  meets the last band of its severity joins it (the band grows to cover both), so the page and the memory stay in
     *  proportion to the runs, not to the square of the jobs. TtAnalyse::overlaps gives the pairs by start time.
     *  $hits gets each job's own overlap times per severity, [start, end, severity], joined only where they touch: a
     *  run is marked from these, so a band that grew past one job's overlap does not mark that job's other runs. */
    public const BAND_PAIRS = 3;
    public const BAND_SPANS = 500;

    private static function bands(array $win, array $byId, ?array &$hits = null): array
    {
        $bands = []; $last = []; $hits = [];
        TtAnalyse::overlaps($win, $byId, function (string $rule, string $a, string $b, int $s, int $e) use (&$bands, &$last, &$hits, $byId) {
            $sev = TtAnalyse::severity($rule, $byId[$a], $byId[$b]);
            $k = "$sev|$s|$e";
            if (!isset($bands[$k]) && count($bands) >= self::BAND_SPANS && isset($last[$sev]) && $s < $bands[$last[$sev]][2]) {
                $k = $last[$sev];
                $bands[$k][2] = max($bands[$k][2], $e);
            }
            $bands[$k] ??= [$sev, $s, $e, [], [], 0];
            $last[$sev] = $k;
            $bands[$k][3][$a] = true; $bands[$k][3][$b] = true;
            if ($bands[$k][5]++ < self::BAND_PAIRS) $bands[$k][4][] = [$a, $b];
            foreach ([$a, $b] as $id) {
                $h = &$hits[$id][$sev];
                $n = $h ? count($h) - 1 : -1;
                if ($n >= 0 && $s <= $h[$n][1]) $h[$n][1] = max($h[$n][1], $e);
                else $h[] = [$s, $e];
                unset($h);
            }
        });
        foreach ($hits as $id => $bySev) {
            $l = [];
            foreach ($bySev as $sev => $spans) foreach ($spans as [$s, $e]) $l[] = [$s, $e, $sev];
            $hits[$id] = $l;
        }
        return array_values($bands);
    }

    private function bandWords(array $m, array $band): string
    {
        [, , , , $pairs, $n] = $band;
        $w = implode('; ', array_map(fn($p) => $m['byId'][$p[0]]['title'] . ' and ' . $m['byId'][$p[1]]['title'], $pairs));
        return $w . ($n > count($pairs) ? sprintf('; and %d more pair%s', $n - count($pairs), $n - count($pairs) > 1 ? 's' : '') : '');
    }

    /* ---------- small formatters ---------- */

    public function time(int $t): string
    {
        return date($this->h12 ? 'g:i A' : 'H:i', $t);
    }

    public function dayTime(int $t): string
    {
        return date('D j M', $t) . ' ' . $this->time($t);
    }

    /** Row-label tooltip: the title, plus a User Script's own description when it has one. */
    private static function tip(array $j): string
    {
        return $j['title'] . (!empty($j['description']) ? ': ' . $j['description'] : '')
            . (!empty($j['stops']) ? ': ' . TtAnalyse::stopsText($j['stops'], $j['stopsAt'] ?? null) : '');
    }

    /** A job's length in words: a check that pauses runs in parts, ex. "16 h per part, 45 h in total"; the measured
     *  total is not the 16 h of its first part. */
    public static function lenWords(array $d): string
    {
        $sec = (int)($d['sec'] ?? 0); $total = (int)($d['total'] ?? 0);
        return $total > $sec ? self::dur($sec) . ' per part, ' . self::dur($total) . ' in total' : self::dur($sec);
    }

    public static function dur(int $sec): string
    {
        $m = (int)round($sec / 60);
        if ($m < 60) return max(1, $m) . ' min';
        $h = intdiv($m, 60); $m %= 60;
        return $h . ' h' . ($m ? " $m min" : '');
    }

    private static function catOf(array $j): string
    {
        return isset(self::CATS[$j['category']]) ? $j['category'] : 'other';
    }

    /** Link to where a job is set up, or plain text when that page is not there. */
    public function link(array $j, string $text = ''): string
    {
        $url = $j['link'] ?? null;
        $text = $text !== '' ? $text : 'Settings';
        // only the fixed internal pages this plugin builds; a pool name is the one query value, already URL-encoded
        if (!$url || !preg_match('#^/(Settings|Main|Utilities)(/[A-Za-z0-9._-]+)*(\?name=[A-Za-z0-9%._~-]+)?$#', $url)) return '';
        $need = self::NEEDS[$url] ?? null;
        if ($need !== null && !is_dir("$this->docroot/plugins/$need")) return '';
        $tab = $this->tabFor($j);
        return '<a class="tt-go" href="' . self::h($url) . '"' . ($tab ? ' data-tab="' . self::h($tab) . '"' : '') . '>' . self::h($text) . '</a>';
    }

    /** Settings > Scheduler opens the tab last used (cookie "one"); the link sets it to the job's own tab. The tab
     *  number is the page's place among the Scheduler pages, which other plugins can add to, so it is counted. */
    private function tabFor(array $j): ?string
    {
        if (($j['link'] ?? '') !== '/Settings/Scheduler') return null;
        $want = ['parity' => 'ParityCheck', 'mover' => 'MoverSettings', 'trim' => 'TrimSettings'][$j['category']] ?? null;
        if ($j['owner'] === 'Parity Check Tuning') $want = 'Parity.check.tuning';
        if ($j['owner'] === 'Mover Tuning') $want = 'Mover.tuning';
        if ($want === null) return null;
        static $order = null;
        if ($order === null) {
            // as PageBuilder.php find_pages(): key "<rank><page name>", ksort SORT_NATURAL (a page's Cond is not evaluated here)
            $keys = [];
            foreach (glob("$this->docroot/plugins/*/*.page") ?: [] as $f) {
                $head = @file_get_contents($f, false, null, 0, 600);
                if (!$head || !preg_match('/^Menu="([^"]*)"/m', $head, $m)) continue;
                foreach (explode(' ', $m[1]) as $menu) {
                    $p = explode(':', $menu, 2);
                    if ($p[0] === 'Scheduler') $keys[($p[1] ?? '') . basename($f, '.page')] = basename($f, '.page');
                }
            }
            ksort($keys, SORT_NATURAL);
            $order = array_values($keys);
        }
        $i = array_search($want, $order, true);
        return $i === false ? null : 'tab' . ($i + 1);
    }

    /* ---------- Timeline tab ---------- */

    public function timeline(): string
    {
        $m = $this->model();
        $o = '<div class="tt-findings">' . $this->findings($m) . '</div>';
        $o .= $this->dayCharts($m);
        $o .= $this->weekGrid($m);
        $o .= $this->later($m);
        return $o;
    }

    private function findings(array $m): string
    {
        $ws = $m['warnings'];
        $nw = count(array_filter($ws, fn($w) => $w['severity'] === 'warning'));
        $ni = count($ws) - $nw;
        $o = '<h3 class="tt-h">Findings <span class="tt-count">' . self::h($nw ? "$nw to look at" : 'nothing to look at') . ($ni ? self::h(", $ni for information") : '') . '</span></h3>';
        $o .= '<p class="tt-muted">Looks ' . self::HORIZON_DAYS . ' days ahead. Each finding says why it matters; whether to change anything is your call, on the page where the job is set up.</p>';
        if (!$ws) return $o . '<p class="tt-ok">No job overlaps another in a way that matters, and nothing else stands out.</p>';
        $o .= '<ul class="tt-flist">';
        foreach ($ws as $w) {
            $sev = $w['severity'];
            $o .= '<li class="tt-f tt-f-' . $sev . '"><span class="tt-sev"><i class="fa fa-' . ($sev === 'warning' ? 'exclamation-triangle' : 'info-circle') . '" aria-hidden="true"></i> ' . ($sev === 'warning' ? 'Warning' : 'Info') . '</span>';
            $o .= '<div class="tt-fbody"><p class="tt-ftitle">' . self::h($w['title']) . '</p>';
            if ($w['window']) {
                // counted in days: a check that meets five mover runs in one night meets it on one night
                $n = isset($w['days']) ? $w['days'] - 1 : $w['count'] - 1;
                $more = !empty($w['pattern']) ? ', then ' . $w['pattern'] : ($n > 0 ? sprintf(', and on %d more day%s in the next %d days', $n, $n > 1 ? 's' : '', self::HORIZON_DAYS) : '');
                if ($w['rule'] === 'cluster') $o .= '<p class="tt-when">From ' . self::h($this->dayTime($w['window'][0])) . self::h($more) . '</p>';
                else $o .= '<p class="tt-when">Next: ' . self::h($this->dayTime($w['window'][0])) . '&ndash;' . self::h($this->time($w['window'][1])) . ' (' . self::h(self::dur($w['window'][1] - $w['window'][0])) . ')' . self::h($more) . '</p>';
            }
            $o .= '<p>' . self::h($w['why']) . '</p><p class="tt-muted">' . self::h($w['example']) . '</p>';
            $links = [];
            foreach (array_unique($w['jobs']) as $id) {
                $j = $m['byId'][$id] ?? null;
                if (!$j) continue;
                $l = $this->link($j, $j['title']);
                $links[] = $l !== '' ? $l : self::h($j['title']);
            }
            if (isset($w['file'])) $o .= '<p><code class="tt-path">' . self::h($w['file']['text']) . '</code></p>';
            $o .= ($links ? '<p class="tt-flinks">Set up in: ' . implode(', ', $links) . '</p>' : '') . '</div></li>';
        }
        return $o . '</ul>';
    }

    private function dayCharts(array $m): string
    {
        $o = '<h3 class="tt-h">Day by day</h3>';
        $o .= '<p class="tt-muted">Server time (' . self::h($m['context']['timeZone']) . '), the next 7 days from today. A bar runs from the start to the expected end; '
            . 'a hatched end is an estimate, a dashed outline means the length is not known. ex. a mover run that took 40 minutes last night is drawn 40 minutes long.</p>';
        $o .= '<div class="tt-daypick" role="tablist" aria-label="Day" hidden>';
        foreach ($m['days'] as $i => [$s, $e]) {
            $o .= '<button type="button" role="tab" class="tt-dp" data-day="' . $i . '" aria-selected="' . ($i ? 'false' : 'true') . '">' . self::h($i === 0 ? 'Today' : date('D j', $s)) . '</button>';
        }
        $o .= '</div>';
        foreach ($m['days'] as $i => [$s, $e]) $o .= $this->dayChart($m, $i, $s, $e);
        $o .= $this->legend();
        return $o;
    }

    private function dayChart(array $m, int $i, int $ds, int $de): string
    {
        $len = $de - $ds;
        $pct = fn(int $t) => round(max(0, min($len, $t - $ds)) / $len * 100, 3);
        $rows = []; // category => job id => windows
        foreach ($m['windows'] as [$id, $s, $e]) {
            if ($e <= $ds || $s >= $de) continue;
            $j = $m['byId'][$id];
            $rows[self::catOf($j)][$id][] = [$s, $e];
        }
        $freq = [];
        foreach ($m['jobs'] as $j) {
            if (!empty($j['frequent']) && empty($j['schedule']['error']) && TtCron::dayMatches($j['schedule']['parsed'], (int)date('Y', $ds), (int)date('n', $ds), (int)date('j', $ds), $j['schedule']['guard'] ?? null)) $freq[] = $j;
        }
        $label = date('l j F', $ds);
        $o = '<section class="tt-day" data-day="' . $i . '" aria-label="' . self::h($label) . '"><h4 class="tt-dayh">' . self::h($label) . '</h4>';
        if (!$rows && !$freq) return $o . '<p class="tt-muted">Nothing is scheduled on this day.</p></section>';
        $today = $m['now'] >= $ds && $m['now'] < $de;
        $o .= '<div class="tt-scroll" tabindex="0" role="region" aria-label="' . self::h("Jobs on $label, scrolls sideways") . '"><div class="tt-chart' . ($today ? ' tt-today' : '') . '">';
        // the now label has a strip of its own above the hour axis, so it never covers an hour; near the right end it
        // points left
        if ($today) {
            $np = $pct($m['now']);
            $o .= '<div class="tt-lab tt-nowlab" aria-hidden="true"></div><div class="tt-nowrow" aria-hidden="true"><span class="tt-nowflag' . ($np > 88 ? ' tt-flip' : '') . '" style="left:' . $np . '%">Now ' . self::h($this->time($m['now'])) . '</span></div>';
        }
        // axis
        $o .= '<div class="tt-lab tt-axl">' . self::h(date('T', $ds)) . '</div><div class="tt-axis" aria-hidden="true">';
        for ($h = 0; $h <= 24; $h += 3) {
            $t = mktime($h, 0, 0, (int)date('n', $ds), (int)date('j', $ds), (int)date('Y', $ds));
            if ($h === 24) $t = $de;
            $o .= '<span class="tt-tick' . ($h % 6 ? ' tt-minor' : '') . '" style="left:' . $pct($t) . '%">' . sprintf('%02d', $h) . '</span>';
        }
        $o .= '</div>';
        // overlap bands and the now line, behind and over the rows
        $o .= '<div class="tt-over" aria-hidden="true">';
        $conflictIds = $m['hits'] ?? [];
        foreach ($m['overlaps'] as $band) {
            [$sev, $s, $e, $ids] = $band;
            if ($e <= $ds || $s >= $de) continue;
            $o .= '<span class="tt-band tt-band-' . $sev . '" style="left:' . $pct($s) . '%;width:' . max(0.3, $pct($e) - $pct($s)) . '%" title="' . self::h($this->bandWords($m, $band) . ' overlap ' . $this->time($s) . '-' . $this->time($e)) . '"></span>';
        }
        if ($today) $o .= '<span class="tt-now" style="left:' . $pct($m['now']) . '%"></span>';
        $o .= '</div>';
        foreach (array_keys(self::CATS) as $cat) {
            if (empty($rows[$cat])) continue;
            $o .= '<div class="tt-grp"><span class="tt-sw tt-c-' . $cat . '"></span>' . self::h(self::CATS[$cat][0]) . '</div>';
            foreach ($rows[$cat] as $id => $ws) {
                $j = $m['byId'][$id];
                $o .= '<div class="tt-lab" title="' . self::h(self::tip($j)) . '">' . self::h($j['title']) . '</div><div class="tt-track" role="list" aria-label="' . self::h($j['title']) . '">';
                foreach ($ws as [$s, $e]) {
                    $basis = $j['duration']['basis'] ?? 'default';
                    $kind = $basis === 'unknown' ? 'tt-unk' : (in_array($basis, ['history', 'config'], true) ? 'tt-known' : 'tt-est');
                    $sev = null;
                    // only the overlaps on this day: a run that goes on past midnight is marked on each day by its own part
                    $vs = max($s, $ds); $ve = min($e, $de);
                    foreach ($conflictIds[$id] ?? [] as [$cs, $ce, $cv]) if ($cs < $ve && $ce > $vs) $sev = ($sev === 'warning' || $cv === 'warning') ? 'warning' : 'info';
                    $cut = ($s < $ds ? ' tt-cutl' : '') . ($e > $de ? ' tt-cutr' : '');
                    $aria = $j['title'] . (!empty($j['description']) ? ' (' . $j['description'] . ')' : '') . ', ' . $this->time($s) . ' to ' . $this->time($e) . ' (' . self::dur($e - $s) . ', ' . ($kind === 'tt-known' ? 'measured' : ($kind === 'tt-est' ? 'estimated' : 'length unknown')) . ')' . ($sev ? ", overlaps another job, $sev" : '');
                    $o .= '<span role="listitem" class="tt-bar tt-c-' . self::catOf($j) . " $kind$cut" . ($sev ? " tt-hit tt-hit-$sev" : '') . '" style="left:' . $pct($s) . '%;width:' . max(0.45, $pct($e) - $pct($s)) . '%" title="' . self::h($aria) . '" aria-label="' . self::h($aria) . '">'
                        . ($sev ? '<i class="fa fa-' . ($sev === 'warning' ? 'exclamation-triangle' : 'info-circle') . '" aria-hidden="true"></i>' : '') . '</span>';
                }
                $o .= '</div>';
            }
        }
        if ($freq) $o .= '<div class="tt-grp">Runs all day</div>';
        foreach ($freq as $j) {
            $n = $j['schedule']['perDay'];
            $o .= '<div class="tt-lab" title="' . self::h(self::tip($j)) . '"><span class="tt-sw tt-c-' . self::catOf($j) . '"></span>' . self::h($j['title']) . '</div>';
            $o .= '<div class="tt-track"><span class="tt-dense tt-c-' . self::catOf($j) . '" role="img" aria-label="' . self::h(self::tip($j) . ', ' . $j['schedule']['text'] . ", $n runs a day") . '"></span><span class="tt-densel">' . self::h($j['schedule']['text'] . ", $n a day") . '</span></div>';
        }
        return $o . '</div></div></section>';
    }

    private function legend(): string
    {
        $o = '<div class="tt-legend" aria-label="Legend">';
        foreach (self::CATS as $cat => [$name, $slot]) {
            if ($cat === 'sleep') continue;
            $o .= '<span><span class="tt-sw tt-c-' . $cat . '"></span>' . self::h($name) . '</span>';
        }
        $o .= '<span><span class="tt-key tt-known"></span>measured length</span><span><span class="tt-key tt-est"></span>estimated length</span><span><span class="tt-key tt-unk"></span>length not known</span>';
        $o .= '<span><span class="tt-key tt-kband-warning"></span><i class="fa fa-exclamation-triangle" aria-hidden="true"></i> overlap, warning</span><span><span class="tt-key tt-kband-info"></span><i class="fa fa-info-circle" aria-hidden="true"></i> overlap, information</span>';
        return $o . '</div>';
    }

    /** 7 x 24: how many jobs start in each hour, and the hours with an overlap. */
    private function weekGrid(array $m): string
    {
        $o = '<h3 class="tt-h">The week at a glance</h3><p class="tt-muted">Each square is one hour; the darker, the more jobs start in it. '
            . 'A hatched square holds an overlap. ex. a dark square at 04:00 on Sunday is where several weekly jobs start together. Jobs that run every few minutes are left out, they would fill every square.</p>';
        $cells = []; $over = [];
        foreach ($m['windows'] as [$id, $s, $e]) {
            foreach ($m['days'] as $i => [$ds, $de]) if ($s >= $ds && $s < $de) $cells[$i][(int)date('G', $s)][] = $m['byId'][$id]['title'];
        }
        foreach ($m['overlaps'] as [$sev, $s, $e, $ids, $pairs, $n]) {
            $names = array_map(fn($p) => $m['byId'][$p[0]]['title'] . ' + ' . $m['byId'][$p[1]]['title'], $pairs);
            if ($n > count($pairs)) $names[] = sprintf('%d more pair%s', $n - count($pairs), $n - count($pairs) > 1 ? 's' : '');
            foreach ($m['days'] as $i => [$ds, $de]) {
                for ($t = max($s, $ds); $t < min($e, $de); $t = (intdiv($t, 3600) + 1) * 3600) {
                    foreach ($names as $x) $over[$i][(int)date('G', $t)][$x] = $x;
                }
            }
        }
        $max = 1;
        foreach ($cells as $d) foreach ($d as $l) $max = max($max, count($l));
        $o .= '<div class="tt-scroll" tabindex="0" role="region" aria-label="Week grid, scrolls sideways"><table class="tt-week"><thead><tr><th scope="col"><span class="tt-sr">Day</span></th>';
        for ($h = 0; $h < 24; $h++) $o .= '<th scope="col">' . ($h % 3 ? '<span class="tt-sr">' . sprintf('%02d', $h) . '</span>' : sprintf('%02d', $h)) . '</th>';
        $o .= '</tr></thead><tbody>';
        foreach ($m['days'] as $i => [$ds, $de]) {
            $o .= '<tr><th scope="row">' . self::h(date('D j', $ds)) . '</th>';
            for ($h = 0; $h < 24; $h++) {
                $l = $cells[$i][$h] ?? []; $ov = array_unique($over[$i][$h] ?? []);
                $lvl = $l ? (int)ceil(count($l) / $max * 4) : 0;
                $tip = sprintf('%s %02d:00', date('D j', $ds), $h) . ': ' . ($l ? count($l) . ' start' . (count($l) > 1 ? 's' : '') . ' (' . implode(', ', array_unique($l)) . ')' : 'no starts') . ($ov ? '; overlap: ' . implode('; ', $ov) : '');
                $o .= '<td class="tt-l' . $lvl . ($ov ? ' tt-ov' : '') . '" title="' . self::h($tip) . '"><span class="tt-sr">' . self::h($tip) . '</span>' . ($ov ? '<span aria-hidden="true">!</span>' : '') . '</td>';
            }
            $o .= '</tr>';
        }
        return $o . '</tbody></table></div>';
    }

    /** Jobs that do not run every week: their runs from day 8 to day 35. */
    private function later(array $m): string
    {
        $from = $m['days'][6][1]; $to = $m['days'][0][0] + self::HORIZON_DAYS * 86400;
        $runs = [];
        foreach ($m['jobs'] as $j) {
            if (($j['schedule']['type'] ?? '') !== 'cron' || !empty($j['frequent']) || !empty($j['schedule']['error'])) continue;
            $week = TtCron::expand($j['schedule']['parsed'], $m['days'][0][0], $from, 50, $j['schedule']['guard'] ?? null, $j['schedule']['every7Base'] ?? null);
            $after = TtCron::expand($j['schedule']['parsed'], $from, $to, 10, $j['schedule']['guard'] ?? null, $j['schedule']['every7Base'] ?? null);
            if (count($after) >= 4 && count($week) > 0) continue;   // weekly or more often: the 7 days above show it
            foreach ($after as $t) $runs[] = [$t, $j];
        }
        if (!$runs) return '';
        usort($runs, fn($a, $b) => $a[0] <=> $b[0]);
        $o = '<h3 class="tt-h">Later this month</h3><p class="tt-muted">Jobs that do not run every week, such as a monthly parity check, in the ' . self::HORIZON_DAYS . ' days from today.</p><ul class="tt-later">';
        foreach ($runs as [$t, $j]) $o .= '<li><span class="tt-sw tt-c-' . self::catOf($j) . '"></span><span class="tt-tnum">' . self::h($this->dayTime($t)) . '</span> ' . self::h($j['title']) . ' <span class="tt-muted">(' . self::h(self::lenWords($j['duration'])) . ')</span></li>';
        return $o . '</ul>';
    }

    /* ---------- List tab ---------- */

    public function listView(): string
    {
        $m = $this->model();
        $o = $this->nextRuns($m);
        $o .= '<h3 class="tt-h">Every scheduled job</h3><p class="tt-muted">Where each job comes from (file and line on the server), when it runs and how long it is expected to take. '
            . 'The length comes from the server\'s own history where there is one; otherwise the stated assumption is used for the overlap check.</p>';
        $o .= '<div class="tt-tablewrap"><table class="tt-jobs"><thead><tr><th scope="col">Job</th><th scope="col">When</th><th scope="col">Next run</th><th scope="col">Length</th><th scope="col">Defined in</th><th scope="col"><span class="tt-sr">Settings</span></th></tr></thead><tbody>';
        $jobs = $m['jobs'];
        usort($jobs, fn($a, $b) => (self::CATS[self::catOf($a)][1] ?: 99) <=> (self::CATS[self::catOf($b)][1] ?: 99) ?: strcmp($a['title'], $b['title']));
        foreach ($jobs as $j) {
            $s = $j['schedule'];
            $next = $s['type'] === 'cron' ? TtAnalyse::nextRun($j, $m['now']) : null;
            $when = $s['text'] ?? '';
            if (!empty($s['error'])) $when = 'cannot be read: ' . $s['error'];
            $len = $s['type'] === 'cron' && !empty($j['frequent']) ? 'short, runs ' . $s['perDay'] . ' times a day' : (isset($j['duration']) && in_array($s['type'], ['cron'], true) ? self::lenWords($j['duration']) . ' (' . ($j['duration']['basis'] === 'history' ? 'measured' : ($j['duration']['basis'] === 'config' ? 'from its settings' : 'assumed')) . ')' : '');
            $src = $j['source']['file'] . ($j['source']['line'] ? ':' . $j['source']['line'] : '');
            $o .= '<tr class="tt-row-' . self::catOf($j) . '"><td data-h="Job"><span class="tt-sw tt-c-' . self::catOf($j) . '"></span><strong>' . self::h($j['title']) . '</strong><br><span class="tt-muted">' . self::h($j['owner']) . '</span>'
                . (!empty($j['description']) ? '<br><span class="tt-muted">' . self::h($j['description']) . '</span>' : '')
                . (!empty($j['note']) ? '<br><span class="tt-muted">' . self::h($j['note']) . '</span>' : '')
                . (!empty($j['conditional']) ? '<br><span class="tt-muted">' . self::h($j['conditional']) . '</span>' : '') . '</td>'
                . '<td data-h="When">' . self::h($when) . (!empty($s['expr']) && $s['type'] === 'cron' ? '<br><code>' . self::h($s['expr']) . '</code>' : '') . '</td>'
                . '<td data-h="Next run" class="tt-tnum">' . ($next ? self::h($this->dayTime($next)) : '<span class="tt-muted">' . self::h($s['type'] === 'cron' ? 'not in the next year' : 'not on the clock') . '</span>') . '</td>'
                . '<td data-h="Length">' . self::h($len) . (isset($j['duration']['note']) && $len !== '' && empty($j['frequent']) ? '<br><span class="tt-muted">' . self::h($j['duration']['note']) . '</span>' : '') . '</td>'
                . '<td data-h="Defined in"><code class="tt-path">' . self::h($src) . '</code>' . (isset($j['source']['via']) ? '<br><span class="tt-muted">run by ' . self::h($j['source']['via']) . '</span>' : '') . '</td>'
                . '<td data-h="Settings">' . $this->link($j, 'Settings') . '</td></tr>';
        }
        $o .= '</tbody></table></div>';
        $ctx = $m['context'];
        $o .= '<h3 class="tt-h">What the schedules depend on</h3><ul class="tt-ctx">';
        $o .= '<li>Array started at boot: <strong>' . self::h($ctx['startArray'] === 'yes' ? 'yes' : 'no') . '</strong>. <span class="tt-muted">If not, jobs that need the array do nothing after a reboot until it is started. ex. a power cut at night.</span> <a class="tt-go" href="/Settings/DiskSettings">Disk Settings</a></li>';
        $o .= '<li>Default spin down delay: <strong>' . self::h($ctx['spindownDelay'] === '0' ? 'never' : ((int)$ctx['spindownDelay'] >= 15 ? $ctx['spindownDelay'] . ' minutes' : $ctx['spindownDelay'] . ' hour(s)')) . '</strong>. <span class="tt-muted">Jobs that touch the array wake the disks; ex. an hourly job keeps them spinning with a short delay.</span> <a class="tt-go" href="/Settings/DiskSettings">Disk Settings</a></li>';
        $o .= '<li>Time zone: <strong>' . self::h($ctx['timeZone']) . '</strong>. <span class="tt-muted">Cron runs every job in server time, which is the time shown here.</span> <a class="tt-go" href="/Settings/DateTime">Date and Time</a></li>';
        $o .= '</ul>';
        foreach ($m['notes'] as $n) $o .= '<p class="tt-note"><i class="fa fa-info-circle" aria-hidden="true"></i> ' . self::h($n) . '</p>';
        return $o;
    }

    private function nextRuns(array $m): string
    {
        $runs = [];
        foreach ($m['jobs'] as $j) {
            if (($j['schedule']['type'] ?? '') !== 'cron' || !empty($j['frequent']) || !empty($j['schedule']['error'])) continue;
            foreach (TtCron::expand($j['schedule']['parsed'], $m['now'], $m['now'] + self::HORIZON_DAYS * 86400, 10, $j['schedule']['guard'] ?? null, $j['schedule']['every7Base'] ?? null) as $t) $runs[] = [$t, $j];
        }
        usort($runs, fn($a, $b) => $a[0] <=> $b[0] ?: strcmp($a[1]['title'], $b[1]['title']));
        $runs = array_slice($runs, 0, 10);
        $o = '<h3 class="tt-h">Next 10 runs</h3><ol class="tt-next">';
        foreach ($runs as [$t, $j]) {
            $in = $t - $m['now'];
            $rel = $in < 3600 ? 'in ' . max(1, (int)round($in / 60)) . ' min' : ($in < 86400 ? 'in ' . self::dur($in) : 'in ' . (int)round($in / 86400) . ' day' . ((int)round($in / 86400) > 1 ? 's' : ''));
            $o .= '<li><span class="tt-sw tt-c-' . self::catOf($j) . '"></span><span class="tt-tnum">' . self::h($this->dayTime($t)) . '</span> <span class="tt-muted">(' . self::h($rel) . ')</span> ' . self::h($j['title']) . '</li>';
        }
        return $o . '</ol>';
    }

    /* ---------- Plan tab ---------- */

    /** The preference from the page's GET form: [key, quiet hours]. Nothing chosen, or anything not valid, is "none":
     *  no quiet hours, as when a server may be loud is the owner's choice and not one to assume. */
    public static function preference(array $get): array
    {
        $k = is_string($get['quiet'] ?? null) ? $get['quiet'] : 'none';
        $q = TtPlan::quietHours($k, $get['from'] ?? null, $get['to'] ?? null);
        if ($q === null) { $k = 'none'; $q = TtPlan::PRESETS['none']; }
        return [$k, $q];
    }

    public function planView(array $get = []): string
    {
        $m = $this->model();
        [$key, $quiet] = self::preference($get);
        $o = $this->prefForm($key, $quiet);
        $plan = (new TtPlan($m['jobs'], $m['now'], $quiet))->plan();
        $o .= $this->planSummary($plan);
        $o .= $this->planMoves($m, $plan);
        $o .= $this->planConflicts($m, $plan);
        $o .= $this->planKept($m, $plan);
        $o .= $this->planWeek($m, $plan);
        $o .= $this->planBlind($m);
        return $o;
    }

    private function prefForm(string $key, array $q): string
    {
        $hh = fn(int $h) => sprintf('%02d:00', $h);
        $none = TtPlan::noQuiet($q);
        $opts = [
            'none' => ['No quiet hours', 'Only keeps jobs from overlapping; heavy disk work may run at any hour.', 'The default: when a server may be loud is your choice. Ex. a server in a closet, a garage or a basement, where nobody hears it at night.'],
            'nights' => ['Quiet nights', 'Disks and fans rest 22:00-08:00; heavy jobs run 08:00-22:00.', 'Also moves disk-heavy jobs out of the night. Ex. if the server is in a bedroom or living room, a scrub of an array disk at 03:00 moves to 13:00.'],
            'days' => ['Quiet days / cheap power', 'Heavy jobs run 23:00-07:00; the disks rest in the day.', 'Also moves disk-heavy jobs out of the day. Ex. for a night electricity rate, or a server next to a home office, the parity check runs in nightly parts, 23:00-07:00.'],
            'custom' => ['Custom quiet hours', 'Your own quiet hours; heavy jobs run in the rest of the day.', 'Ex. quiet 18:00-09:00 puts heavy jobs between 09:00 and 18:00, when solar power covers them.'],
        ];
        $o = '<form method="get" class="tt-pref" id="tt-pref"><fieldset><legend class="tt-h">Should some hours be quiet?</legend>';
        foreach ($opts as $k => [$name, $what, $why]) {
            $o .= '<div class="tt-opt"><input type="radio" name="quiet" id="tt-q-' . $k . '" value="' . $k . '"' . ($k === $key ? ' checked' : '') . ' aria-describedby="tt-qd-' . $k . '">'
                . '<label for="tt-q-' . $k . '"><strong>' . self::h($name) . '</strong> <span>' . self::h($what) . '</span></label>'
                . '<p class="tt-muted" id="tt-qd-' . $k . '">' . self::h($why) . '</p></div>';
        }
        $sel = function (string $name, int $v, string $label) {
            $s = '<label for="tt-' . $name . '">' . self::h($label) . '</label> <select name="' . $name . '" id="tt-' . $name . '">';
            for ($h = 0; $h < 24; $h++) $s .= '<option value="' . $h . '"' . ($h === $v ? ' selected' : '') . '>' . sprintf('%02d:00', $h) . '</option>';
            return $s . '</select>';
        };
        // with no quiet hours the hour lists start from the nights preset, a sensible first pick for custom hours
        $cq = $none ? TtPlan::PRESETS['nights'] : $q;
        $o .= '<div class="tt-custom">' . $sel('from', $cq[0], 'Quiet from') . ' ' . $sel('to', $cq[1], 'to') . ' <span class="tt-muted">(used with Custom quiet hours)</span></div>';
        $o .= '<p><button type="submit">Show plan</button> <span class="tt-muted">Quiet hours now: ' . self::h($none ? 'none' : $hh($q[0]) . '-' . $hh($q[1])) . '. The choice is kept in this browser only; Timetable changes nothing on the server, every change below is yours to make on the page named.</span></p>';
        return $o . '</fieldset></form>';
    }

    private function planSummary(array $p): string
    {
        $sum = fn(array $a) => array_sum($a);
        $n = count($p['moves']);
        $wk = fn(int $sec) => round($sec / 3600 / (TtPlan::DAYS / 7), 1);
        $none = TtPlan::noQuiet($p['quiet']);
        $qw = $none ? 'none' : vsprintf('%02d:00-%02d:00', $p['quiet']);
        $o = '<h3 class="tt-h">The plan <span class="tt-count">' . self::h($n ? "$n change" . ($n > 1 ? 's' : '') . ' suggested' : 'nothing to change') . '</span> <span class="tt-muted">Quiet hours: ' . self::h($qw) . '</span></h3>';
        $o .= '<ul class="tt-psum">';
        $o .= '<li>Times two jobs meet in the next 12 months: <strong>' . $sum($p['before']) . '</strong> now, <strong>' . $sum($p['after']) . '</strong> after the plan. <span class="tt-muted">A meeting is one day two jobs run at the same time in a way that matters (the same rules as the Findings).</span></li>';
        if (!$none) $o .= '<li>Hours a week that jobs reading or writing the array disks run in your quiet hours: <strong>' . $wk($p['beforeQuiet']) . ' h</strong> now, <strong>' . $wk($p['afterQuiet']) . ' h</strong> after. <span class="tt-muted">An average over the year, ex. a monthly check of 14 hours counts about 3 hours a week.</span></li>';
        return $o . '</ul>';
    }

    private function planMoves(array $m, array $p): string
    {
        if (!$p['moves'] && $p['noChange'] !== null) return '<p class="tt-ok"><strong>No change suggested.</strong> The moves tried would leave the jobs meeting no less than now (weighted cost ' . (int)$p['noChange']['before'] . ' now, ' . (int)$p['noChange']['after'] . ' with them), so keeping the times as they are is better. <span class="tt-muted">Weighted: a meeting that puts data at risk counts 100 speed meetings, one that stops containers 10; a plan is shown only when it is strictly better than now.</span></p>';
        if (!$p['moves']) return '<p class="tt-ok"><strong>No change suggested.</strong> No move makes the schedule better for this choice: either nothing overlaps' . (TtPlan::noQuiet($p['quiet']) ? '' : ' and nothing heavy runs in the quiet hours') . ', or every other time would make another pair of jobs meet.</p>';
        $o = count($p['moves']) > 1 ? '<p class="tt-muted">Make the changes in this order: with only the ones above it made, each one meets no job it does not meet now. Ex. a job that moves to a time another job leaves comes after that job\'s move.</p>' : '';
        $o .= '<ol class="tt-plan">';
        [$qf, $qt] = $p['quiet'];
        $title = fn(string $id) => $m['byId'][$id]['title'] ?? $id;
        foreach ($p['moves'] as $mv) {
            $j = $m['byId'][$mv['id']];
            $grp = count($mv['old']['ids']) > 1;
            $name = $grp ? 'the parity check and its parts' : $j['title'];
            $o .= '<li class="tt-pm tt-tier' . $mv['tier'] . '"><p class="tt-ptier">' . self::h(TtPlan::TIER_NAMES[$mv['tier']]) . '</p>';
            $o .= '<p class="tt-ftitle"><span class="tt-sw tt-c-' . self::catOf($j) . '"></span>Move ' . self::h($name) . ' from ' . self::h(TtPlan::short($mv['old'], $j)) . ' to ' . self::h(TtPlan::short($mv['new'], $j)) . '</p>';
            // why
            $why = [];
            if (isset($mv['quietFrom']) && $mv['quietFrom'] > 0) $why[] = 'it reads or writes the array disks for about ' . self::dur($mv['old']['dur']) . ', and at ' . TtPlan::short($mv['old'], $j) . ' that falls in your quiet hours (' . sprintf('%02d:00-%02d:00', $qf, $qt) . ')';
            $freedCounts = [];
            foreach ($mv['freed'] as $k) $freedCounts[$k] = $p['before'][$k] ?? 0;
            foreach ($this->meetWords($m, $mv['id'], $freedCounts, null) as $w) $why[] = 'it meets ' . $w;
            $o .= '<p><strong>Why:</strong> ' . self::h($why ? ucfirst(implode('; ', $why)) . '.' : 'it makes room for the other moves.') . '</p>';
            $o .= $this->tradeoff($m, $p, $mv['id']);
            // what it frees
            $free = [];
            if (isset($mv['quietFrom'])) {
                $h = round(($mv['quietFrom'] - ($mv['quietTo'] ?? 0)) / 3600 / (TtPlan::DAYS / 7), 1);
                if ($h > 0) $free[] = "$h h a week of your quiet hours";
            }
            $gone = array_filter($freedCounts, fn($n, $k) => !isset($p['after'][$k]), ARRAY_FILTER_USE_BOTH);
            $fewer = array_diff_key($freedCounts, $gone);
            if ($gone) $free[] = 'no more meetings with ' . implode(', ', $this->meetWords($m, $mv['id'], $gone, null, false));
            if ($fewer) $free[] = 'fewer days with ' . implode(', ', $this->meetWords($m, $mv['id'], $fewer, null, false));
            if ($free) $o .= '<p><strong>Frees:</strong> ' . self::h(implode('; ', $free)) . '.</p>';
            // checked
            $still = [];
            foreach ($p['after'] as $k => $n) {
                [, $a, $b] = explode('|', $k);
                if ($a === $mv['id'] || $b === $mv['id']) $still[$k] = $n;
            }
            $o .= '<p class="tt-muted"><strong>Checked</strong> against the ' . (int)$p['others'] . ' other planned jobs over the next 12 months, with all the moves of this plan made: it meets no job it does not meet now, and no meeting that puts data or containers at risk happens on more days than now.'
                . ($still ? self::h(' Still meets: ' . implode('; ', $this->meetWords($m, $mv['id'], $still, $p['before'])) . '.') : '') . '</p>';
            if (!empty($mv['with'])) $o .= '<p><strong>Make it together with</strong> ' . self::h(implode(', ', array_map($title, $mv['with']))) . ': made before them, it meets a job that one of them moves away first.</p>';
            if ($grp && $mv['new']['inc'] !== null && $mv['new']['inc']['dur'] < $mv['old']['inc']['dur']) {
                $o .= '<p class="tt-muted">The parts get shorter (' . self::h(self::dur($mv['old']['inc']['dur']) . ' to ' . self::dur($mv['new']['inc']['dur'])) . ') to fit the hours that may be loud, so the check takes more days to finish.</p>';
            }
            if (!$grp && $j['category'] === 'parity' && ($mv['quietTo'] ?? 0) > 0) {
                $o .= '<p class="tt-muted">The check takes about ' . self::h(self::dur($mv['old']['dur'])) . ', longer than the hours that may be loud; to keep it out of the quiet hours entirely, split it into parts: Parity Check Tuning ("Increment resume time" and "Increment pause time") or "Cumulative parity check" on the Parity Check page.</p>';
            }
            // where
            $daysChanged = $mv['old']['parsed']['dom'] != $mv['new']['parsed']['dom'] || $mv['old']['parsed']['dow'] != $mv['new']['parsed']['dow'];
            $o .= '<ul class="tt-where">';
            foreach ($mv['old']['ids'] as $i => $id) {
                $jj = $m['byId'][$id];
                [$page, $field] = TtPlan::where($jj, $daysChanged);
                $set = $i === 0 ? TtPlan::when(['parsed' => $mv['new']['parsed'], 'inc' => null, 'dur' => $mv['new']['dur'], 'guard' => $mv['new']['guard']], $jj) : TtPlan::when($mv['new'], $jj);
                if ($i > 0) { $s0 = array_key_first($mv['new']['inc']['parsed']['hour']) * 60 + array_key_first($mv['new']['inc']['parsed']['min']); $e0 = ($s0 + intdiv($mv['new']['inc']['dur'], 60)) % 1440; $set = sprintf('resume %02d:%02d, pause %02d:%02d', intdiv($s0, 60), $s0 % 60, intdiv($e0, 60), $e0 % 60); }
                $link = $this->link($jj, $page);
                $o .= '<li><span class="tt-wl">Where:</span> ' . ($link !== '' ? $link : self::h($page)) . ', ' . self::h(preg_match('/^[A-Z][a-z]/', $field) ? lcfirst($field) : $field) . '. <span class="tt-wl">Set to:</span> ' . self::h($set) . '</li>';
            }
            $o .= '</ul></li>';
        }
        return $o . '</ol>';
    }

    /** The trade-off of one move: the meetings it adds against the ones it removes, from the plan's before and after
     *  counts of the pairs this job is in. Speed meetings may rise when the move removes more weighted meetings. */
    private function tradeoff(array $m, array $p, string $id): string
    {
        $add = []; $rem = [0, 0, 0, 0];
        foreach (array_unique(array_merge(array_keys($p['before']), array_keys($p['after']))) as $k) {
            [$rule, $a, $b] = explode('|', $k);
            if ($a !== $id && $b !== $id) continue;
            $d = ($p['after'][$k] ?? 0) - ($p['before'][$k] ?? 0);
            if ($d > 0) $add[$k] = $p['after'][$k]; elseif ($d < 0) $rem[TtPlan::TIERS[$rule]] -= $d;
        }
        if (!$add) return '<p class="tt-muted"><strong>Trade-off:</strong> none, it adds no meeting with any job.</p>';
        $gone = [];
        foreach ([1 => 'that put data at risk', 2 => 'that stop containers', 3 => 'that slow the jobs'] as $t => $w) if ($rem[$t] > 0) $gone[] = $rem[$t] . ' meeting day' . ($rem[$t] > 1 ? 's' : '') . ' ' . $w;
        return '<p><strong>Trade-off:</strong> it meets ' . self::h(implode('; ', $this->meetWords($m, $id, $add, $p['before']))) . ' (these only slow the jobs while they overlap)'
            . ($gone ? ', and it removes ' . self::h(implode(', ', $gone)) . ', which count for more' : '') . '. <span class="tt-muted">A move is taken only when it removes more weighted meetings than it adds, or adds none and frees quiet hours.</span></p>';
    }

    /** Where the quiet hours and the meetings pulled apart, and which one won (always the meetings). */
    private function planConflicts(array $m, array $p): string
    {
        if (empty($p['conflicts'])) return '';
        $o = '<h3 class="tt-h">Quiet hours or fewer meetings</h3><p class="tt-muted">For these jobs the quiet hours and the meetings pulled apart. The meetings won: a move that makes jobs meet more often than they do now is not worth a quieter night. Ex. a check moved into the night that then meets the nightly library scans on 60 days instead of 36.</p><ul class="tt-later">';
        foreach ($p['conflicts'] as $c) {
            $j = $m['byId'][$c['id']];
            $wk = fn(int $s) => round($s / 3600 / (TtPlan::DAYS / 7), 1);
            $o .= '<li><strong>' . self::h($j['title']) . '</strong> stays at ' . self::h(TtPlan::short($p['origEnts'][$c['id']], $j)) . ': at ' . self::h(TtPlan::short($c['to'], $j)) . ' it would run ' . $wk($c['quietNow'] - $c['quietIf']) . ' h a week less in the quiet hours, but it would meet '
                . self::h(implode('; ', $this->meetWords($m, $c['id'], $c['adds'], $c['was']))) . ' (weighted cost ' . ($c['cost'] > 0 ? '+' : '') . (int)$c['cost'] . ').</li>';
        }
        return $o . '</ul>';
    }

    /** Meetings of one job in words: the ones that put data or containers at risk one by one, the ones with app tasks
     *  as one group ("6 app tasks (Plex ..., ...) on up to 24 days each"), so a list of library walks stays one line.
     *  $counts: pair key => days; $was: counts before the plan, to say "as now" or "now N". */
    private function meetWords(array $m, string $id, array $counts, ?array $was, bool $withWhy = true): array
    {
        $title = fn(string $x) => $m['byId'][$x]['title'] ?? $x;
        $days = fn(int $n) => $n . ' day' . ($n === 1 ? '' : 's');
        $out = []; $apps = [];
        foreach ($counts as $k => $n) {
            [$rule, $a, $b] = explode('|', $k);
            $other = $a === $id ? $b : $a;
            $now = $was === null ? '' : (($was[$k] ?? 0) === $n ? ', as now' : ', now ' . ($was[$k] ?? 0));
            if ($rule === 'overlap-any' && ($m['byId'][$other]['category'] ?? '') === 'app') { $apps[$other] = [$n, $now]; continue; }
            $out[] = $title($other) . ($withWhy || $was !== null ? ' on ' . $days($n) . ($was === null ? ' of the next 12 months' : $now) : '') . ($withWhy ? ': ' . self::ruleWords($rule) : '');
        }
        if ($apps) {
            $max = max(array_column($apps, 0));
            $same = count(array_unique(array_column($apps, 1))) === 1 ? reset($apps)[1] : '';
            $names = implode(', ', array_map($title, array_keys($apps)));
            $out[] = (count($apps) === 1 ? $names : count($apps) . " app tasks ($names)")
                . ($withWhy || $was !== null ? ' on up to ' . $days($max) . (count($apps) > 1 ? ' each' : '') . ($was === null ? ' of the next 12 months' : $same) : '')
                . ($withWhy ? ': ' . (count($apps) > 1 ? 'they read the media library on the same disks' : self::ruleWords('overlap-any')) : '');
        }
        return $out;
    }

    private static function ruleWords(string $rule): string
    {
        return [
            'parity-parity' => 'two checks at once read the same disks at full speed',
            'scrub-parity' => 'a scrub or balance during a parity check reads the same disks, so both take longer',
            'pool-pool' => 'two scrubs or balances of the same disks at once (btrfs refuses a balance next to a scrub)',
            'scrub-balance' => 'a scrub and a balance of the same pool at once',
            'mover-parity' => 'the mover and the check both read and write the array disks and slow each other down',
            'backup-parity' => 'the backup reads and writes array disks during the check, so the containers stay down longer',
            'backup-mover' => 'the backup stops containers while the mover moves files of the same shares',
            'containers-twice' => 'both stop or restart containers',
            'app-stopped' => 'the backup has this app\'s container stopped during its task time',
            'overlap-any' => 'both read or write the array disks',
            'mover-mover' => 'two movers share the same disks',
            'pool-mover' => 'the mover writes to the pool being scrubbed or balanced',
            'pool-backup' => 'the backup reads or writes the pool being scrubbed or balanced',
            'trim-parity' => 'TRIM can pause writes to the pool during the check',
        ][$rule] ?? $rule;
    }

    private function planKept(array $m, array $p): string
    {
        $o = '';
        $title = fn(string $id) => $m['byId'][$id]['title'] ?? $id;
        if ($p['kept']) {
            $o .= '<h3 class="tt-h">Stays where it is</h3><ul class="tt-later">';
            foreach ($p['kept'] as $k) {
                $j = $m['byId'][$k['id']];
                $w = $j['schedule']['text'] ?? '';
                if ($k['why'] === 'quiet' && TtPlan::noQuiet($p['quiet'])) $why = 'It wakes no array disk' . (isset($j['storage']) && is_array($j['storage']) ? ' (it uses ' . TtCollect::storageWords($j['storage']) . ')' : '') . '; with no quiet hours chosen it moves only when it meets another job.';
                elseif ($k['why'] === 'quiet') $why = 'It wakes no array disk' . (isset($j['storage']) && is_array($j['storage']) ? ' (it uses ' . TtCollect::storageWords($j['storage']) . ')' : '') . ', so it is not heard' . (!empty($j['stops']) ? '; at night the containers it stops bother the fewest people.' : '.');
                elseif ($k['why'] === 'threshold') $why = 'It starts often but moves files only above ' . (int)$j['threshold'] . ' % pool fill, so most runs touch no array disk; there is no single time to move it to.';
                else $why = 'It has no single start time to move, or it is part of Unraid itself (ex. the daily system scripts).';
                $o .= '<li><span class="tt-sw tt-c-' . self::catOf($j) . '"></span><strong>' . self::h($j['title']) . '</strong>, ' . self::h($w) . '. ' . self::h($why) . '</li>';
            }
            $o .= '</ul>';
        }
        $res = array_values(array_filter($p['residual'], fn($r) => $r['tier'] < 4 || $r['count'] > 0));
        if ($res) {
            $o .= '<h3 class="tt-h">Still overlapping after the plan</h3><p class="tt-muted">No time was found for these that does not make another pair meet, or no time fits them; they are left for you to judge.</p><ul class="tt-later">';
            foreach ($res as $r) {
                if (str_starts_with($r['key'], 'quiet|')) {
                    $id = substr($r['key'], 6);
                    $e = $p['ents'][$id] ?? null;
                    // longer than the hours that may be loud: no start time fits it, whatever else runs
                    $long = $e !== null && $e['inc'] === null && $p['work'][1] > 0 && $e['dur'] > $p['work'][1] * 60;
                    $why = $long ? '; it takes about ' . self::dur($e['dur']) . ', longer than the ' . intdiv($p['work'][1], 60) . ' hours that may be loud, so no start time keeps it out of the quiet hours.'
                        : (!empty($r['movable']) ? '; every time in the other hours would make it meet another job more often.' : '; it has no single start time to move.');
                    $o .= '<li>' . self::h(TtPlan::TIER_NAMES[4]) . ': <strong>' . self::h($title($id)) . '</strong> still runs about ' . self::h((string)round($r['count'] / 3600 / (TtPlan::DAYS / 7), 1)) . ' h a week in the quiet hours'
                        . self::h($why) . ($long && ($m['byId'][$id]['category'] ?? '') === 'parity' ? ' <span class="tt-muted">To keep it out of the quiet hours entirely, split it into parts: Parity Check Tuning ("Increment resume time" and "Increment pause time") or "Cumulative parity check" on the Parity Check page.</span>' : '') . '</li>';
                    continue;
                }
                [$rule, $a, $b] = explode('|', $r['key']);
                $was = (int)($p['before'][$r['key']] ?? 0);
                $o .= '<li>' . self::h(TtPlan::TIER_NAMES[$r['tier']]) . ': <strong>' . self::h($title($a)) . '</strong> and <strong>' . self::h($title($b)) . '</strong> on ' . (int)$r['count'] . ' day' . ($r['count'] === 1 ? '' : 's') . ' of the next 12 months' . ($was !== (int)$r['count'] ? " (now $was)" : ' (as now)') . ': ' . self::h(self::ruleWords($rule)) . '.'
                    . ($rule === 'scrub-parity' ? ' <span class="tt-muted">Ex. a weekly scrub meets a monthly check in the months the check day falls on the scrub\'s weekday; a monthly scrub on a day far from the check avoids it.</span>' : '') . '</li>';
            }
            $o .= '</ul>';
        }
        return $o;
    }

    /** Now and after the plan, the 7 days from today, one pair of rows per moved job; quiet hours shaded. */
    private function planWeek(array $m, array $p): string
    {
        [$ws] = $m['days'][0]; $we = $m['days'][6][1];
        $len = $we - $ws;
        $pct = fn(int $t) => round(max(0, min($len, $t - $ws)) / $len * 100, 3);
        $ids = array_map(fn($mv) => $mv['id'], $p['moves']);
        foreach ($p['ents'] as $id => $_) if (!in_array($id, $ids, true) && TtAnalyse::heavy($m['byId'][$id]) && count($ids) < 14) $ids[] = $id;
        // jobs that do not run in these 7 days, before or after, are named under the chart instead of drawn as empty rows
        $inWeek = fn(array $wins) => (bool)array_filter($wins, fn($w) => $w[1] > $ws && $w[0] < $we);
        $away = array_values(array_filter($ids, fn($id) => !$inWeek($p['origWins'][$id] ?? []) && !$inWeek($p['wins'][$id] ?? [])));
        $ids = array_values(array_diff($ids, $away));
        if (!$ids && !$away) return '';
        [$qf, $qt] = $p['quiet'];
        $none = TtPlan::noQuiet($p['quiet']);
        $shade = '';
        for ($d = $none ? 7 : -1; $d < 7; $d++) {
            $s = mktime($qf, 0, 0, (int)date('n', $ws), (int)date('j', $ws) + $d, (int)date('Y', $ws));
            $e = mktime($qt, 0, 0, (int)date('n', $ws), (int)date('j', $ws) + $d + ($qt <= $qf ? 1 : 0), (int)date('Y', $ws));
            if ($e <= $ws || $s >= $we) continue;
            $shade .= '<span class="tt-quiet" style="left:' . $pct($s) . '%;width:' . ($pct($e) - $pct($s)) . '%"></span>';
        }
        $o = '<h3 class="tt-h">The week before and after</h3><p class="tt-muted">The 7 days from today. ' . ($none ? '' : 'Shaded: your quiet hours. ') . 'For each job, the upper row is now (hatched) and the lower row is after the plan (solid). '
            . ($none ? 'Ex. a bar that no longer lines up with another job\'s bar is a job that no longer meets it.' : 'Ex. a bar that leaves the shaded part is a job no longer heard at night.') . '</p>';
        $o .= '<div class="tt-scroll" tabindex="0" role="region" aria-label="Week before and after the plan, scrolls sideways"><div class="tt-mw"><div class="tt-lab"></div><div class="tt-mwaxis" aria-hidden="true">';
        foreach ($m['days'] as $i => [$s, $e]) $o .= '<span style="left:' . $pct($s) . '%">' . self::h(date('D j', $s)) . '</span>';
        $o .= '</div>';
        $moved = array_flip(array_map(fn($mv) => $mv['id'], $p['moves']));
        foreach ($ids as $id) {
            $j = $m['byId'][$id];
            foreach (['now' => $p['origWins'][$id] ?? [], 'plan' => $p['wins'][$id] ?? []] as $row => $wins) {
                $in = array_values(array_filter($wins, fn($w) => $w[1] > $ws && $w[0] < $we));
                $words = $in ? implode('; ', array_map(fn($w) => date('D H:i', $w[0]) . '-' . date('H:i', $w[1]), array_slice($in, 0, 8))) . (count($in) > 8 ? '; and ' . (count($in) - 8) . ' more' : '') : 'no run in these 7 days';
                $label = $row === 'now' ? $j['title'] : (isset($moved[$id]) ? 'after the plan' : 'after the plan (not moved)');
                $o .= '<div class="tt-lab' . ($row === 'plan' ? ' tt-mwsub' : '') . '" title="' . self::h($j['title']) . '">' . ($row === 'now' ? '<span class="tt-sw tt-c-' . self::catOf($j) . '"></span>' : '') . self::h($label) . '</div>';
                $o .= '<div class="tt-mwtrack" role="img" aria-label="' . self::h($j['title'] . ', ' . ($row === 'now' ? 'now' : 'after the plan') . ': ' . $words) . '">' . $shade;
                foreach ($in as [$s, $e]) $o .= '<span class="tt-bar tt-c-' . self::catOf($j) . ($row === 'now' ? ' tt-est' : ' tt-known') . '" style="left:' . $pct($s) . '%;width:' . max(0.35, $pct($e) - $pct($s)) . '%"></span>';
                $o .= '</div>';
            }
        }
        $o .= '</div></div>';
        if ($away) {
            $mvBy = [];
            foreach ($p['moves'] as $mv) $mvBy[$mv['id']] = $mv;
            $o .= '<p class="tt-muted">Not in these 7 days: ' . self::h(implode('; ', array_map(function ($id) use ($m, $mvBy) {
                $j = $m['byId'][$id];
                return $j['title'] . (isset($mvBy[$id]) ? ', ' . TtPlan::short($mvBy[$id]['old'], $j) . ' now, ' . TtPlan::short($mvBy[$id]['new'], $j) . ' after the plan' : '');
            }, $away))) . '.</p>';
        }
        return $o;
    }

    private function planBlind(array $m): string
    {
        $o = '<h3 class="tt-h">Not seen by Timetable</h3><ul class="tt-later">';
        foreach ($m['context']['appNotes'] ?? [] as $n) $o .= '<li>' . self::h($n) . '</li>';
        $o .= '<li>' . self::h('Sonarr and Radarr refresh every series or movie on their own timer (every 12 or 24 hours, counted from when the app started), which no file states; the nightscan add-on puts that rescan at a set time.') . '</li>';
        $o .= '<li>' . self::h('Jobs inside a container that keeps its schedule in a database, ex. Emby\'s scheduled tasks and Plex tasks outside the maintenance window.') . '</li>';
        return $o . '</ul>';
    }

    /** Jobs that are not on the clock: array start/stop and boot events, and programs with their own timer. */
    public function offClock(): string
    {
        $m = $this->model();
        $ev = array_filter($m['jobs'], fn($j) => in_array($j['schedule']['type'] ?? '', ['event', 'daemon'], true));
        if (!$ev) return '';
        $o = '<h3 class="tt-h">Not on the clock</h3><p class="tt-muted">These run on an event or on their own timer, so they have no place in the timeline. ex. a user script set to "At Startup of Array".</p><ul class="tt-later">';
        foreach ($ev as $j) $o .= '<li><span class="tt-sw tt-c-' . self::catOf($j) . '"></span><strong>' . self::h($j['title']) . '</strong>: ' . self::h($j['schedule']['text']) . ' ' . $this->link($j) . '</li>';
        return $o . '</ul>';
    }
}
