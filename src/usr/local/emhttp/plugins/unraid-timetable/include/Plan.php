<?php
/* Timetable: the Plan tab's suggestions. Pure functions over the job list (Collect.php, prepared by Analyse.php):
 * which jobs to move, where to, in what order, and why. Nothing here reads or writes the server; the user makes each
 * change on the page named next to it.
 *
 * The plan looks a year ahead (a weekly scrub meets a monthly check only in some months). Each move is checked
 * against all other jobs as already moved, and is taken only when no pair of jobs meets that did not meet before
 * and no pair meets more often than before.
 *
 * A plan is never worse than doing nothing. Every move is costed over all meeting kinds (data safety 1000, stopped
 * containers 100, speed 10 per day a year) plus the quiet-hours goal: it is taken only when it adds no more weighted
 * meetings than it removes, and when it adds none it must free quiet hours. When the quiet hours and the meetings
 * pull apart, the meetings win, and the plan says so (conflicts). A final plan that is not strictly better than the
 * schedule now is dropped: "No change suggested". */

require_once __DIR__ . '/Cron.php';
require_once __DIR__ . '/Analyse.php';

final class TtPlan
{
    public const DAYS = 365;
    public const MAX_MOVES = 40;
    /** Moving a job to another day costs as much as 3 speed meetings a year: the same day is easier to remember. */
    private const DAY_CHANGE = 30;
    /** ...and a change of day is taken for risky meetings only when it saves at least two parity meetings a year. */
    private const DAY_CHANGE_RISK = 1500;

    /** Preference presets: quiet hours [from, to), whole hours. "none" ([0, 0], from = to) has no quiet hours: the plan
     *  only spreads the jobs so they do not meet. It is the default, as when a server may be loud is the owner's choice. */
    public const PRESETS = [
        'none' => [0, 0],
        'nights' => [22, 8],
        'days' => [7, 23],
    ];

    /** Impact tiers, the order of the list: data safety and parity first, spin-ups and noise last. */
    public const TIERS = [
        'parity-parity' => 1, 'scrub-parity' => 1, 'pool-pool' => 1, 'scrub-balance' => 1, 'mover-parity' => 1, 'backup-parity' => 1,
        'backup-mover' => 2, 'containers-twice' => 2, 'app-stopped' => 2,
        'overlap-any' => 3, 'mover-mover' => 3, 'pool-mover' => 3, 'pool-backup' => 3, 'trim-parity' => 3,
    ];
    public const TIER_NAMES = [1 => 'Data safety and parity', 2 => 'Containers stopped during work', 3 => 'Speed', 4 => 'Spin-ups and noise'];
    private const WEIGHT = [1 => 1000, 2 => 100, 3 => 10];
    /** Moved last: the job a schedule is built around. */
    private const ANCHOR = ['app' => 0, 'scripts' => 1, 'update' => 2, 'trim' => 3, 'pool' => 4, 'mover' => 5, 'backup' => 6, 'parity' => 7];

    private array $byId = [];
    private array $ent = [];          // entity id => [ids, parsed, guard, base, dur, inc, check, kind, step]
    private array $wins = [];         // entity id => [[s, e], ...]
    private array $before = [];       // pair key => count, the plan's starting point
    private array $dayCache = [];     // day fields => start of each run day
    private int $from;
    private int $fromZ;       // the UTC offset at $from, for counting by local date
    private int $to;
    private int $qf;
    private int $qt;

    /** $quiet: [from hour, to hour]; the quiet hours run from "from" to "to", across midnight when to < from. */
    public function __construct(array $jobs, int $now, array $quiet)
    {
        foreach ($jobs as $j) $this->byId[$j['id']] = $j;
        $this->from = mktime(0, 0, 0, (int)date('n', $now), (int)date('j', $now), (int)date('Y', $now));
        $this->fromZ = (int)date('Z', $this->from);
        $this->to = mktime(0, 0, 0, (int)date('n', $now), (int)date('j', $now) + self::DAYS, (int)date('Y', $now));
        [$this->qf, $this->qt] = [$quiet[0] % 24, $quiet[1] % 24];
        $this->entities();
    }

    /** No quiet hours: from and to are the same hour. */
    public static function noQuiet(array $quiet): bool
    {
        return $quiet[0] % 24 === $quiet[1] % 24;
    }

    /** "none" | "nights" | "days" | "custom" with from/to: the quiet hours, or null when the values are not valid. */
    public static function quietHours(string $pref, $from = null, $to = null): ?array
    {
        if (isset(self::PRESETS[$pref])) return self::PRESETS[$pref];
        if ($pref !== 'custom') return null;
        if (!is_scalar($from) || !is_scalar($to) || !preg_match('/^\d{1,2}$/', (string)$from) || !preg_match('/^\d{1,2}$/', (string)$to)) return null;
        $f = (int)$from; $t = (int)$to;
        if ($f > 23 || $t > 23 || $f === $t) return null;
        return [$f, $t];
    }

    /* ---------- what is planned ---------- */

    private static function noisy(array $j): bool
    {
        return (in_array('array_io', $j['impact'] ?? [], true) || in_array('wakes_disks', $j['impact'] ?? [], true)) && empty($j['light']) && empty($j['threshold']);
    }

    /** Jobs that take part in the plan: drawn cron jobs that are not light, frequent or held back by a threshold. */
    private static function planned(array $j): bool
    {
        $s = $j['schedule'];
        return ($s['type'] ?? '') === 'cron' && !empty($s['parsed']) && empty($s['error']) && empty($j['frequent']) && empty($j['light']) && empty($j['threshold'])
            && $j['category'] !== 'checks' && $j['category'] !== 'sleep';
    }

    private static function movable(array $j): bool
    {
        $p = $j['schedule']['parsed'] ?? null;
        return $p !== null && count($p['hour']) === 1 && count($p['min']) === 1 && $j['category'] !== 'other' && !isset($j['source']['via']) && isset(self::ANCHOR[$j['category']]);
    }

    private function entities(): void
    {
        $checks = []; $incs = [];
        foreach ($this->byId as $id => $j) {
            if (!self::planned($j)) continue;
            if ($j['category'] === 'parity' && !empty($j['conditional'])) { $incs[] = $id; continue; }
            if ($j['category'] === 'parity') $checks[] = $id;
            $this->ent[$id] = ['ids' => [$id], 'parsed' => $j['schedule']['parsed'], 'guard' => $j['schedule']['guard'] ?? null, 'base' => $j['schedule']['every7Base'] ?? null,
                'dur' => max(60, (int)($j['duration']['total'] ?? $j['duration']['sec'] ?? 60)), 'inc' => null, 'step' => self::step($j), 'movable' => self::movable($j),
                'stops' => !empty($j['stops']) || in_array('stops_containers', $j['impact'] ?? [], true)];
        }
        // a check split into parts: the parts run on the days the check needs, not every day; the check and its parts move together
        if ($checks && $incs) {
            $c = $checks[0]; $i = $incs[0];
            $ij = $this->byId[$i];
            $this->ent[$c]['ids'][] = $i;
            // the resume line's own guard (Unraid's every-7th-day one), without the days Collect picked for the checks
            // it saw: a moved check needs its own
            $ig = $ij['schedule']['guard'] ?? null;
            if (($ig['kind'] ?? '') === 'dates') $ig = $ig['inner'] ?? null;
            $this->ent[$c]['inc'] = ['parsed' => $ij['schedule']['parsed'], 'dur' => max(60, (int)($ij['duration']['sec'] ?? 3600)), 'guard' => $ig];
            $this->ent[$c]['movable'] = $this->ent[$c]['movable'] && self::movable($ij);
        }
        foreach ($this->ent as $id => $_) $this->wins[$id] = $this->windowsOf($this->ent[$id]);
        $this->before = $this->allPairs();
    }

    /** Minutes between candidate start times: an app that takes whole hours (Plex, Bazarr) moves by the hour. */
    private static function step(array $j): int
    {
        return in_array($j['where']['kind'] ?? '', ['hour', 'window'], true) ? 60 : 30;
    }

    /** Midnight of each day the day fields (and guard) match, from $back days before the plan's start (a long job that
     *  started then can still be running today). Cached: a candidate changes the time far more often than the days. */
    private function runDays(array $p, ?array $guard, ?int $base, int $back = 2): array
    {
        $q = ['dom' => $p['dom'], 'mon' => $p['mon'], 'dow' => $p['dow'], 'domStar' => $p['domStar'], 'dowStar' => $p['dowStar'], 'hour' => [0 => true], 'min' => [0 => true]];
        $k = serialize([$q, $guard, $base, $back]);
        return $this->dayCache[$k] ??= TtCron::expand($q, $this->from - $back * 86400, $this->to, 5000, $guard, $base);
    }

    /** Every start time of the day, as seconds from midnight (a fixed job can start at 01:00 and 13:00). */
    private static function offsets(array $p): array
    {
        $out = [];
        foreach (array_keys($p['hour']) as $h) foreach (array_keys($p['min']) as $m) $out[] = ($h * 60 + $m) * 60;
        sort($out);
        return array_slice($out, 0, 48);
    }

    /** Run windows, sorted. A start is midnight plus the time of day: on the two days a year the clock changes, a job
     *  between 03:00 and 04:00 is drawn an hour off, which does not change which days two jobs meet. */
    private function windowsOf(array $e): array
    {
        $out = [];
        if ($e['inc'] === null) {
            $days = $this->runDays($e['parsed'], $e['guard'], $e['base'], 2 + (int)ceil($e['dur'] / 86400));
            foreach (self::offsets($e['parsed']) as $off) foreach ($days as $d) $out[] = [$d + $off, $d + $off + $e['dur']];
            usort($out, fn($a, $b) => $a[0] <=> $b[0]);
            return $out;
        }
        // the check runs from its start until the first pause (the end of a part's window, as Collect.php capParity
        // has it: a check started before the window runs into it), then in the parts' windows, on the days the parts
        // are set to run (and their every-7th-day guard allows, counted from this start), until its length is used
        // up; the last part is only as long as what is left
        $off = self::startMin($e['parsed']) * 60;
        $ioff = self::startMin($e['inc']['parsed']) * 60;
        $len = $e['inc']['dur'];
        $ig = $e['inc']['guard'] ?? null;
        $pause = ($ioff + $len) % 86400;
        $back = min(62, 2 + 7 * (int)ceil($e['dur'] / $len));
        $days = $this->runDays($e['parsed'], $e['guard'], $e['base'], $back);
        $parts = $this->runDays($e['inc']['parsed'], null, null, $back);
        $np = count($parts); $j = 0;
        foreach ($days as $d) {
            $t = $d + $off;
            $firstEnd = $t + ((($pause - $off) % 86400 + 86400) % 86400 ?: 86400);
            $take = min($firstEnd - $t, $e['dur']);
            $out[] = [$t, $t + $take];
            $left = $e['dur'] - $take;
            while ($j < $np && $parts[$j] < $d) $j++;
            for ($k = $j; $k < $np && $left > 0 && $parts[$k] < $d + 62 * 86400; $k++) {
                $ps = $parts[$k] + $ioff;
                if ($ps + $len <= $firstEnd) continue;   // that part's window is the first part, or before it
                if (!TtCron::every7Ok($ig, $ps, $t + TtCron::START_DELAY)) continue;
                $s = max($ps, $firstEnd);
                $take = min($ps + $len - $s, $left);
                $out[] = [$s, $s + $take];
                $left -= $take;
            }
        }
        usort($out, fn($a, $b) => $a[0] <=> $b[0]);
        return $out;
    }

    /** The rule for two planned jobs, or null when they may run together: the Findings' rules (TtAnalyse::pairRule),
     *  which let two library walks of apps run together (the media disks spin up once for both). */
    private function rule(string $a, string $b): ?string
    {
        $ja = $this->byId[$a]; $jb = $this->byId[$b];
        $r = TtAnalyse::pairRule($ja, $jb);
        return $r !== null && isset(self::TIERS[$r]) ? $r : null;
    }

    private static function key(string $rule, string $a, string $b): string
    {
        return strcmp($a, $b) <= 0 ? "$rule|$a|$b" : "$rule|$b|$a";
    }

    /** Pairs of one entity with every other, for the given windows: key => count of days they meet. */
    private function pairsOf(string $id, array $win): array
    {
        $out = [];
        foreach ($this->ent as $o => $_) {
            if ($o === $id) continue;
            $rule = $this->rule($id, $o);
            if ($rule === null) continue;
            $n = $this->meet($win, $this->wins[$o]);
            if ($n) $out[self::key($rule, $id, $o)] = $n;
        }
        return $out;
    }

    private function allPairs(): array
    {
        $out = [];
        foreach ($this->ent as $id => $_) foreach ($this->pairsOf($id, $this->wins[$id]) as $k => $n) $out[$k] = $n;
        return $out;
    }

    /** On how many days a window of $a overlaps a window of $b (both sorted by start); the day is the one the overlap
     *  starts on, so the count is the same from either side. */
    private function meet(array $a, array $b): int
    {
        $days = []; $j = 0; $nb = count($b);
        foreach ($a as [$s, $e]) {
            while ($j < $nb && $b[$j][1] <= $s) $j++;
            for ($k = $j; $k < $nb && $b[$k][0] < $e; $k++) {
                if ($b[$k][1] <= $s) continue;
                // the 12 months from today: runs from the two days before are kept only for jobs that run past midnight
                // by the local date: on a clock-change day the elapsed hours and the calendar differ by one hour
                $t = max($s, $b[$k][0]);
                $d = intdiv($t + (int)date('Z', $t) - $this->from - $this->fromZ + 100 * 86400, 86400) - 100;
                if ($d >= 0 && $d < self::DAYS) $days[$d] = true;
            }
        }
        return count($days);
    }

    /** Meetings weighted by tier (a parity meeting counts 100 speed meetings), up to tier $upTo. */
    private static function score(array $pairs, int $upTo = 3): int
    {
        $s = 0;
        foreach ($pairs as $k => $n) {
            $t = self::TIERS[explode('|', $k)[0]];
            if ($t <= $upTo) $s += self::WEIGHT[$t] * $n;
        }
        return $s;
    }

    private ?array $quietWins = null;

    /** Seconds of the windows inside the quiet hours (both lists sorted; the quiet hours computed once). */
    private function quietSec(array $win): int
    {
        if ($this->qf === $this->qt || !$win) return 0;
        if ($this->quietWins === null) {
            $this->quietWins = [];
            for ($d = $this->from - 2 * 86400; $d < $this->to + 2 * 86400; ) {
                $y = (int)date('Y', $d); $m = (int)date('n', $d); $dd = (int)date('j', $d);
                $this->quietWins[] = [mktime($this->qf, 0, 0, $m, $dd, $y), mktime($this->qt, 0, 0, $m, $dd + ($this->qt < $this->qf ? 1 : 0), $y)];
                $d = mktime(0, 0, 0, $m, $dd + 1, $y);
            }
        }
        $q = $this->quietWins; $nq = count($q);
        $sum = 0; $j = 0;
        foreach ($win as [$s, $e]) {
            while ($j < $nq && $q[$j][1] <= $s) $j++;
            for ($k = $j; $k < $nq && $q[$k][0] < $e; $k++) $sum += max(0, min($e, $q[$k][1]) - max($s, $q[$k][0]));
        }
        return $sum;
    }

    /** The work window, as minutes from midnight: [start, length]. */
    public function work(): array
    {
        // no quiet hours: the whole day may be loud
        if (self::noQuiet([$this->qf, $this->qt])) return [0, 1440];
        return [$this->qt * 60, (($this->qf - $this->qt + 24) % 24) * 60];
    }

    /* ---------- candidates ---------- */

    private static function withTime(array $p, int $min): array
    {
        $p['hour'] = [intdiv($min, 60) % 24 => true];
        $p['min'] = [$min % 60 => true];
        return $p;
    }

    private static function startMin(array $p): int
    {
        return array_key_first($p['hour']) * 60 + array_key_first($p['min']);
    }

    /** Start times to try, best first: inside the work window for a job that is heard, near its own time otherwise. */
    private function times(array $e, bool $noisy): array
    {
        $step = $e['step'];
        $cur = self::startMin($e['inc'] !== null ? $e['inc']['parsed'] : $e['parsed']);
        if (!$noisy || self::noQuiet([$this->qf, $this->qt])) {
            // a job that is not heard keeps close to its own time (within 3 hours): ex. a backup that stops containers
            // at night stays at night. With no quiet hours a heard job has no better hours either: it tries the times
            // nearest its own first, all day long
            $t = array_values(array_filter(range(0, 1440 - $step, $step), fn($x) => $noisy || self::circ($x, $cur) <= 180));
            usort($t, fn($a, $b) => self::circ($a, $cur) <=> self::circ($b, $cur) ?: $a <=> $b);
            return $t;
        }
        [$ws, $wl] = $this->work();
        $len = $e['inc'] !== null ? min($e['inc']['dur'], $wl * 60) : $e['dur'];
        $last = max(0, $wl - (int)ceil($len / 60));
        $t = [];
        for ($o = 0; $o <= $last; $o += $step) $t[] = ($ws + $o) % 1440;
        if (!$t) $t = [$ws];
        // a long job starts as the window opens; a short one goes a third of the way in (ex. 13:00 for 08:00-22:00)
        if ($len < $wl * 30) {
            $anchor = $ws + (int)(round($wl * 0.35 / 60) * 60);
            usort($t, fn($a, $b) => self::circ($a, $anchor) <=> self::circ($b, $anchor) ?: $a <=> $b);
        }
        return $t;
    }

    private static function circ(int $a, int $b): int
    {
        $d = abs($a - $b) % 1440;
        return min($d, 1440 - $d);
    }

    /** Other day sets for a weekly or monthly job, nearest first; [] for a daily one. */
    private static function otherDays(array $p): array
    {
        $out = [];
        if ($p['domStar'] && !$p['dowStar'] && count($p['dow']) === 1) {
            $d0 = array_key_first($p['dow']);
            foreach ([1, -1, 2, -2, 3, -3] as $k) { $q = $p; $q['dow'] = [($d0 + $k + 7) % 7 => true]; $out[] = $q; }
        } elseif (!$p['domStar'] && $p['dowStar'] && count($p['dom']) === 1) {
            $d0 = array_key_first($p['dom']);
            foreach ([1, -1, 2, -2, 3, -3, 5, -5, 7, -7, 10, -10] as $k) {
                if ($d0 + $k < 1 || $d0 + $k > 28) continue;
                $q = $p; $q['dom'] = [$d0 + $k => true]; $out[] = $q;
            }
        }
        return $out;
    }

    /** A candidate entity: the same job at another time (and maybe other days). For a check split into parts, the
     *  check starts when its parts do, and a part lasts at most the work window. */
    private function candidate(array $e, int $min, ?array $days = null, bool $noisy = false): array
    {
        $c = $e;
        $base = $days ?? $e['parsed'];
        $c['parsed'] = self::withTime($base, $min);
        if ($e['inc'] !== null) {
            $c['inc']['parsed'] = self::withTime($e['inc']['parsed'], $min);
            if ($noisy) $c['inc']['dur'] = min($e['inc']['dur'], $this->work()[1] * 60);
        }
        return $c;
    }

    /** A candidate may not make two jobs meet that did not meet before the plan, and two jobs whose meeting puts data
     *  or containers at risk (tiers 1 and 2) may not meet on more days than before the plan. Meetings that only cost
     *  speed (tier 3) may shift: ex. a check moved into the night meets the nightly library scans on more days,
     *  which the move's "Still meets" line states. */
    private function allowed(array $pairs, array $cur, bool $free = false): bool
    {
        // the weighted cost of all meeting kinds of this job may not rise; $free only lets the plan measure what a
        // quiet-hours move would cost, to tell the user which goal won
        if (!$free && self::score($pairs) > self::score($cur)) return false;
        foreach ($pairs as $k => $n) {
            if (!isset($this->before[$k])) return false;
            if (self::TIERS[explode('|', $k)[0]] <= 2 && $n > $this->before[$k]) return false;
        }
        return true;
    }

    /** The best candidate for an entity, by $better; null when none is allowed and better than now. Candidates are
     *  compared by their meetings that put data or containers at risk first (tiers 1 and 2), then by the speed
     *  meetings plus a cost for a change of day, then by the time left in the quiet hours, then by the order tried. */
    private function search(string $id, bool $noisy, callable $better, bool $free = false): ?array
    {
        $e = $this->ent[$id];
        $cur = $this->pairsOf($id, $this->wins[$id]);
        $best = null;
        $daySets = array_merge([null], self::otherDays($e['parsed']));
        foreach ($daySets as $di => $days) {
            foreach ($this->times($e, $noisy) as $min) {
                $c = $this->candidate($e, $min, $days, $noisy);
                if ($c['parsed'] == $e['parsed'] && ($c['inc'] ?? null) == ($e['inc'] ?? null)) continue;
                $w = $this->windowsOf($c);
                $pairs = $this->pairsOf($id, $w);
                if (!$this->allowed($pairs, $cur, $free)) continue;
                $s12 = self::score($pairs, 2);
                $r = ['ent' => $c, 'win' => $w, 'pairs' => $pairs, 'score' => self::score($pairs), 'rank' => [$s12 + ($days !== null ? self::DAY_CHANGE_RISK : 0), self::score($pairs) - $s12 + ($days !== null ? self::DAY_CHANGE : 0), $this->quietSec($w)]];
                $r['quiet'] = $r['rank'][2];
                if (!$better($r)) continue;
                if ($best === null || $r['rank'] < $best['rank']) $best = $r;
            }
            // other days only when every time on the job's own days meets a job in a way that puts data or containers at risk
            if ($di === 0 && $best !== null && $best['rank'][0] === 0) break;
        }
        return $best;
    }

    /* ---------- the plan ---------- */

    /** The plan: moves (in order), what stays and why, what still meets after the plan, before and after counts. */
    public function plan(): array
    {
        $moves = [];
        $conflicts = [];
        $orig = $this->ent;
        $origWins = $this->wins;
        $beforeQuiet = $this->quietTotal();
        // 1. jobs that are heard (they read or write the array disks) out of the quiet hours, the job a schedule is built around first
        //    (with no quiet hours there is nothing to move out of, and this step is skipped)
        $ids = self::noQuiet([$this->qf, $this->qt]) ? [] : array_keys(array_filter($this->ent, fn($e) => $e['movable'] && self::noisy($this->byId[$e['ids'][0]])));
        usort($ids, fn($a, $b) => self::ANCHOR[$this->byId[$b]['category']] <=> self::ANCHOR[$this->byId[$a]['category']] ?: strcmp($a, $b));
        foreach ($ids as $id) {
            $q0 = $this->quietSec($this->wins[$id]);
            if ($q0 === 0) continue;
            $cur = $this->pairsOf($id, $this->wins[$id]);
            $r = $this->search($id, true, fn($r) => $r['quiet'] < $q0);
            if ($r === null) {
                // is the quiet goal what stopped it? then the meetings won: say what the move would have cost
                $f = $this->search($id, true, fn($r) => $r['quiet'] < $q0, true);
                if ($f !== null) $conflicts[] = ['id' => $id, 'quietNow' => $q0, 'quietIf' => $f['quiet'], 'cost' => self::score($f['pairs']) - self::score($cur), 'to' => $f['ent'],
                    'adds' => array_filter($f['pairs'], fn($n, $k) => $n > ($cur[$k] ?? 0), ARRAY_FILTER_USE_BOTH), 'was' => $cur];
                continue;
            }
            $moves[] = $this->apply($id, $r, $cur, 4, ['quietFrom' => $q0, 'quietTo' => $r['quiet']]);
        }
        // 2. pairs that still meet, by tier: move the job of the pair that is easier to move
        for ($guard = 0; $guard < self::MAX_MOVES; $guard++) {
            $open = $this->allPairs();
            uksort($open, fn($a, $b) => self::TIERS[explode('|', $a)[0]] <=> self::TIERS[explode('|', $b)[0]] ?: $open[$b] <=> $open[$a] ?: strcmp($a, $b));
            $done = false;
            foreach ($open as $k => $n) {
                [$rule, $a, $b] = explode('|', $k);
                $cands = array_values(array_filter([$a, $b], fn($x) => $this->ent[$x]['movable']));
                usort($cands, fn($x, $y) => self::ANCHOR[$this->byId[$x]['category']] <=> self::ANCHOR[$this->byId[$y]['category']]);
                foreach ($cands as $id) {
                    $noisy = self::noisy($this->byId[$id]);
                    $cur = $this->pairsOf($id, $this->wins[$id]);
                    $q0 = $this->quietSec($this->wins[$id]);
                    $r = $this->search($id, $noisy, fn($r) => ($r['pairs'][$k] ?? 0) === 0 && $r['score'] < self::score($cur) && (!$noisy || $r['quiet'] <= $q0));
                    if ($r === null) continue;
                    $moves[] = $this->apply($id, $r, $cur, self::TIERS[$rule], ['for' => $k]);
                    $done = true;
                    break 2;
                }
            }
            if (!$done) break;
        }
        $after = $this->allPairs();
        // the last guard: the whole plan must beat the schedule now (fewer weighted meetings, or as many and more
        // quiet hours); otherwise nothing is suggested
        $sb = self::score($this->before); $sa = self::score($after);
        $afterQuiet = $this->quietTotal();
        $noChange = null;
        if ($moves && ($sa > $sb || ($sa === $sb && $afterQuiet >= $beforeQuiet))) {
            $noChange = ['before' => $sb, 'after' => $sa];
            $moves = []; $this->ent = $orig; $this->wins = $origWins; $after = $this->before; $afterQuiet = $beforeQuiet;
        }
        // a move is credited only with pairs that still meet less often once every move is made
        $list = $this->order(self::merge($moves, $orig), $origWins);
        if (!$list && $noChange === null && $moves) { $noChange = ['before' => $sb, 'after' => $sb]; }
        foreach ($list as &$mv) $mv['freed'] = array_values(array_filter($mv['freed'], fn($k) => ($after[$k] ?? 0) < ($this->before[$k] ?? 0)));
        unset($mv);
        return [
            'moves' => $list,
            'before' => $this->before, 'after' => $after,
            'beforeQuiet' => $beforeQuiet, 'afterQuiet' => $afterQuiet,
            'conflicts' => $conflicts, 'noChange' => $noChange, 'cost' => ['before' => $sb, 'after' => self::score($after)],
            'kept' => $this->kept(), 'residual' => $this->residual($after),
            'origWins' => $origWins, 'wins' => $this->wins, 'ents' => $this->ent, 'origEnts' => $orig,
            'quiet' => [$this->qf, $this->qt], 'work' => $this->work(), 'others' => count($this->ent) - 1,
        ];
    }

    private function quietTotal(): int
    {
        $s = 0;
        foreach ($this->ent as $id => $e) if (self::noisy($this->byId[$id])) $s += $this->quietSec($this->wins[$id]);
        return $s;
    }

    private function apply(string $id, array $r, array $cur, int $tier, array $extra): array
    {
        $old = $this->ent[$id];
        $this->ent[$id] = $r['ent'];
        $this->wins[$id] = $r['win'];
        $freed = array_keys(array_filter($cur, fn($n, $k) => ($r['pairs'][$k] ?? 0) < $n, ARRAY_FILTER_USE_BOTH));
        foreach ($freed as $k) if (($r['pairs'][$k] ?? 0) === 0) $tier = min($tier, self::TIERS[explode('|', $k)[0]]);
        return ['id' => $id, 'tier' => $tier, 'old' => $old, 'new' => $r['ent'], 'freed' => $freed, 'pairsAfter' => $r['pairs']] + $extra;
    }

    /** One entry per job, in the order of its first move, with its final time; the tier is the highest it helped. */
    private static function merge(array $moves, array $orig): array
    {
        $out = [];
        foreach ($moves as $m) {
            if (!isset($out[$m['id']])) { $out[$m['id']] = $m; $out[$m['id']]['old'] = $orig[$m['id']]; continue; }
            $o = &$out[$m['id']];
            $o['new'] = $m['new'];
            $o['tier'] = min($o['tier'], $m['tier']);
            $o['freed'] = array_values(array_unique(array_merge($o['freed'], $m['freed'])));
            $o['pairsAfter'] = $m['pairsAfter'];
            if (isset($m['quietTo'])) { $o['quietTo'] = $m['quietTo']; $o['quietFrom'] ??= $m['quietFrom']; }
            unset($o);
        }
        // a pair freed by one move and met again by a later one is not freed
        foreach ($out as &$o) $o['freed'] = array_values(array_filter($o['freed'], fn($k) => empty($o['pairsAfter'][$k])));
        unset($o);
        $list = array_values(array_filter($out, fn($m) => $m['old']['parsed'] != $m['new']['parsed'] || $m['old']['inc'] != $m['new']['inc']));
        usort($list, fn($a, $b) => $a['tier'] <=> $b['tier']);
        return $list;
    }

    /** The order the moves are listed in, which is the order they are made in: the most important first (by tier), but
     *  each only where the moves above it, made without the ones below, leave no pair of jobs meeting that does not
     *  meet now and no meeting that puts data or containers at risk on more days than now. The search made the moves
     *  one after another, and a move can take a time another move freed first. A move that no order makes safe alone
     *  gets 'with': the moves below it, to make at the same time. */
    private function order(array $list, array $origWins): array
    {
        if (count($list) < 2) return $list;
        $final = $this->wins;
        $safe = function (array $made) use ($final, $origWins): bool {
            $this->wins = $origWins;
            foreach ($made as $id) $this->wins[$id] = $final[$id];
            foreach ($this->allPairs() as $k => $n) {
                if (!isset($this->before[$k])) return false;
                if (self::TIERS[explode('|', $k)[0]] <= 2 && $n > $this->before[$k]) return false;
            }
            return true;
        };
        $out = []; $made = [];
        while ($list) {
            $pick = null;
            foreach ($list as $i => $mv) if ($safe([...$made, $mv['id']])) { $pick = $i; break; }
            if ($pick === null) {
                $pick = array_key_first($list);
                $list[$pick]['with'] = array_values(array_filter(array_map(fn($m) => $m['id'], $list), fn($id) => $id !== $list[$pick]['id']));
            }
            $out[] = $list[$pick];
            $made[] = $list[$pick]['id'];
            unset($list[$pick]);
            if (isset($out[count($out) - 1]['with'])) { foreach ($list as $mv) $out[] = $mv; break; }
        }
        $this->wins = $final;
        return $out;
    }

    /** Heavy jobs that stay where they are, with the reason. */
    private function kept(): array
    {
        $out = [];
        foreach ($this->byId as $id => $j) {
            if (($j['schedule']['type'] ?? '') !== 'cron' || empty($j['schedule']['parsed'])) continue;
            if (!empty($j['threshold'])) { $out[] = ['id' => $id, 'why' => 'threshold']; continue; }
            if (!isset($this->ent[$id]) || !TtAnalyse::heavy($j)) continue;
            if (!self::noisy($j) && $j['category'] !== 'app') { $out[] = ['id' => $id, 'why' => 'quiet']; continue; }
            if (!$this->ent[$id]['movable']) { $out[] = ['id' => $id, 'why' => 'fixed']; continue; }
        }
        return $out;
    }

    /** Pairs that still meet, and heard jobs still in the quiet hours. */
    private function residual(array $after): array
    {
        $out = [];
        foreach ($after as $k => $n) $out[] = ['key' => $k, 'tier' => self::TIERS[explode('|', $k)[0]], 'count' => $n];
        foreach ($this->ent as $id => $e) {
            if (!self::noisy($this->byId[$id])) continue;
            $q = $this->quietSec($this->wins[$id]);
            if ($q > 0) $out[] = ['key' => "quiet|$id", 'tier' => 4, 'count' => $q, 'movable' => $e['movable']];
        }
        usort($out, fn($a, $b) => $a['tier'] <=> $b['tier']);
        return $out;
    }

    /* ---------- words ---------- */

    /** The time and days of an entity in words, ex. "Wednesdays at 13:00" or "08:00-22:00 parts". */
    public static function when(array $e, array $job): string
    {
        $p = $e['parsed'];
        $d = TtCron::describe($p, $e['guard'] ?? null);
        if ($e['inc'] !== null) {
            $s = self::startMin($e['inc']['parsed']);
            $en = ($s + intdiv($e['inc']['dur'], 60)) % 1440;
            return $d . sprintf(', then in parts %02d:%02d-%02d:%02d each day until done', intdiv($s, 60), $s % 60, intdiv($en, 60), $en % 60);
        }
        if (($job['where']['kind'] ?? '') === 'window') {
            $s = self::startMin($p); $en = ($s + intdiv($e['dur'], 60)) % 1440;
            return sprintf('every day %02d:00-%02d:00', intdiv($s, 60), intdiv($en, 60));
        }
        return $d;
    }

    /** "Wed 03:00": the short form used in a move's title. */
    public static function short(array $e, array $job): string
    {
        $p = $e['parsed'];
        $t = $e['inc'] !== null ? $e['inc']['parsed'] : $p;
        $s = self::startMin($t);
        $time = sprintf('%02d:%02d', intdiv($s, 60), $s % 60);
        if ($e['inc'] !== null) {
            $en = ($s + intdiv($e['inc']['dur'], 60)) % 1440;
            $time .= sprintf('-%02d:%02d', intdiv($en, 60), $en % 60);
        } elseif (($job['where']['kind'] ?? '') === 'window') {
            $en = ($s + intdiv($e['dur'], 60)) % 1440;
            $time .= sprintf('-%02d:00', intdiv($en, 60));
        }
        $dn = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
        if ($p['domStar'] && !$p['dowStar']) return implode(', ', array_map(fn($d) => $dn[$d], array_keys($p['dow']))) . " $time";
        if (!$p['domStar'] && $p['dowStar']) return 'day ' . implode(', ', array_keys($p['dom'])) . " $time";
        if (!$p['domStar']) return 'day ' . implode(', ', array_keys($p['dom'])) . ' / ' . implode(', ', array_map(fn($d) => $dn[$d], array_keys($p['dow']))) . " $time";
        return "daily $time";
    }

    /** Where the setting is changed: [page, field]. */
    public static function where(array $j, bool $daysChanged = false): array
    {
        if (!empty($j['where'])) return [$j['where']['page'], $j['where']['field']];
        $days = $daysChanged ? 'Day of the week / Day of the month, and ' : '';
        switch ($j['category']) {
            case 'parity':
                if ($j['owner'] === 'Parity Check Tuning') return ['Settings > Scheduler > Parity Check Tuning', 'Increment resume time and Increment pause time'];
                if (!empty($j['conditional'])) return ['Settings > Scheduler > Parity Check', 'Time of the day and Accumulation duration (Cumulative parity check)'];
                return ['Settings > Scheduler > Parity Check', $days . 'Time of the day'];
            case 'mover':
                if ($j['owner'] === 'Mover Tuning') return ['Settings > Scheduler > Mover Tuning', 'Mover Tuning schedule'];
                return ['Settings > Scheduler > Mover Settings', 'Mover schedule: ' . $days . 'Time of the day'];
            case 'pool':
                return ['Main > ' . ($j['pool'] ?? 'the pool') . ' (click its name)', ($j['poolOp'] ?? 'scrub') === 'balance' ? 'Balance schedule: ' . $days . 'Time of the day' : 'Scrub schedule: ' . $days . 'Time of the day'];
            case 'trim':
                return ['Settings > Scheduler > TRIM Settings', $days . 'Time of the day'];
            // plugin pages with Menu="Utilities" sit under Settings > User Utilities (dynamix Utilities.page); titles and
            // labels read from the installed plugins (appdata.backup AB.Settings.page + pages/content/settings.php,
            // ca.update.applications dockerUpdateApps.page / AutoUpdate.page, user.scripts Userscripts.page), 2026-12
            case 'backup':
                return ['Settings > User Utilities > Backup/Restore Appdata, tab Settings', 'Scheduled Backup Frequency, and its time'];
            case 'update':
                if (($j['title'] ?? '') === 'Docker auto update') return ['Settings > User Utilities > Auto Update Applications, tab Docker Auto Update Settings', 'Update Check Frequency, and its time'];
                return ['Settings > User Utilities > Auto Update Applications, tab Plugin Auto Update Settings', 'the update schedule (frequency and time)'];
            case 'scripts':
                return ['Settings > User Utilities > User Scripts', 'the script\'s schedule: Custom, with the cron line shown'];
        }
        return ['the page where the job is set up', 'its time'];
    }
}
