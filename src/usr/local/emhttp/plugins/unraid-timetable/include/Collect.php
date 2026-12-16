<?php
/* Timetable: collects every scheduled job on the server, read-only. Nothing here writes a file, runs a job or
 * changes a setting; it reads crontabs, plugin settings and logs, and returns plain arrays.
 *
 * Where each fact comes from (Unraid webGUI source, master 2026-11):
 *  - sbin/update_cron:6-16 joins /boot/config/plugins/dynamix/*.cron and the *.cron of each installed plugin
 *    (/var/log/plugins/*.plg) into the crontab /etc/cron.d/root; include/Wrappers.php parse_cron_cfg() writes them.
 *  - include/update.parity.php:65-78 writes parity-check.cron (with the shell tests for "last day" and "week N",
 *    and the pause/resume lines for a cumulative check); include/update.trim.php:22 writes ssd-trim.cron;
 *    scripts/notify:187-198 writes status-check, unraid-check, plugin-check, monitor, docker-update, language-check.
 *  - emhttpd writes mover.cron from share.cfg shareMoverSchedule (the "# Generated mover schedule:" text is in the
 *    emhttpd binary; MoverSettings.page:30-36 reads the same key).
 *  - The per-user crontab /var/spool/cron/crontabs/root holds the stock run-parts lines (hourly, daily, weekly,
 *    monthly); the stubs in /etc/cron.<period>/ run at those times.
 *  - /boot/config/parity-checks.log: date|duration (s)|speed|status|errors|action|size (scripts/parity_history).
 *  - sbin/mover:501 and :585 print "mover: started" and "mover: finished"; the cron line sends them to syslog
 *    with the tag "move".
 *  - The containers that exist come from Docker's own list, GET /containers/json?all=1 on /var/run/docker.sock (the
 *    call the Docker tab makes, dynamix.docker.manager include/DockerClient.php), and Unraid's autostart list
 *    /var/lib/docker/unraid-autostart. That GET is the only read that is not a file; it changes nothing.
 * Third-party plugins (their own repositories): see the per-plugin functions below. */

require_once __DIR__ . '/Cron.php';
require_once __DIR__ . '/Analyse.php';   // TtAnalyse::stopsText, the same words in the list and the findings

final class TtCollect
{
    /** Test runs point this at a directory of example data laid out like the server. */
    private string $root;
    private int $now;
    private array $jobs = [];
    private array $notes = [];
    private array $flashLines = [];   // normalised cron text => [file, line, plugin]
    private array $flashCount = [];   // .cron file on the flash drive => its schedule lines
    private ?array $syslog = null;
    private array $live = [];
    private string $curFile = 'crontab';         // normalised lines of the live crontabs
    private string $curExpr = '';
    private array $staleLive = [];
    private array $poolGone = [];                // scrub and balance lines for a pool or disk this server no longer has               // lines of /etc/cron.d/root that no .cron file on the flash drive has

    public function __construct(string $root = '', ?int $now = null)
    {
        $this->root = rtrim($root, '/');
        $this->now = $now ?? time();
    }

    private function p(string $path): string
    {
        return $this->root . $path;
    }

    /** Largest settings or crontab file read whole; a bigger one is skipped with a note. Logs are read from their end. */
    public const MAX_FILE = 1 << 20;
    public const MAX_LOG = 2 << 20;

    private function read(string $path, bool $log = false): ?string
    {
        return $this->readFile($this->p($path), $path, $log);
    }

    /** A file's text, bounded: a log gives its last MAX_LOG bytes, any other file over MAX_FILE gives null and a note,
     *  so a huge or runaway file written by another plugin cannot use up the page's memory. */
    private function readFile(string $f, string $shown, bool $log = false): ?string
    {
        if (!is_file($f) || !is_readable($f)) return null;
        $size = (int)@filesize($f);
        $max = $log ? self::MAX_LOG : self::MAX_FILE;
        if ($size <= $max) { $t = @file_get_contents($f); return $t === false ? null : $t; }
        if (!$log) { $this->notes[] = "Skipped $shown: " . round($size / 1048576, 1) . ' MB is more than a schedule or settings file should be.'; return null; }
        $t = @file_get_contents($f, false, null, $size - $max, $max);
        if ($t === false) return null;
        $nl = strpos($t, "\n");   // drop the cut first line
        return $nl === false ? '' : substr($t, $nl + 1);
    }

    /** Text from another plugin's or a user's file, made safe to keep: control characters out, one line, capped.
     *  Escaping for HTML is done where it is printed (Render.php h()). */
    public static function clean($v, int $max = 300): string
    {
        if (!is_string($v) && !is_int($v) && !is_float($v)) return '';
        $v = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)$v) ?? preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string)$v);
        if (!mb_check_encoding($v, 'UTF-8')) $v = mb_convert_encoding($v, 'UTF-8', 'UTF-8');
        $v = trim(preg_replace('/ {2,}/', ' ', $v));
        return mb_strlen($v) > $max ? mb_substr($v, 0, $max - 3) . '...' : $v;
    }

    /** INI as Unraid writes it (key="value", optional [sections]); null when missing. */
    private function ini(string $path, bool $sections = false): ?array
    {
        $t = $this->read($path);
        if ($t === null) return null;
        $r = @parse_ini_string($t, $sections, INI_SCANNER_RAW);
        if ($r === false) { $this->notes[] = "Could not read $path (not valid INI)."; return null; }
        return $r;
    }

    private function json(string $path): ?array
    {
        $t = $this->read($path);
        if ($t === null) return null;
        $r = json_decode($t, true);
        if (!is_array($r)) { $this->notes[] = "Could not read $path (not valid JSON)."; return null; }
        return $r;
    }

    private function installed(string $plugin): bool
    {
        return is_file($this->p("/var/log/plugins/$plugin.plg")) || is_link($this->p("/var/log/plugins/$plugin.plg"));
    }

    /** Everything: jobs, server context and notes. */
    public function collect(): array
    {
        $this->indexFlashCron();
        $this->cronTables();
        $this->userScriptEvents();
        $this->daemons();
        $this->parityWithoutParity();
        $ctx = $this->context();
        $this->durations($ctx);
        $ctx['unloaded'] = $this->unloaded($this->live);
        $ctx['staleLive'] = $this->staleLive;
        $ctx['poolGone'] = $this->poolGone;
        $ctx['duplicates'] = $this->duplicates();
        $ctx['moverTuning'] = $this->moverTuning();
        $this->apps();
        $ctx['appNotes'] = $this->appNotes;
        return ['jobs' => array_values($this->jobs), 'context' => $ctx, 'notes' => $this->notes];
    }

    /* ---------- storage: which pools and array disks a path lives on ---------- */

    private ?array $shareCfg = null;
    private ?array $poolNames = null;
    private bool $poolsRead = false;
    private array $appNotes = [];

    /** Share settings as emhttpd keeps them (/var/local/emhttp/shares.ini: useCache, cachePool, cachePool2, include),
     *  else the share's file on the flash drive (/boot/config/shares/<name>.cfg: shareUseCache, ...). ShareEdit.page:
     *  useCache no = array only, only = the primary pool only, yes/prefer = the pool plus the secondary storage
     *  (cachePool2, or the array when it is empty). */
    private function share(string $name): ?array
    {
        if ($this->shareCfg === null) {
            $this->shareCfg = [];
            // emhttpd writes the sections quoted (["appdata"]), and INI_SCANNER_RAW keeps the quotes (as in slots())
            foreach ($this->ini('/var/local/emhttp/shares.ini', true) ?? [] as $n => $s) {
                if (is_array($s)) $this->shareCfg[trim((string)$n, '"')] = ['useCache' => (string)($s['useCache'] ?? ''), 'pool' => (string)($s['cachePool'] ?? ''), 'pool2' => (string)($s['cachePool2'] ?? ''), 'include' => (string)($s['include'] ?? '')];
            }
        }
        if (isset($this->shareCfg[$name])) return $this->shareCfg[$name];
        if (!preg_match('/^[^\/\x00]{1,80}$/', $name) || $name === '.' || $name === '..') return null;
        $c = $this->ini("/boot/config/shares/$name.cfg");
        if ($c === null) return null;
        return $this->shareCfg[$name] = ['useCache' => (string)($c['shareUseCache'] ?? 'no'), 'pool' => (string)($c['shareCachePool'] ?? ''), 'pool2' => (string)($c['shareCachePool2'] ?? ''), 'include' => (string)($c['shareInclude'] ?? '')];
    }

    /** Pool names from /boot/config/pools/*.cfg (Unraid 6.9 and later); [] when the folder is there with no pool in it
     *  (the last pool was removed), null when that folder is not there. */
    private function pools(): ?array
    {
        if (!$this->poolsRead) {
            $this->poolsRead = true;
            $f = glob($this->p('/boot/config/pools/*.cfg'));
            if ($f) $this->poolNames = array_map(fn($x) => basename($x, '.cfg'), $f);
            elseif ($f === [] && is_dir($this->p('/boot/config/pools'))) $this->poolNames = [];
        }
        return $this->poolNames;
    }

    /** Where a path's data lives: ['pools' => names, 'array' => bool, 'disks' => [diskN] (empty: any array disk),
     *  'other' => bool (a remote or Unassigned Devices mount, the flash drive)], or null when it cannot be told. */
    public function storageOf(string $path): ?array
    {
        $path = '/' . trim(preg_replace('#/+#', '/', $path), '/');
        $s = ['pools' => [], 'array' => false, 'disks' => [], 'other' => false];
        if (!preg_match('#^/mnt/([^/]+)(?:/([^/]+))?#', $path, $m)) { $s['other'] = true; return $s; }
        $top = $m[1];
        if (in_array($top, ['remotes', 'disks', 'addons', 'rootshare'], true)) { $s['other'] = true; return $s; }
        if (preg_match('/^disk\d+$/', $top)) { $s['array'] = true; $s['disks'] = [$top]; return $s; }
        if ($top === 'user' || $top === 'user0') {
            if (!isset($m[2])) return null;
            $sh = $this->share($m[2]);
            if ($sh === null) return null;
            $uc = $sh['useCache'];
            if ($top === 'user0') $uc = 'no';   // user0 is the array part of a share only
            // a mode Unraid does not write (empty, or a later version's new word): not known, rather than a guess
            if (!in_array($uc, ['no', 'yes', 'only', 'prefer'], true)) return null;
            if ($uc !== 'no' && $sh['pool'] !== '') $s['pools'][] = $sh['pool'];
            if (in_array($uc, ['yes', 'prefer'], true) && $sh['pool2'] !== '') $s['pools'][] = $sh['pool2'];
            if ($uc === 'no' || (in_array($uc, ['yes', 'prefer'], true) && $sh['pool2'] === '')) {
                $s['array'] = true;
                $s['disks'] = array_values(array_filter(array_map('trim', explode(',', $sh['include'])), fn($d) => (bool)preg_match('/^disk\d+$/', $d)));
            }
            if ($uc === 'only' && $sh['pool'] === '') return null;
            return $s;
        }
        $pools = $this->pools();
        if ($pools !== null && !in_array($top, $pools, true)) return ['pools' => [], 'array' => false, 'disks' => [], 'other' => false, 'missing' => true];
        $s['pools'][] = $top;
        return $s;
    }

    /** The same path on a pool, when the file or folder is there, so it can be read without going through the user
     *  share (which can wake an array disk). null: the path is not on a pool, or not there. */
    private function onPool(string $path): ?string
    {
        $path = '/' . trim(preg_replace('#/+#', '/', $path), '/');
        if (str_contains($path, '/../') || str_ends_with($path, '/..')) return null;
        if (preg_match('#^/mnt/(user)/([^/]+)(/.*)?$#', $path, $m)) {
            $sh = $this->share($m[2]);
            if ($sh === null || $sh['useCache'] === 'no') return null;
            foreach (array_filter([$sh['pool'], $sh['pool2']]) as $pool) {
                $cand = "/mnt/$pool/$m[2]" . ($m[3] ?? '');
                if (file_exists($this->p($cand))) return $cand;
            }
            return null;
        }
        if (preg_match('#^/mnt/([^/]+)/#', $path, $m) && !preg_match('/^(disk\d+|user0?|remotes|disks|addons|rootshare)$/', $m[1])) {
            return file_exists($this->p($path)) ? $path : null;
        }
        return null;
    }

    /** Why onPool() found nothing, in words for a note. Only share settings and pool paths are looked at, never an array
     *  disk: a folder that is not on its share's pool is not looked for on the array, because that could wake a disk. */
    private function notOnPoolWords(string $path): string
    {
        $path = '/' . trim(preg_replace('#/+#', '/', $path), '/');
        if (str_contains($path, '/../') || str_ends_with($path, '/..')) return 'has ".." in it, so it is not read';
        if (preg_match('#^/mnt/user/([^/]+)#', $path, $m)) {
            $sh = $this->share($m[1]);
            if ($sh === null) return "is on share {$m[1]}, whose settings were not found, so it is not known whether it is on a pool or an array disk; not read";
            $pools = array_values(array_unique(array_filter([$sh['pool'], $sh['pool2']])));
            if ($sh['useCache'] === 'no' || !$pools) return "is on the array (share {$m[1]} keeps its files there), and reading it would wake a disk";
            return 'was not found on pool ' . implode(' or ', $pools) . '; not read from the array (that could wake a disk)';
        }
        if (preg_match('#^/mnt/(disk\d+|user0)(/|$)#', $path)) return 'is on the array, and reading it would wake a disk';
        if (preg_match('#^/mnt/(remotes|disks|addons|rootshare)(/|$)#', $path)) return 'is on a mount outside the array and the pools (network share or Unassigned Devices); not read';
        if (preg_match('#^/mnt/([^/]+)/#', $path, $m)) {
            $pools = $this->pools();
            if ($pools !== null && !in_array($m[1], $pools, true)) return "is on {$m[1]}, which is not a pool of this server; not read";
            return "does not exist on pool {$m[1]}";
        }
        return 'is not on a pool; not read';
    }

    /** Several storage sets in one: null when any of them is unknown. */
    private static function storageUnion(array $sets): ?array
    {
        $u = ['pools' => [], 'array' => false, 'disks' => [], 'other' => false];
        $anyDisk = false;
        foreach ($sets as $s) {
            if ($s === null) return null;
            if (!empty($s['missing'])) continue;   // a pool that this server does not have: nothing is read there
            $u['pools'] = array_values(array_unique(array_merge($u['pools'], $s['pools'])));
            if ($s['array']) { $u['array'] = true; if (!$s['disks']) $anyDisk = true; $u['disks'] = array_values(array_unique(array_merge($u['disks'], $s['disks']))); }
            $u['other'] = $u['other'] || $s['other'];
        }
        if ($anyDisk) $u['disks'] = [];
        return $u;
    }

    /* ---------- schedules inside containers (Plex, Jellyfin, Bazarr, nightscan) ---------- */

    /** Containers from their Unraid templates (dockerMan/templates-user/my-*.xml). Read: Name, Repository, the host
     *  folder mapped to /config and the variables NIGHTSCAN_TIME and NIGHTSCAN_DAYS; nothing else of a template is kept,
     *  because other variables can hold passwords and API keys. A template can outlive its container. */
    private function templates(): array
    {
        $out = [];
        foreach (array_slice(glob($this->p('/boot/config/plugins/dockerMan/templates-user/my-*.xml')) ?: [], 0, 300) as $f) {
            $t = $this->readFile($f, basename($f));
            if ($t === null || stripos($t, '<!DOCTYPE') !== false || stripos($t, '<!ENTITY') !== false) continue;
            $x = @simplexml_load_string($t, 'SimpleXMLElement', LIBXML_NONET);
            if ($x === false) continue;
            $c = ['name' => self::clean((string)$x->Name, 64), 'repo' => strtolower(self::clean((string)$x->Repository, 200)), 'config' => null, 'env' => []];
            foreach ($x->Config as $cf) {
                $target = (string)$cf['Target'];
                if ((string)$cf['Type'] === 'Path' && rtrim($target, '/') === '/config') $c['config'] = self::clean((string)$cf, 300) ?: self::clean((string)$cf['Default'], 300);
                if ((string)$cf['Type'] === 'Variable' && in_array($target, ['NIGHTSCAN_TIME', 'NIGHTSCAN_DAYS'], true)) $c['env'][$target] = self::clean((string)$cf, 40);
            }
            // older templates: <Data><Volume><HostDir>/<ContainerDir>
            if ($c['config'] === null && isset($x->Data->Volume)) {
                foreach ($x->Data->Volume as $v) if (rtrim((string)$v->ContainerDir, '/') === '/config') $c['config'] = self::clean((string)$v->HostDir, 300);
            }
            if ($c['name'] !== '') $out[] = $c;
        }
        return $out;
    }

    /** A folder of a container's appdata, if it can be read without waking a disk; else a note says why it was not read. */
    private function appDir(array $c, string $what): ?string
    {
        if ($c['config'] === null || $c['config'] === '') { $this->appNotes[] = "{$c['name']}: no /config folder in its template, so its $what was not read."; return null; }
        $d = $this->onPool($c['config']);
        if ($d === null) {
            $this->appNotes[] = "{$c['name']}: $what not read. Its /config folder ({$c['config']}) " . $this->notOnPoolWords($c['config']) . '.';
            return null;
        }
        if (!$this->noLink($d)) {
            $this->appNotes[] = "{$c['name']}: $what not read. Its /config folder ($d) is reached through a symbolic link, which can lead to an array disk.";
            return null;
        }
        return $d;
    }

    /** True when no part of a pool path is a symbolic link. A link in appdata can point at an array disk, and following
     *  it would wake that disk; is_link() looks at the link itself (lstat) and does not follow it. */
    private function noLink(string $path): bool
    {
        $cur = $this->root;
        foreach (array_filter(explode('/', $path), 'strlen') as $part) {
            $cur .= "/$part";
            if (is_link($cur)) return false;
        }
        return true;
    }

    /** A settings file of an app, if it is a plain file on the pool reached without a symbolic link. */
    private function appFile(string $f): bool
    {
        return $this->noLink($f) && is_file($this->p($f));
    }

    /** Folders under $d down to $depth levels, links skipped (a linked folder could be on an array disk). */
    private function appDirs(string $d, int $depth): array
    {
        $out = [$d]; $level = [$d];
        for ($i = 0; $i < $depth; $i++) {
            $next = [];
            foreach ($level as $x) {
                foreach (array_slice(@scandir($this->p($x)) ?: [], 0, 500) as $n) {
                    if ($n === '.' || $n === '..' || is_link($this->p("$x/$n")) || !is_dir($this->p("$x/$n"))) continue;
                    $next[] = "$x/$n";
                }
            }
            $out = array_merge($out, $next); $level = $next;
        }
        return $out;
    }

    private static function globQuote(string $s): string
    {
        return preg_replace('/([*?\[\]\\\\])/', '\\\\$1', $s);
    }

    /** The containers that exist: name => ['image', 'running', 'config' (host folder bind-mounted at /config, or null)],
     *  from Docker's own list (GET /containers/json?all=1 on /var/run/docker.sock). Only names, image, state and the
     *  /config bind are kept; labels and the rest are dropped. null, with a note, when Docker is not running or its list
     *  cannot be read. Test runs put the API's answer in a plain file at the socket's path. */
    private ?array $dockerList = null;
    private bool $dockerRead = false;

    /** Read once: the Appdata Backup row and the app schedules both need it. */
    private function containers(): ?array
    {
        if (!$this->dockerRead) { $this->dockerList = $this->readContainers(); $this->dockerRead = true; }
        return $this->dockerList;
    }

    private function readContainers(): ?array
    {
        $sock = $this->p('/var/run/docker.sock');
        $t = null;
        if ($this->root !== '' && is_file($sock)) $t = $this->readFile($sock, '/var/run/docker.sock');
        elseif (@filetype($sock) === 'socket') {
            // no curl (or one without unix sockets): the list is not read, and the note below says so
            $h = function_exists('curl_init') && defined('CURLOPT_UNIX_SOCKET_PATH') ? curl_init('http://localhost/containers/json?all=1') : false;
            if ($h !== false) {
                curl_setopt_array($h, [CURLOPT_UNIX_SOCKET_PATH => $sock, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 5]);
                $r = curl_exec($h);
                $code = (int)curl_getinfo($h, CURLINFO_RESPONSE_CODE);
                curl_close($h);
                if (is_string($r) && $code === 200 && strlen($r) <= 8 * self::MAX_FILE) $t = $r;
            }
        } else {
            $this->appNotes[] = 'Docker is not running, so no app schedules (Plex, Jellyfin, Bazarr, nightscan) were read.';
            return null;
        }
        $j = $t === null ? null : json_decode($t, true);
        if (!is_array($j) || !array_is_list($j)) {
            $this->appNotes[] = "Docker's list of containers could not be read, so no app schedules (Plex, Jellyfin, Bazarr, nightscan) were read.";
            return null;
        }
        $out = [];
        foreach (array_slice($j, 0, 500) as $k) {
            if (!is_array($k) || !is_array($k['Names'] ?? null) || !is_string($k['Names'][0] ?? null)) continue;
            $name = self::clean(ltrim($k['Names'][0], '/'), 64);
            if ($name === '') continue;
            $cfg = null;
            foreach (is_array($k['Mounts'] ?? null) ? array_slice($k['Mounts'], 0, 100) : [] as $m) {
                if (is_array($m) && ($m['Type'] ?? '') === 'bind' && is_string($m['Destination'] ?? null) && rtrim($m['Destination'], '/') === '/config' && is_string($m['Source'] ?? null)) $cfg = self::clean($m['Source'], 300);
            }
            // running, restarting and paused containers keep their app's clock; created, exited and dead ones do not
            $out[$name] = ['image' => is_string($k['Image'] ?? null) ? strtolower(self::clean($k['Image'], 200)) : '',
                'running' => in_array($k['State'] ?? '', ['running', 'restarting', 'paused'], true), 'config' => $cfg,
                'state' => is_string($k['State'] ?? null) ? $k['State'] : ''];
        }
        return $out;
    }

    private ?array $autostart = null;

    /** Unraid's autostart list (/var/lib/docker/unraid-autostart: one container per line, an optional wait after it). */
    private function autostarts(string $name): bool
    {
        if ($this->autostart === null) {
            $this->autostart = [];
            foreach (preg_split('/\R/', (string)$this->read('/var/lib/docker/unraid-autostart')) as $l) {
                $n = explode(' ', trim($l))[0];
                if ($n !== '') $this->autostart[$n] = true;
            }
        }
        return isset($this->autostart[$name]);
    }

    /** Which app an image is, by its name without registry and tag: Plex and Jellyfin servers, Bazarr, Emby, or a Sonarr
     *  or Radarr that can run nightscan. Exact names, so a Plex helper (plex-utills, plex-dbrepair, Tautulli, Kometa) is
     *  not taken for a Plex server. */
    public static function appKind(string $image): ?string
    {
        $i = strtolower(trim($image));
        $i = preg_replace('/@.*$/', '', $i);
        $parts = explode('/', $i);
        $last = preg_replace('/:.*$/', '', array_pop($parts));
        $kinds = ['plex' => ['plex', 'pms-docker', 'arch-plex', 'arch-plexpass'], 'jellyfin' => ['jellyfin', 'arch-jellyfin'],
            'bazarr' => ['bazarr', 'arch-bazarr'], 'emby' => ['emby', 'embyserver', 'arch-emby']];
        foreach ($kinds as $k => $names) if (in_array($last, $names, true)) return $k;
        if (preg_match('/sonarr|radarr/', $last)) return 'nightscan';
        return null;
    }

    /** App schedules of the containers that exist. A template whose container is gone is not read (it may name another
     *  container's folder, ex. a repair tool pointed at Plex's appdata). A stopped container counts only when it is set to
     *  start with the array: then its app runs again after the next start; one that is stopped and not set to autostart
     *  runs nothing. The container's own /config bind wins over its template's; the template adds the nightscan
     *  variables. */
    private function apps(): void
    {
        $list = $this->containers();
        if ($list === null) return;
        $tpl = [];
        foreach ($this->templates() as $t) $tpl[$t['name']] ??= $t;
        $orphans = [];
        foreach ($tpl as $name => $t) if (!isset($list[$name]) && self::appKind($t['repo']) !== null) $orphans[] = $name;
        $emby = null;
        foreach ($list as $name => $k) {
            $t = $tpl[$name] ?? null;
            $image = $k['image'] !== '' && !str_starts_with($k['image'], 'sha256:') ? $k['image'] : ($t['repo'] ?? '');
            $kind = self::appKind($image);
            if ($kind === null) continue;
            $c = ['name' => $name, 'repo' => $image, 'config' => $k['config'] ?? ($t['config'] ?? null), 'env' => $t['env'] ?? [], 'stopped' => !$k['running']];
            if (!$k['running'] && !$this->autostarts($name)) {
                $this->appNotes[] = "$name: the container is stopped and not set to start with the array, so its schedule was not read.";
                continue;
            }
            match ($kind) {
                'plex' => $this->plexApp($c),
                'jellyfin' => $this->jellyfinApp($c),
                'bazarr' => $this->bazarrApp($c),
                'emby' => $emby ??= $name,
                'nightscan' => $this->nightscanApp($c),
            };
        }
        if ($emby !== null) $this->appNotes[] = "$emby: Emby keeps its task times in its database, which Timetable does not read; see Emby's Scheduled Tasks page.";
        if ($orphans) $this->appNotes[] = 'Templates without a container, not read: ' . implode(', ', array_slice($orphans, 0, 20)) . (count($orphans) > 20 ? ' (+' . (count($orphans) - 20) . ' more)' : '') . '.';
    }

    private array $appKeys = [];

    /** One app job. Jobs read from the same settings file with the same time are one job (ex. two containers that mount
     *  the same Plex appdata): it names every container. nightscan is per container, so it is never merged. */
    private function appJob(array $c, string $app, string $title, string $expr, int $sec, string $basis, string $note, string $file, array $where, string $desc, bool $merge = true): void
    {
        $suffix = " ({$c['name']})";
        $stem = str_ends_with($title, $suffix) ? substr($title, 0, -strlen($suffix)) : $title;
        $key = strtolower($app) . "\0$file\0$expr\0$stem";
        if ($merge && isset($this->appKeys[$key], $this->jobs[$this->appKeys[$key]])) {
            $j = &$this->jobs[$this->appKeys[$key]];
            if (!in_array($c['name'], $j['containers'], true)) $j['containers'][] = $c['name'];
            $names = implode(', ', $j['containers']);
            $j['title'] = self::clean("$stem ($names)", 160);
            $j['owner'] = self::clean("$app (containers $names)", 160);
            unset($j);
            return;
        }
        if (!empty($c['stopped'])) $note .= '; the container is stopped now and starts with the array';
        $this->add(['title' => $title, 'owner' => "$app (container {$c['name']})", 'category' => 'app', 'impact' => ['array_io', 'wakes_disks'], 'link' => null,
            'schedule' => ['type' => 'cron', 'expr' => $expr, 'macro' => null, 'guard' => null],
            'duration' => ['sec' => $sec, 'basis' => $basis, 'note' => $note], 'app' => strtolower($app), 'container' => $c['name'], 'containers' => [$c['name']],
            'description' => $desc, 'where' => $where, 'command' => $file, 'source' => ['file' => $file, 'line' => null]]);
        if ($merge) $this->appKeys[$key] = array_key_last($this->jobs);
    }

    /** Plex: the Butler maintenance window, ButlerStartHour and ButlerEndHour in Preferences.xml. Only these two
     *  attributes are matched; the file also holds PlexOnlineToken, which is never read into a value. */
    private function plexApp(array $c): void
    {
        $d = $this->appDir($c, 'Plex maintenance window');
        if ($d === null) return;
        $f = null;
        foreach (["$d/Library/Application Support/Plex Media Server/Preferences.xml", "$d/Plex Media Server/Preferences.xml"] as $cand) if ($this->appFile($cand)) { $f = $cand; break; }
        if ($f === null) { $this->appNotes[] = "{$c['name']}: no Plex Preferences.xml found under $d."; return; }
        $t = $this->read($f);
        // a file that cannot be read (ex. too big) is not the same as a file without the setting: no default is assumed
        if ($t === null) { $this->appNotes[] = "{$c['name']}: $f could not be read, so its maintenance window is not shown."; return; }
        $get = fn(string $k) => preg_match('/<Preferences\b[^>]*\s' . $k . '="(\d{1,2})"/', $t, $m) ? (int)$m[1] : null;
        $st = $get('ButlerStartHour'); $en = $get('ButlerEndHour');
        $basis = 'config';
        // not saved: Plex's default window, given in Plex's documentation as 3am to 6am; shown as assumed
        if ($st === null || $st > 23) { $st = 3; $basis = 'default'; }
        if ($en === null || $en > 23) { $en = 6; $basis = 'default'; }
        $len = (($en - $st + 24) % 24) ?: 24;
        $this->appJob($c, 'Plex', "Plex maintenance window ({$c['name']})", "0 $st * * *", $len * 3600, $basis,
            $basis === 'config' ? sprintf('the window set in Plex, %02d:00-%02d:00', $st, $en) : 'not set in Preferences.xml; Plex\'s default 03:00-06:00 assumed',
            $f, ['page' => 'Plex Web > Settings > Scheduled Tasks', 'field' => 'Time at which tasks start to run / Time at which tasks stop running', 'kind' => 'window'],
            'Plex runs its due maintenance in this window: media analysis, thumbnails, intro and credit detection; these read the media files, so the disks that hold them spin up.');
    }

    /** Jellyfin: task triggers in ScheduledTasks/<id>.js (a JSON list of triggers) and the last run in a file of the same
     *  name in the data folder's ScheduledTasks (an object with Key, Name, StartTimeUtc, EndTimeUtc). A task with no
     *  trigger file runs on its built-in default (jellyfin ScheduledTaskWorker.cs, Tasks/*.cs). */
    private function jellyfinApp(array $c): void
    {
        $d = $this->appDir($c, 'Jellyfin scheduled tasks');
        if ($d === null) return;
        $files = [];
        foreach ($this->appDirs($d, 2) as $x) {
            if (!is_dir($this->p("$x/ScheduledTasks")) || is_link($this->p("$x/ScheduledTasks"))) continue;
            foreach (glob(self::globQuote($this->p("$x/ScheduledTasks")) . '/*.js') ?: [] as $f) if (!is_link($f)) $files[] = $f;
        }
        $trig = []; $hist = [];
        foreach (array_slice($files, 0, 200) as $f) {
            // Jellyfin writes new Guid(Id) + ".js" (ScheduledTaskWorker.cs), the dashed form 8-4-4-4-12; the id itself is
            // the MD5 of the task's type name without dashes ("N"). Both forms are read, as the id.
            $id = strtolower(basename($f, '.js'));
            if (preg_match('/^([0-9a-f]{8})-([0-9a-f]{4})-([0-9a-f]{4})-([0-9a-f]{4})-([0-9a-f]{12})$/', $id, $g)) $id = $g[1] . $g[2] . $g[3] . $g[4] . $g[5];
            if (!preg_match('/^[0-9a-f]{32}$/', $id)) continue;
            $j = json_decode((string)$this->readFile($f, basename($f)), true);
            if (!is_array($j)) continue;
            if (array_is_list($j)) $trig[$id] = ['list' => $j, 'file' => substr($f, strlen($this->root))];
            elseif (isset($j['Key']) && is_string($j['Key'])) $hist[$id] = $j;
        }
        // heavy tasks only (they read the media files); defaults from Tasks/ChapterImagesTask.cs, TrickplayImagesTask.cs, RefreshMediaLibraryTask.cs
        $heavy = ['RefreshChapterImages' => ['Extract chapter images', [['Type' => 'DailyTrigger', 'TimeOfDayTicks' => 2 * 36000000000]]],
            'RefreshTrickplayImages' => ['Generate trickplay images', [['Type' => 'DailyTrigger', 'TimeOfDayTicks' => 3 * 36000000000]]],
            'RefreshLibrary' => ['Scan media library', [['Type' => 'IntervalTrigger', 'IntervalTicks' => 12 * 36000000000]]]];
        $found = 0;
        foreach (array_unique(array_merge(array_keys($trig), array_keys($hist))) as $id) {
            $h = $hist[$id] ?? null;
            $key = is_array($h) && is_string($h['Key'] ?? null) ? $h['Key'] : null;
            if ($key === null || !isset($heavy[$key])) continue;
            $found++;
            $name = self::clean($h['Name'] ?? $heavy[$key][0], 80) ?: $heavy[$key][0];
            $list = isset($trig[$id]) ? $trig[$id]['list'] : $heavy[$key][1];
            $basis = isset($trig[$id]) ? 'config' : 'default';
            $file = $trig[$id]['file'] ?? '';
            $sec = 3600; $db = 'estimate'; $dn = 'no finished run found; counted as 1 hour';
            $s0 = strtotime((string)($h['StartTimeUtc'] ?? '')); $e0 = strtotime((string)($h['EndTimeUtc'] ?? ''));
            if ($s0 && $e0 && $e0 > $s0 && $e0 - $s0 < 86400) { $sec = max(60, $e0 - $s0); $db = 'history'; $dn = 'the last run, in Jellyfin\'s task history'; }
            $dows = ['sunday' => 0, 'monday' => 1, 'tuesday' => 2, 'wednesday' => 3, 'thursday' => 4, 'friday' => 5, 'saturday' => 6];
            foreach (array_slice($list, 0, 10) as $tr) {
                if (!is_array($tr)) continue;
                $type = (string)($tr['Type'] ?? '');
                $ticks = $tr['TimeOfDayTicks'] ?? null;
                // a time of day is 0 to 24 h in 100 ns ticks; a weekly trigger needs a day it names, or it is skipped
                if (in_array($type, ['DailyTrigger', 'WeeklyTrigger'], true) && is_int($ticks) && $ticks >= 0 && $ticks < 864000000000) {
                    $min = intdiv($ticks, 600000000);
                    $dow = '*';
                    if ($type === 'WeeklyTrigger') {
                        $dw = $tr['DayOfWeek'] ?? null;
                        $dow = is_int($dw) && $dw >= 0 && $dw <= 6 ? (string)$dw : (is_string($dw) && isset($dows[strtolower($dw)]) ? (string)$dows[strtolower($dw)] : null);
                        if ($dow === null) continue;
                    }
                    $this->appJob($c, 'Jellyfin', "Jellyfin: $name ({$c['name']})", sprintf('%d %d * * %s', $min % 60, intdiv($min, 60), $dow), $sec, $db, $dn,
                        $file !== '' ? $file : $d, ['page' => "Jellyfin Dashboard > Scheduled Tasks > $name", 'field' => 'Task triggers: the daily or weekly trigger and its time', 'kind' => 'time'],
                        'A Jellyfin task that reads the media files' . ($basis === 'default' ? ', on its built-in default time (no trigger was changed)' : '') . '; the disks that hold them spin up.');
                } elseif ($type === 'IntervalTrigger' && is_int($tr['IntervalTicks'] ?? null) && $tr['IntervalTicks'] > 0) {
                    $h2 = round((int)$tr['IntervalTicks'] / 36000000000, 1);
                    $this->appNotes[] = "{$c['name']}: Jellyfin \"$name\" runs every $h2 h counted from its last run, so its clock time drifts and it is not drawn; a daily trigger instead puts it at a time you choose.";
                }
            }
        }
        if (!$found) $this->appNotes[] = "{$c['name']}: no Jellyfin task history found under $d, so its task times are not known.";
    }

    /** Bazarr: the "Index all existing episodes / movies subtitles" jobs (config.yaml sonarr.full_update and
     *  radarr.full_update: Daily at full_update_hour, Weekly on full_update_day (0 = Monday) at that hour, or Manually;
     *  bazarr/app/scheduler.py). Only these keys are read; the file also holds API keys. */
    private function bazarrApp(array $c): void
    {
        $d = $this->appDir($c, 'Bazarr schedule');
        if ($d === null) return;
        $f = null;
        foreach (["$d/config/config.yaml", "$d/config.yaml"] as $cand) if ($this->appFile($cand)) { $f = $cand; break; }
        if ($f === null) { $this->appNotes[] = "{$c['name']}: no Bazarr config.yaml found under $d."; return; }
        $want = ['general' => ['use_sonarr', 'use_radarr'], 'sonarr' => ['full_update', 'full_update_day', 'full_update_hour'], 'radarr' => ['full_update', 'full_update_day', 'full_update_hour']];
        $v = []; $sec = null;
        foreach (preg_split('/\R/', (string)$this->read($f)) as $l) {
            if (preg_match('/^([A-Za-z_]+):\s*$/', $l, $m)) { $sec = $m[1]; continue; }
            if (preg_match('/^\S/', $l)) { $sec = null; continue; }
            if ($sec === null || !isset($want[$sec]) || !preg_match('/^  ([a-z_]+):\s*(.*?)\s*$/', $l, $m) || !in_array($m[1], $want[$sec], true)) continue;
            $v[$sec][$m[1]] = trim($m[2], "'\"");
        }
        foreach (['sonarr' => 'episode', 'radarr' => 'movie'] as $arr => $what) {
            if (($v['general']["use_$arr"] ?? 'false') !== 'true') continue;
            $freq = $v[$arr]['full_update'] ?? 'Daily';
            $hour = (int)($v[$arr]['full_update_hour'] ?? 4) % 24;
            if ($freq === 'Manually') continue;
            $dow = '*';
            if ($freq === 'Weekly') $dow = (string)(((int)($v[$arr]['full_update_day'] ?? 6) + 1) % 7);   // APScheduler 0 = Monday, cron 0 = Sunday
            $this->appJob($c, 'Bazarr', "Bazarr: index all $what subtitles ({$c['name']})", "0 $hour * * $dow", 1800, 'estimate', 'counted as 30 minutes; it depends on the library size',
                // Bazarr 1.6.2: Settings > Application > Scheduler (frontend/src/Router/index.tsx settings/application/scheduler),
                // section Disk Indexing, labels from frontend/src/pages/Settings/Scheduler/index.tsx
                $f, ['page' => 'Bazarr > Settings > Application, tab Scheduler', 'field' => 'section Disk Indexing: Update All ' . ($arr === 'sonarr' ? 'Episode' : 'Movie') . ' Subtitles from Disk (Daily or Weekly), Day of Week, Time of Day', 'kind' => 'hour'],
                "Bazarr lists the subtitle files next to every $what in the library; that reads the folders of the media shares, so their disks spin up.");
        }
    }

    /** arr-nightscan in a Sonarr or Radarr container: NIGHTSCAN_TIME and NIGHTSCAN_DAYS, from the container's variables
     *  (they win) or scripts/nightscan/nightscan.env in its appdata. Other lines of that file are not kept. */
    private function nightscanApp(array $c): void
    {
        $env = $c['env'];
        // per setting: a variable the container sets wins, the file fills in the other
        if ((!isset($env['NIGHTSCAN_TIME']) || !isset($env['NIGHTSCAN_DAYS'])) && $c['config'] !== null) {
            $d = $this->onPool($c['config']);
            $f = $d !== null ? "$d/scripts/nightscan/nightscan.env" : null;
            if ($f !== null && $this->appFile($f)) {
                foreach (preg_split('/\R/', (string)$this->read($f)) as $l) {
                    if (preg_match('/^\s*(?:export\s+)?(NIGHTSCAN_TIME|NIGHTSCAN_DAYS)\s*=\s*["\']?([^"\'#\s]*)/', $l, $m) && !isset($env[$m[1]])) $env[$m[1]] = $m[2];
                }
            }
        }
        if (!isset($env['NIGHTSCAN_TIME']) || !preg_match('/^(\d{1,2}):(\d{2})$/', $env['NIGHTSCAN_TIME'], $t) || (int)$t[1] > 23 || (int)$t[2] > 59) return;
        $dow = self::dayWords($env['NIGHTSCAN_DAYS'] ?? 'mon-sun');
        $app = str_contains($c['repo'], 'radarr') ? 'Radarr' : 'Sonarr';
        $this->appJob($c, 'nightscan', "$app library rescan, nightscan ({$c['name']})", sprintf('%d %d * * %s', (int)$t[2], (int)$t[1], $dow ?? '*'), 3600, 'estimate',
            'counted as 1 hour; NIGHTSCAN_TIMEOUT_MIN is its upper limit', $c['config'] . '/scripts/nightscan/nightscan.env',
            ['page' => "Docker > {$c['name']} > Edit, or scripts/nightscan/nightscan.env in its appdata", 'field' => 'NIGHTSCAN_TIME (and NIGHTSCAN_DAYS); a container variable wins over the file', 'kind' => 'time'],
            "$app rescans every series or movie folder once at this time instead of at its own interval, so the media disks spin up once.", false);
    }

    /** NIGHTSCAN_DAYS (mon-sun, mon,wed,fri, sat-sun, weekdays, weekends) as a cron day-of-week field; null if unreadable. */
    public static function dayWords(string $s): ?string
    {
        $s = strtolower(trim($s));
        if ($s === '' || $s === 'mon-sun' || $s === 'daily') return '*';
        if ($s === 'weekdays') return '1-5';
        if ($s === 'weekends') return '0,6';
        $n = ['sun' => 0, 'mon' => 1, 'tue' => 2, 'wed' => 3, 'thu' => 4, 'fri' => 5, 'sat' => 6];
        $out = [];
        foreach (explode(',', $s) as $p) {
            if (preg_match('/^(\w{3})-(\w{3})$/', trim($p), $m) && isset($n[$m[1]], $n[$m[2]])) {
                for ($d = $n[$m[1]], $k = 0; $k < 7; $d = ($d + 1) % 7, $k++) { $out[$d] = 1; if ($d === $n[$m[2]]) break; }
            } elseif (isset($n[trim($p)])) $out[$n[trim($p)]] = 1;
            else return null;
        }
        ksort($out);
        return implode(',', array_keys($out));
    }

    /** "the nvme pool and a mount outside the array" */
    public static function storageWords(array $s): string
    {
        $w = [];
        if ($s['pools']) $w[] = (count($s['pools']) === 1 ? 'pool ' : 'pools ') . implode(', ', $s['pools']);
        if ($s['array']) $w[] = $s['disks'] ? 'array ' . implode(', ', $s['disks']) : 'the array disks';
        if ($s['other']) $w[] = 'a mount outside the array (network share or Unassigned Devices)';
        return $w ? implode(' and ', $w) : 'nothing on this server';
    }

    /* ---------- cron ---------- */

    private static function norm(string $s): string
    {
        return preg_replace('/\s+/', ' ', trim($s));
    }

    /** Lines of the .cron files update_cron joins, so a live crontab line can name the file it came from. */
    private function indexFlashCron(): void
    {
        $files = glob($this->p('/boot/config/plugins/dynamix/*.cron')) ?: [];
        foreach (glob($this->p('/var/log/plugins/*.plg')) ?: [] as $plg) {
            $name = basename($plg, '.plg');
            foreach (glob($this->p("/boot/config/plugins/$name/*.cron")) ?: [] as $f) $files[] = $f;
        }
        foreach ($files as $f) {
            $rel = substr($f, strlen($this->root));
            $plugin = basename(dirname($f));
            foreach (preg_split('/\R/', (string)$this->readFile($f, substr($f, strlen($this->root)))) as $i => $line) {
                if (TtCron::splitLine($line) === null) continue;
                $this->flashCount[$rel] = ($this->flashCount[$rel] ?? 0) + 1;
                $this->flashLines[self::norm($line)] ??= ['file' => $rel, 'line' => $i + 1, 'plugin' => $plugin];
            }
        }
    }

    /** .cron files on the flash drive whose lines are not in the live crontab: update_cron reads dynamix/ and the
     *  folders of installed plugins only (sbin/update_cron:6-12), and only when something calls it. */
    private function unloaded(array $live): array
    {
        $out = [];
        foreach (glob($this->p('/boot/config/plugins/*/*.cron')) ?: [] as $f) {
            $dir = basename(dirname($f));
            $rel = substr($f, strlen($this->root));
            $installed = $dir === 'dynamix' || $this->installed($dir);
            foreach (preg_split('/\R/', (string)$this->readFile($f, $rel)) as $i => $line) {
                if (TtCron::splitLine($line) === null || isset($live[self::norm($line)])) continue;
                $out[] = ['file' => $rel, 'line' => $i + 1, 'text' => self::clean($line, 300),
                    'why' => $installed ? 'the plugin is installed, but the crontab has not been rebuilt since this line was written' : "no installed plugin is called \"$dir\", so update_cron skips this folder"];
            }
        }
        return $out;
    }

    /** The crontabs crond reads: system crontabs in /etc/cron.d (Unraid's own is "root") and the per-user ones. */
    private function cronTables(): void
    {
        $tables = [];
        foreach (glob($this->p('/etc/cron.d/*')) ?: [] as $f) {
            $b = basename($f);
            if ($b === 'cron.update' || str_starts_with($b, '.')) continue;
            $tables[] = $f;
        }
        foreach (glob($this->p('/var/spool/cron/crontabs/*')) ?: [] as $f) $tables[] = $f;
        if (!$tables) $this->notes[] = 'No crontab was found to read (/etc/cron.d, /var/spool/cron/crontabs).';
        foreach ($tables as $f) {
            $rel = substr($f, strlen($this->root));
            $text = $this->readFile($f, $rel);
            if ($text === null) { $this->notes[] = "Could not read $rel."; continue; }
            foreach (preg_split('/\R/', $text) as $i => $line) {
                $l = TtCron::splitLine($line);
                if ($l === null) continue;
                $this->live[self::norm($line)] = true;
                // /etc/cron.d/root is rebuilt from the .cron files alone (sbin/update_cron:6-16, "crontab -c /etc/cron.d -"),
                // so a line there that no such file has goes away at the next rebuild
                if ($rel === '/etc/cron.d/root' && !isset($this->flashLines[self::norm($line)])) $this->staleLive[] = ['file' => $rel, 'line' => $i + 1, 'text' => self::clean($line, 300)];
                $this->cronLine($l, $line, $rel, $i + 1);
            }
        }
    }

    private function cronLine(array $l, string $raw, string $file, int $lineNo): void
    {
        // only Unraid's own crontab is built from the .cron files; the same text in another crontab is a copy, not that file
        $src = $file === '/etc/cron.d/root' ? ($this->flashLines[self::norm($raw)] ?? null) : null;
        $source = ['file' => $src['file'] ?? $file, 'line' => $src['line'] ?? $lineNo, 'live' => "$file:$lineNo"];
        $cmd = $l['command'];
        if ($l['expr'] === '@reboot') {
            $this->add(['title' => 'At boot: ' . self::shortCmd($cmd), 'owner' => $src['plugin'] ?? 'Other', 'category' => 'other',
                'schedule' => ['type' => 'event', 'event' => 'boot', 'text' => 'once at boot (@reboot)'], 'command' => $cmd, 'source' => $source, 'impact' => ['unknown']]);
            return;
        }
        if (($l['macro'] ?? null) !== null) {   // @hourly, @daily, ... (@reboot is above)
            $this->macroLine($l, $source, $src['plugin'] ?? null);
            return;
        }
        $sched = ['type' => 'cron', 'expr' => $l['expr'], 'macro' => $l['macro'], 'guard' => TtCron::guard($cmd)];
        if (isset($l['error'])) $sched['badLine'] = $l['error'];
        // run-parts: one job per script in the folder, at the folder's time
        if (preg_match('#run-parts\s+(/etc/cron\.(hourly|daily|weekly|monthly))#', $cmd, $m)) {
            $this->runParts($m[1], $m[2], $sched, $source);
            return;
        }
        $this->curFile = $file;
        $this->curExpr = $l['expr'];
        $job = $this->classify($cmd, $src['plugin'] ?? null);
        $job += ['command' => $cmd, 'source' => $source, 'schedule' => $sched];
        if (!empty($job['fold'])) return;   // a pause line: the end of the window its resume line draws
        // a scrub or balance of a pool or disk that is gone: no job (it would count in meetings and the plan), a finding
        if (!empty($job['poolGone'])) {
            try { $when = isset($l['error']) ? $l['expr'] : TtCron::describe(TtCron::parse($l['expr']), $sched['guard'], $l['macro']); }
            catch (InvalidArgumentException $e) { $when = $l['expr']; }   // a line cron itself refuses: shown as written
            $this->poolGone[] = ['pool' => $job['pool'], 'title' => $job['title'], 'op' => $job['op'], 'fsWant' => $job['fsWant']] + (isset($job['fsNow']) ? ['fsNow' => $job['fsNow']] : []) + [ 'file' => $source['file'], 'line' => $source['line'], 'live' => $source['live'],
                'when' => $when, 'text' => self::clean($raw, 300),
                // the other schedule lines in the same .cron file: deleting the file would remove them too
                'others' => $src !== null ? max(0, ($this->flashCount[$src['file']] ?? 1) - 1) : 0];
            return;
        }
        if (isset($job['parityWindowTo'])) {
            $this->parityWindow($job);
            return;
        }
        try { $pp = isset($l['error']) ? null : TtCron::parse($l['expr']); } catch (InvalidArgumentException $e) { $pp = null; }
        if ($pp !== null && !$pp['domStar'] && !$pp['dowStar']) {
            $job['note'] = "This line never runs: it sets both a day of the month and a weekday, and Unraid's cron (dcron) does not run such a line. ex. \"0 3 1 * 1\" runs neither on the 1st nor on Mondays. For either day, use two lines.";
        }
        if (str_starts_with($file, '/etc/cron.d/') && $file !== '/etc/cron.d/root' && preg_match('/^(root|nobody)\s+\//', $cmd, $u)) {
            $job['note'] = "The command starts with \"$u[1]\". Unraid's own crontab in the same folder has no user field; if \"$u[1]\" is meant as one, check that this job really runs.";
        }
        $this->add($job);
    }

    /** An @hourly/@daily/... line: crond counts it from the job's last run, so it has no time of day and no place on the
     *  timeline; it is listed with its period. A line crond refuses is listed as one that never runs. */
    private function macroLine(array $l, array $source, ?string $plugin): void
    {
        $cmd = $l['command'];
        $job = $this->classify($cmd, $plugin);
        if (!empty($job['fold']) || !empty($job['poolGone']) || isset($job['parityWindowTo'])) $job = ['title' => self::shortCmd($cmd), 'owner' => $plugin ?? 'Other', 'category' => 'other', 'impact' => ['unknown']];
        // period, and the first run after crond reads the line (a twentieth of the period)
        $words = [3600 => ['every hour', '3 minutes'], 86400 => ['every 24 hours', '72 minutes'], 604800 => ['every 7 days', '8.4 hours'],
                  2592000 => ['every 30 days', '36 hours'], 31536000 => ['every 365 days', 'about 18 days']];
        $m = $l['macro'];
        if (isset($l['error'])) $text = "never: {$l['error']}, so it never runs";
        elseif ($l['every'] === 0) $text = 'only when started by hand (@noauto)';
        else $text = $words[$l['every']][0] . ", counted from its last run ($m); no fixed time of day. The first run is "
            . $words[$l['every']][1] . ' after cron reads the line.';
        $job['schedule'] = ['type' => 'event', 'event' => 'interval', 'macro' => $m, 'text' => $text];
        $this->add($job + ['command' => $cmd, 'source' => $source]);
    }

    /** What a crontab command is: title, owner, category, impact, link. Unknown commands are "Other". */
    private function classify(string $cmd, ?string $plugin): array
    {
        $sch = '/Settings/Scheduler';
        $rules = [
            // Unraid
            ['#/mdcmd check#', ['title' => 'Parity check', 'owner' => 'Unraid', 'category' => 'parity', 'impact' => ['array_io', 'wakes_disks', 'needs_array'], 'link' => $sch, 'tab' => 'tab1']],
            ['#parity_control resume#', ['title' => 'Parity check: resume (cumulative)', 'owner' => 'Unraid', 'category' => 'parity', 'impact' => ['array_io', 'wakes_disks', 'needs_array'], 'link' => $sch, 'tab' => 'tab1', 'parityWindowTo' => 'parity_control pause']],
            ['#parity_control pause#', ['title' => 'Parity check: pause (cumulative)', 'owner' => 'Unraid', 'category' => 'checks', 'impact' => [], 'link' => $sch, 'tab' => 'tab1', 'light' => true, 'fold' => true]],
            ['#^/usr/local/sbin/mover( start)?\b#', ['title' => 'Mover', 'owner' => 'Unraid', 'category' => 'mover', 'impact' => ['array_io', 'pool_io', 'wakes_disks', 'needs_array'], 'link' => $sch, 'tab' => 'tab2']],
            ['#dynamix/scripts/ssd_trim#', ['title' => 'TRIM', 'owner' => 'Unraid', 'category' => 'trim', 'impact' => ['pool_io'], 'link' => $sch, 'tab' => 'tab3']],
            ['#dynamix/scripts/monitor#', ['title' => 'System monitor (notifications)', 'owner' => 'Unraid', 'category' => 'checks', 'impact' => [], 'link' => '/Settings/Notifications', 'light' => true]],
            ['#dynamix/scripts/statuscheck#', ['title' => 'Array status report', 'owner' => 'Unraid', 'category' => 'checks', 'impact' => [], 'link' => '/Settings/Notifications', 'light' => true]],
            ['#plugin.manager/scripts/unraidcheck#', ['title' => 'Unraid OS update check', 'owner' => 'Unraid', 'category' => 'checks', 'impact' => [], 'link' => '/Settings/Notifications', 'light' => true]],
            ['#plugin.manager/scripts/plugincheck#', ['title' => 'Plugin update check', 'owner' => 'Unraid', 'category' => 'checks', 'impact' => [], 'link' => '/Settings/Notifications', 'light' => true]],
            ['#plugin.manager/scripts/languagecheck#', ['title' => 'Language update check', 'owner' => 'Unraid', 'category' => 'checks', 'impact' => [], 'link' => '/Settings/Notifications', 'light' => true]],
            ['#docker.manager/scripts/dockerupdate#', ['title' => 'Docker update check', 'owner' => 'Unraid', 'category' => 'checks', 'impact' => [], 'link' => '/Settings/Notifications', 'light' => true]],
            // Parity Check Tuning (itimpi/parity.check.tuning, parity.check.tuning.php:1960-1989)
            ['#parity\.check\.tuning\.php"? *"?resume#', ['title' => 'Parity check: resume (Parity Check Tuning)', 'owner' => 'Parity Check Tuning', 'category' => 'parity', 'impact' => ['array_io', 'wakes_disks', 'needs_array'], 'link' => $sch, 'tab' => 'tab2', 'parityWindowTo' => 'parity.check.tuning.php "pause"']],
            ['#parity\.check\.tuning\.php"? *"?pause#', ['title' => 'Parity check: pause (Parity Check Tuning)', 'owner' => 'Parity Check Tuning', 'category' => 'checks', 'impact' => [], 'link' => $sch, 'light' => true, 'fold' => true]],
            ['#parity\.check\.tuning\.php"? *"?monitor#', ['title' => 'Parity Check Tuning monitor', 'owner' => 'Parity Check Tuning', 'category' => 'checks', 'impact' => [], 'link' => $sch, 'light' => true]],
            // Mover Tuning (ca.mover.tuning, updateCron.php:112-164)
            ['#ca\.mover\.tuning/mover\.php force start#', ['title' => 'Mover, forced move (Mover Tuning)', 'owner' => 'Mover Tuning', 'category' => 'mover', 'impact' => ['array_io', 'pool_io', 'wakes_disks', 'needs_array'], 'link' => $sch]],
            ['#ca\.mover\.tuning/mover start#', ['title' => 'Mover (Mover Tuning)', 'owner' => 'Mover Tuning', 'category' => 'mover', 'impact' => ['array_io', 'pool_io', 'wakes_disks', 'needs_array'], 'link' => $sch]],
            ['#ca\.mover\.tuning/age_mover watchdog#', ['title' => 'Mover Tuning cache watchdog', 'owner' => 'Mover Tuning', 'category' => 'checks', 'impact' => [], 'link' => $sch, 'light' => true]],
            // Pool and disk maintenance written by the Device page (unraid/webgui DeviceInfo.page:1192 balance, :1308 btrfs scrub, :1530 zfs scrub)
            ['#dynamix/scripts/(btrfs_balance|btrfs_scrub|zfs_scrub)\s+start\s+(\S+)([^&>|]*)#', ['title' => 'Pool maintenance', 'owner' => 'Unraid', 'category' => 'pool', 'impact' => ['pool_io', 'needs_array'], 'link' => null, 'poolJob' => true]],
            // Appdata Cleanup Plus (alexphillips-dev/Appdata-Cleanup-Plus): its timer runs scheduled-purge.php, which purges quarantined appdata folders
            ['#scheduled-purge\.php#', ['title' => 'Appdata Cleanup Plus: purge of quarantined folders', 'owner' => 'Appdata Cleanup Plus', 'category' => 'checks', 'impact' => [], 'light' => true, 'link' => null,
                'description' => 'Deletes the appdata folders that Appdata Cleanup Plus put in quarantine, once their retention time has passed.']],
            // NUT UPS statistics (NUT plugin, nutstats.cron)
            ['#nutstats#', ['title' => 'NUT UPS statistics (NUT plugin)', 'owner' => 'NUT plugin', 'category' => 'checks', 'impact' => [], 'link' => null, 'light' => true]],
            // User Scripts (Squidly271/user.scripts, exec.php:152-159)
            ['#user\.scripts/startCustom\.php\s+(?:"([^"]+)"|\'([^\']+)\'|(.+?/script)(?=\s+(?:\d?>|&>|\|)|\s*$)|(\S+))#', ['title' => 'User script', 'owner' => 'User Scripts', 'category' => 'scripts', 'impact' => ['unknown'], 'link' => '/Settings/Userscripts', 'userScript' => true]],
            // Appdata Backup (Commifreak/unraid-appdata.backup, ABSettings.php:284-304)
            ['#appdata\.backup(\.beta)?/scripts/backup\.php#', ['title' => 'Appdata backup', 'owner' => 'Appdata Backup', 'category' => 'backup', 'impact' => ['stops_containers', 'pool_io', 'needs_array'], 'link' => '/Settings/AB.Main', 'appdata' => true]],
            // CA Auto Update Applications (exec.php:79-122)
            ['#ca\.update\.applications/scripts/updateDocker\.php#', ['title' => 'Docker auto update', 'owner' => 'Auto Update Applications', 'category' => 'update', 'impact' => ['stops_containers'], 'link' => '/Settings/AutoUpdateApps']],
            ['#ca\.update\.applications/scripts/updateApplications\.php#', ['title' => 'Plugin auto update', 'owner' => 'Auto Update Applications', 'category' => 'update', 'impact' => [], 'link' => '/Settings/AutoUpdateApps']],
            // Dynamix SSD Trim (unraid/dynamix ssd-trim, update.trim.php:21-25)
            ['#^/sbin/fstrim -a#', ['title' => 'TRIM (Dynamix SSD Trim)', 'owner' => 'Dynamix SSD Trim', 'category' => 'trim', 'impact' => ['pool_io'], 'link' => $sch]],
            // QNAP Hardware (luuvasara/unraid-qnap-hardware, scripts/qnaphw-apply writes the line while HISTORY=yes)
            ['#qnap-hardware/scripts/qnaphw-sample#', ['title' => 'QNAP Hardware: temperature history sample', 'owner' => 'QNAP Hardware', 'category' => 'checks', 'impact' => [], 'light' => true, 'link' => '/Settings/QnapHW',
                'description' => 'Records the temperature of each drive in the enclosure bays, as Unraid last read it (no drive is woken), and keeps the last 24 hours in RAM.']],
            // FolderView Plus (alexphillips-dev/FolderView-Plus, scripts/scheduled_backup.php -> runScheduledBackups())
            ['#folderview\.plus/scripts/scheduled_backup\.php#', ['title' => 'FolderView Plus: scheduled folder backup', 'owner' => 'FolderView Plus', 'category' => 'checks', 'impact' => [], 'light' => true, 'link' => null,
                'description' => 'Checks whether a scheduled backup of the Docker and VM folder layout is due; when it is and the folders or preferences changed, saves a backup file on the flash drive.']],
            // sysstat: sa1 collects system activity data for sar, sa2 writes the daily report
            ['#(^|/)sa1(\s|$)#', ['title' => 'System activity data (sysstat)', 'owner' => 'sysstat', 'category' => 'checks', 'impact' => [], 'light' => true, 'link' => null,
                'description' => 'Records CPU, memory, disk and network counters for the sar command; a short run that only reads counters.']],
            ['#(^|/)sa2(\s|$)#', ['title' => 'System activity daily report (sysstat)', 'owner' => 'sysstat', 'category' => 'checks', 'impact' => [], 'light' => true, 'link' => null,
                'description' => 'Writes the daily sar summary from the data sa1 recorded.']],
            // Multiple arrays plugin
            ['#multiarray/scripts/multiarray mover (\d+)#', ['title' => 'Mover, array %1$s', 'owner' => 'Multiple arrays', 'category' => 'mover', 'impact' => ['array_io', 'pool_io', 'wakes_disks', 'needs_array'], 'link' => '/Main']],
            ['#multiarray/scripts/multiarray monitor#', ['title' => 'Monitor, extra arrays', 'owner' => 'Multiple arrays', 'category' => 'checks', 'impact' => [], 'link' => '/Main', 'light' => true]],
        ];
        foreach ($rules as [$re, $job]) {
            if (!preg_match($re, $cmd, $m)) continue;
            if (str_contains($job['title'], '%1$s')) $job['title'] = sprintf($job['title'], $m[1]);
            if (!empty($job['userScript'])) $job = $this->userScriptJob($job, (string)(($m[1] ?? '') ?: ($m[2] ?? '') ?: ($m[3] ?? '') ?: ($m[4] ?? '')));
            if (!empty($job['poolJob'])) $job = $this->poolJob($job, $m[1], trim($m[2], '"\''), trim($m[3]));
            if (!empty($job['appdata'])) $job = $this->appdataJob($job, $cmd);
            unset($job['userScript'], $job['appdata'], $job['poolJob']);
            return $job;
        }
        return ['title' => self::cmdName($cmd), 'owner' => 'Other (from ' . ($plugin !== null ? "plugin folder $plugin" : $this->curFile) . ')', 'category' => 'other', 'impact' => ['unknown'], 'link' => null];
    }

    /** A cumulative check: the resume line starts a window that the matching pause line ends. */
    private function parityWindow(array $job): void
    {
        $pause = null;
        foreach ($this->flashLines as $text => $_) {
            if (str_contains($text, $job['parityWindowTo'])) { $pause = TtCron::splitLine($text); break; }
        }
        $to = $job['parityWindowTo'];
        unset($job['parityWindowTo']);
        $job['conditional'] = 'Runs only while a parity check is unfinished.';
        $job['duration'] = ['sec' => 3600, 'basis' => 'default', 'note' => 'pause time not found; assumed 1 hour'];
        if ($pause !== null && !isset($pause['error'])) {
            try {
                $r = TtCron::parse($job['schedule']['expr']); $p = TtCron::parse($pause['expr']);
                $rs = array_key_first($r['hour']) * 60 + array_key_first($r['min']);
                $ps = array_key_first($p['hour']) * 60 + array_key_first($p['min']);
                $d = ($ps - $rs + 1440) % 1440 ?: 1440;
                $job['duration'] = ['sec' => $d * 60, 'basis' => 'config', 'note' => sprintf('until the pause at %02d:%02d', intdiv($ps, 60), $ps % 60)];
            } catch (InvalidArgumentException $e) {
                // keep the default; the schedule's own error shows in the list
            }
        }
        $job['title'] = str_replace([': resume (cumulative)', ': resume (Parity Check Tuning)'], [', cumulative part', ', increment (Parity Check Tuning)'], $job['title']);
        $this->add($job);
    }

    /** Why Unraid's run-parts (/usr/bin/run-parts, 7.4.1) passes over a file in a cron.* folder, or null when it runs it:
     *  it runs regular files that are executable, skips the backup suffixes in its IGNORE_SUFFIXES, and, as it does not
     *  quote the name, a name with a space or tab fails its tests and never runs. */
    public static function runPartsSkips(string $f): ?string
    {
        $b = basename($f);
        if (preg_match('/\s/', $b)) return 'the name has a space in it';
        foreach (['~', '^', ',', '.bak', '.new', '.rpmsave', '.rpmorig', '.rpmnew', '.swp'] as $sfx) {
            if (strlen($b) > strlen($sfx) && str_ends_with($b, $sfx)) return "a name ending in $sfx is taken for a backup copy";
        }
        if (!is_file($f)) return 'not a regular file';
        if (!is_executable($f)) return 'not executable';
        return null;
    }

    private function runParts(string $dir, string $period, array $sched, array $source): void
    {
        $scripts = glob($this->p("$dir/*")) ?: [];
        $us = $this->json('/boot/config/plugins/user.scripts/schedule.json') ?? [];
        foreach ($scripts as $f) {
            $b = basename($f);
            $why = self::runPartsSkips($f);
            if ($why !== null) {
                $this->notes[] = "$dir/$b is left out: run-parts does not run it ($why).";
                continue;
            }
            $base = ['schedule' => $sched, 'command' => "$dir/$b", 'source' => $source + ['via' => "$dir/$b"]];
            if (preg_match('/^user\.script\.start\.(hourly|daily|weekly|monthly)\.sh$/', $b, $m)) {
                // User Scripts: startSchedule.php runs every script whose frequency matches (startSchedule.php:19-20)
                foreach ($us as $path => $e) {
                    if (!is_array($e) || ($e['frequency'] ?? '') !== $m[1]) continue;
                    $this->add($this->userScriptJob(['title' => 'User script', 'owner' => 'User Scripts', 'category' => 'scripts', 'impact' => ['unknown'], 'link' => '/Settings/Userscripts'], (string)$path) + $base);
                }
                continue;
            }
            if ($b === 'fix.common.problems.sh') {
                $this->add(['title' => 'Fix Common Problems scan', 'owner' => 'Fix Common Problems', 'category' => 'checks', 'impact' => [], 'link' => '/Settings/FixProblems'] + $base);
                continue;
            }
            if ($b === 'logrotate') {
                $this->add(['title' => 'Log rotation', 'owner' => 'Unraid', 'category' => 'checks', 'impact' => [], 'link' => null, 'light' => true] + $base);
                continue;
            }
            $this->add(['title' => $b, 'owner' => "Other (from $dir)", 'category' => 'other', 'impact' => ['unknown'], 'link' => null] + $base);
        }
    }

    /** A btrfs balance, btrfs scrub or zfs scrub the Device page scheduled: names the pool or disk and spells out its options.
     *  The scripts take "start <mountpoint or pool> [options]" (scripts/btrfs_balance, btrfs_scrub, zfs_scrub). */
    private function poolJob(array $job, string $script, string $target, string $opts): array
    {
        $zfs = $script === 'zfs_scrub';
        $name = $zfs ? $target : basename($target);   // /mnt/ssd -> ssd
        $disk = (bool)preg_match('/^disk\d+$/', $name);
        $what = $script === 'btrfs_balance' ? 'Balance' : 'Scrub';
        // the file system is the device's own (disks.ini, the pool's .cfg), never the one the cron line assumes
        $want = $zfs ? 'zfs' : 'btrfs';
        $fs = $this->fsOf($name, $disk);
        $job['title'] = $what . ', ' . ($disk ? "array disk $name" : "pool $name") . ($fs === $want ? " ($fs)" : '');
        $job['op'] = "$want " . strtolower($what);
        $job['pool'] = $name;
        $job['poolOp'] = $script === 'btrfs_balance' ? 'balance' : 'scrub';
        $job['link'] = '/Main/Device?name=' . rawurlencode($name);
        if ($disk) $job['impact'] = ['array_io', 'wakes_disks', 'needs_array'];
        if ($this->deviceGone($name, $disk)) { $job['poolGone'] = true; $job['link'] = null; }
        elseif ($fs !== null && $fs !== $want) { $job['poolGone'] = true; $job['link'] = null; $job['fsNow'] = $fs; }
        $job['fsWant'] = $want;
        $words = [];
        foreach (preg_split('/\s+/', $opts, -1, PREG_SPLIT_NO_EMPTY) as $o) {
            if (preg_match('/^-(d|m|s)usage=(\d+)$/', $o, $m)) $words[] = 'only ' . ['d' => 'data', 'm' => 'metadata', 's' => 'system'][$m[1]] . " blocks under $m[2]% full";
            elseif ($o === '--full-balance') $words[] = 'all blocks (a full balance)';
            elseif ($o === '-r') $words[] = 'read-only: reports errors without fixing them';
            elseif ($o === '-B') $words[] = 'runs in the foreground';
            elseif ($o === '-d') $words[] = 'statistics per device';
            else $words[] = $o;
        }
        if ($script === 'btrfs_balance' && !$words) $words[] = 'all blocks (a full balance)';
        $lead = ['btrfs_balance' => "Rewrites the blocks of $target to even out the space", 'btrfs_scrub' => "Reads all data and metadata of $target and checks it against its checksums",
            'zfs_scrub' => "Reads every block of the pool and checks it against its checksums, repairing from redundant copies"][$script];
        $job['description'] = $lead . ($words ? ': ' . implode(', ', $words) : '') . '.';
        if ($script === 'btrfs_scrub') $job['mount'] = $target;
        return $job;
    }

    private ?array $diskSlots = null;

    /** Slots of /var/local/emhttp/disks.ini: name => ['present' => not an empty slot (status DISK_NP), 'fs' => fsType,
     *  'size' => size in 1 KiB blocks, 0 when not given].
     *  null when the file is not there. A pool's first device has the pool's name. */
    private function slots(): ?array
    {
        if ($this->diskSlots === null) {
            $ini = $this->ini('/var/local/emhttp/disks.ini', true);
            $this->diskSlots = ['ok' => $ini !== null, 'list' => []];
            // emhttpd writes the sections quoted (["disk2"]), and INI_SCANNER_RAW keeps the quotes
            foreach ($ini ?? [] as $n => $d) if (is_array($d))
                $this->diskSlots['list'][trim((string)$n, '"')] = ['present' => !str_starts_with((string)($d['status'] ?? ''), 'DISK_NP'), 'fs' => self::fsWord((string)($d['fsType'] ?? '')),
                    'size' => is_numeric($d['size'] ?? null) ? (int)$d['size'] : 0];
        }
        return $this->diskSlots['ok'] ? $this->diskSlots['list'] : null;
    }

    /** "luks:btrfs" -> btrfs; empty or "auto" -> null (not known). */
    private static function fsWord(string $t): ?string
    {
        $t = strtolower(trim($t));
        if (str_starts_with($t, 'luks:')) $t = substr($t, 5);
        return preg_match('/^[a-z0-9]{2,12}$/', $t) && $t !== 'auto' ? $t : null;
    }

    /** The file system a pool or array disk has now: disks.ini fsType, for a pool else diskFsType in its .cfg; null when
     *  not known. */
    private function fsOf(string $name, bool $disk): ?string
    {
        $fs = $this->slots()[$name]['fs'] ?? null;
        if ($fs === null && !$disk && preg_match('/^[A-Za-z0-9_.-]{1,40}$/', $name) && in_array($name, $this->pools() ?? [], true)) {
            $fs = self::fsWord((string)($this->ini("/boot/config/pools/$name.cfg")['diskFsType'] ?? ''));
        }
        return $fs;
    }

    /** True only when the pool or array disk a scrub or balance names is known to be gone: a pool with no
     *  /boot/config/pools/<name>.cfg (emhttpd keeps one per pool since Unraid 6.9), an array disk with no slot in
     *  /var/local/emhttp/disks.ini or an empty one (status DISK_NP). When those files are not there it is not known,
     *  and the job stays. */
    private function deviceGone(string $name, bool $disk): bool
    {
        if (!$disk) {
            $pools = $this->pools();
            return $pools !== null && !in_array($name, $pools, true);
        }
        $slots = $this->slots();
        return $slots !== null && empty($slots[$name]['present']);
    }

    /** The array as disks.ini has it: the parity slots and data disks that hold a drive, and the size a check reads (the
     *  largest parity drive, else the largest data disk; 1 KiB blocks, the unit of parity-checks.log, 0 when not given).
     *  null when disks.ini is not there. */
    private function arrayDisks(): ?array
    {
        $slots = $this->slots();
        if ($slots === null) return null;
        $a = ['parity' => [], 'data' => [], 'size' => 0];
        foreach ($slots as $n => $d) {
            if (empty($d['present'])) continue;
            if (preg_match('/^parity\d*$/', $n)) $a['parity'][$n] = $d['size'];
            elseif (preg_match('/^disk\d+$/', $n)) $a['data'][$n] = $d['size'];
        }
        $a['size'] = (int)max([0, ...array_values($a['parity'] ?: $a['data'])]);
        return $a;
    }

    /** Unraid keeps the parity check schedule whatever the array holds (update.parity.php writes parity-check.cron, and
     *  the Scheduler hides its settings when there is no parity and no data disk: ParityCheck.page Cond). With no parity
     *  disk the check is a read-check of the array disks (ArrayOperation.page: "Check will start Read-Check of all array
     *  disks"); with no array disk at all it has no disk to read, so it is no job and nothing is drawn or counted for it.
     *  disks.ini not there: not known, left as it is. */
    private function parityWithoutParity(): void
    {
        $a = $this->arrayDisks();
        if ($a === null || $a['parity']) return;
        $gone = [];
        foreach ($this->jobs as $id => $j) {
            if ($j['category'] !== 'parity') continue;
            if (!$a['data']) {
                $gone[] = $j['source']['file'] . ($j['source']['line'] ? ':' . $j['source']['line'] : '');
                unset($this->jobs[$id]);
                continue;
            }
            $this->jobs[$id]['title'] = str_replace('Parity check', 'Read-check', $j['title']);
            $this->jobs[$id]['description'] = 'There is no parity disk, so this check is a read-check: it reads every array disk to find read errors (Main > Array Operation: "Check will start Read-Check of all array disks").';
        }
        if ($gone) $this->notes[] = 'No parity check is shown: this server has no parity disk and no array disk, so the parity check schedule ('
            . implode(', ', array_unique($gone)) . ') has no disk to read. Its overlaps, findings and plan moves are left out.';
    }

    /** The last btrfs scrub of a filesystem, from /var/lib/btrfs/scrub.status.<fsid> (btrfs-progs cmds/scrub.c: one line
     *  "<fsid>:<devid>|key:value|..." per device with duration, canceled, finished). The file is matched to the mount
     *  through /proc/mounts and the devices in /sys/fs/btrfs/<fsid>/devices; nothing is run. */
    private function btrfsScrubSeconds(string $mount): ?int
    {
        $dev = null;
        foreach (preg_split('/\R/', (string)$this->read('/proc/mounts')) as $l) {
            $f = preg_split('/\s+/', $l);
            if (($f[1] ?? '') === $mount && ($f[2] ?? '') === 'btrfs') { $dev = $f[0]; break; }
        }
        if ($dev === null) return null;
        $real = @realpath($this->p($dev));
        $names = array_unique([basename($dev), basename($real !== false ? $real : $dev)]);
        foreach (glob($this->p('/var/lib/btrfs/scrub.status.*')) ?: [] as $f) {
            $uuid = substr(basename($f), strlen('scrub.status.'));
            $members = @scandir($this->p("/sys/fs/btrfs/$uuid/devices")) ?: [];
            if (!array_intersect($names, $members)) continue;
            $sec = 0; $ok = false;
            foreach (preg_split('/\R/', (string)$this->readFile($f, basename($f))) as $l) {
                if (!str_contains($l, '|duration:')) continue;
                $kv = [];
                foreach (explode('|', $l) as $part) if (str_contains($part, ':') && !str_contains(explode(':', $part)[0], '-')) { [$k, $v] = explode(':', $part, 2); $kv[$k] = $v; }
                if (($kv['finished'] ?? '0') !== '1' || ($kv['canceled'] ?? '0') !== '0') return null;
                $sec = max($sec, (int)($kv['duration'] ?? 0)); $ok = true;
            }
            return $ok ? $sec : null;
        }
        return null;
    }

    private function userScriptJob(array $job, string $path): array
    {
        $dir = dirname($path);
        $name = self::clean($this->read("$dir/name"), 120) ?: self::clean(basename($dir), 120);
        $job['title'] = "User script: $name";
        $desc = self::clean($this->read("$dir/description"), 300);
        if ($desc !== '') $job['description'] = $desc;
        $job['script'] = $path;
        $job['logFolder'] = basename($dir);
        return $job;
    }

    /** Appdata Backup: which containers it stops and where it writes (ABSettings.php:46-67, ABHelper.php:176). */
    private function appdataJob(array $job, string $cmd): array
    {
        $beta = str_contains($cmd, 'appdata.backup.beta');
        // the released plugin keeps config.json in appdata.backup/; a beta build may keep its own in appdata.backup.beta/
        $cfg = ($beta ? $this->json('/boot/config/plugins/appdata.backup.beta/config.json') : null) ?? $this->json('/boot/config/plugins/appdata.backup/config.json');
        if ($beta) { $job['link'] = '/Settings/AB.Beta.Main'; $job['owner'] = 'Appdata Backup (beta)'; }
        if (str_contains($cmd, ' extra')) $job['title'] = 'Appdata backup, extra schedule';
        if ($cfg === null) return $job;
        // a container's own setting, or when it is empty the "defaults" block (ABSettings.php getContainerSpecificSettings);
        // a value of the wrong type counts as not set
        $def = is_array($cfg['defaults'] ?? null) ? $cfg['defaults'] : [];
        $str = fn($x) => is_string($x) ? $x : '';
        $val = fn(array $c, string $k) => $str($c[$k] ?? '') !== '' ? $str($c[$k]) : ($str($def[$k] ?? '') ?: 'no');
        $settings = array_filter(is_array($cfg['containerSettings'] ?? null) ? $cfg['containerSettings'] : [], 'is_array');
        // AB backs up the containers in Docker's list, not the names in its settings (backup.php getDockerContainers): a
        // name there whose container is gone is not stopped, and a container with no entry gets the defaults
        // (ABSettings.php getContainerSpecificSettings). It stops only one that is running and not paused (ABHelper.php
        // stopContainer). Without Docker's list the names in the settings are all there is.
        $docker = $this->containers();
        $names = $docker !== null ? array_map('strval', array_keys($docker)) : array_map('strval', array_keys($settings));
        // in the backup's own order (containerOrder), then the rest
        $order = array_values(array_filter(is_array($cfg['containerOrder'] ?? null) ? $cfg['containerOrder'] : [], fn($n) => is_string($n) && in_array($n, $names, true)));
        foreach ($names as $n) if (!in_array($n, $order, true)) $order[] = $n;
        $all = 0; $idle = 0; $stops = [];
        foreach ($order as $n) {
            $set = $settings[$n] ?? [];
            if ($docker === null) $all++;   // without Docker's list: every name it lists, as before
            if ($val($set, 'skip') === 'yes') continue;
            if ($docker !== null) $all++;
            if ($val($set, 'dontStop') === 'yes') continue;
            if ($docker !== null && ($docker[$n]['state'] ?? '') !== 'running') { $idle++; continue; }
            $name = self::clean($n, 64);
            if ($name !== '' && count($stops) < 500) $stops[] = $name;
        }
        $job['stopsAt'] = self::startTime($this->curExpr);
        $job['stops'] = $stops;
        $dest = self::clean($cfg['destination'] ?? '', 200);
        // what it reads (allowedSources, a list or one path per line; ABSettings.php default /mnt/user/appdata and
        // /mnt/cache/appdata) and where it writes, as pools and array disks; null when a share's settings are not found
        $src = $cfg['allowedSources'] ?? null;
        if (is_string($src)) $src = preg_split('/\R/', $src);
        $src = is_array($src) ? array_values(array_filter(array_map(fn($x) => is_string($x) ? trim($x) : '', $src), 'strlen')) : [];
        if (!$src) $src = ['/mnt/user/appdata', '/mnt/cache/appdata'];
        $sets = array_map(fn($x) => $this->storageOf($x), array_slice($src, 0, 50));
        if ($dest !== '') $sets[] = $this->storageOf($dest);
        $job['storage'] = $dest !== '' ? self::storageUnion($sets) : null;
        // a source or destination known to be on the array counts even when another one cannot be resolved
        $known = (bool)array_filter($sets, fn($x) => is_array($x) && !empty($x['array']));
        if ($job['storage'] !== null ? $job['storage']['array'] : ($known || (bool)preg_match('#^/mnt/(user|disk\d+|user0)(/|$)#', $dest))) { $job['impact'][] = 'array_io'; $job['impact'][] = 'wakes_disks'; }
        $method = ($cfg['backupMethod'] ?? null) === 'stopAll' ? 'all at once' : 'one after the other';
        $down = $method === 'all at once' ? 'they stay down until all of them are backed up' : 'each is down while it is backed up';
        $of = $docker !== null
            ? "the running ones of the $all containers it backs up" . ($idle ? ", as they run now; $idle that are not running now (created, exited or paused) are left as they are" : ', as they run now')
            : "of the $all it lists; Docker's list of containers could not be read, so a listed container that is gone or not running is counted too";
        $job['note'] = $stops
            ? TtAnalyse::stopsText($stops, $job['stopsAt']) . " ($of), $method; $down, so a container that restarts at this time is usually this job."
            : ($all ? "Stops none of the $all containers it backs up" . ($docker !== null ? ' (none of them runs now)' : '') . '.' : 'Stops the containers it backs up, one after the other or all at once.');
        if ($dest !== '') $job['note'] .= " Writes to $dest.";
        if ($job['storage'] !== null) $job['note'] .= ' Reads and writes ' . self::storageWords($job['storage']) . '.';
        return $job;
    }

    /** HH:MM when a cron schedule starts at one time of day, else null. */
    private static function startTime(string $expr): ?string
    {
        try { $p = TtCron::parse($expr); } catch (InvalidArgumentException $e) { return null; }
        if (count($p['hour']) !== 1 || count($p['min']) !== 1) return null;
        return sprintf('%02d:%02d', array_key_first($p['hour']), array_key_first($p['min']));
    }

    /** User Scripts at array start, array stop and first array start (event/disks_mounted, event/stopping_svcs). */
    private function userScriptEvents(): void
    {
        if (!$this->installed('user.scripts')) return;   // its event hooks come with the plugin
        $us = $this->json('/boot/config/plugins/user.scripts/schedule.json');
        if ($us === null) return;
        $words = ['start' => 'when the array starts', 'stop' => 'when the array stops', 'boot' => 'at the first array start after boot'];
        foreach ($us as $path => $e) {
            $f = is_array($e) ? ($e['frequency'] ?? '') : '';
            if (!is_string($f) || !isset($words[$f])) continue;
            $job = $this->userScriptJob(['title' => 'User script', 'owner' => 'User Scripts', 'category' => 'scripts', 'impact' => ['unknown'], 'link' => '/Settings/Userscripts'], (string)$path);
            $job['schedule'] = ['type' => 'event', 'event' => $f, 'text' => $words[$f]];
            $job['source'] = ['file' => '/boot/config/plugins/user.scripts/schedule.json', 'line' => null];
            $job['command'] = (string)$path;
            $this->add($job);
        }
    }

    /** Programs that run all the time and act on their own timer. */
    private function daemons(): void
    {
        // Dynamix S3 Sleep (unraid/dynamix s3-sleep: default.cfg, SleepSettings.page:111)
        $s3 = $this->ini('/boot/config/plugins/dynamix.s3.sleep/dynamix.s3.sleep.cfg');
        if ($s3 !== null && $this->installed('dynamix.s3.sleep') && ($s3['service'] ?? '0') !== '0') {
            $hours = array_filter(array_map('trim', explode(',', (string)($s3['stopHour'] ?? ''))), 'strlen');
            $days = array_filter(array_map('trim', explode(',', (string)($s3['stopDay'] ?? ''))), 'strlen');
            $what = ($s3['service'] ?? '') === '2' ? 'shuts the server down' : 'puts the server to sleep';
            $this->add(['title' => 'S3 Sleep', 'owner' => 'Dynamix S3 Sleep', 'category' => 'sleep', 'impact' => [], 'link' => '/Settings/SleepSettings',
                'schedule' => ['type' => 'daemon', 'text' => "$what when the drives it watches have been idle; not on excluded hours or days"],
                'sleep' => ['service' => (string)($s3['service'] ?? ''), 'stopHour' => array_map('intval', $hours), 'stopDay' => array_map('intval', $days)],
                'source' => ['file' => '/boot/config/plugins/dynamix.s3.sleep/dynamix.s3.sleep.cfg', 'line' => null], 'command' => 's3_sleep']);
        }
        // Dynamix System Autofan (autofan:294, sleep $INTERVAL*60)
        foreach (glob($this->p('/boot/config/plugins/dynamix.system.autofan/dynamix.system.autofan*.cfg')) ?: [] as $f) {
            if (!$this->installed('dynamix.system.autofan')) break;
            $c = $this->ini(substr($f, strlen($this->root))) ?? [];
            if (($c['service'] ?? '0') !== '1') continue;
            $iv = max(1, (int)($c['interval'] ?? 5));
            $this->add(['title' => 'Auto fan control' . (basename($f) === 'dynamix.system.autofan.cfg' ? '' : ' (' . basename($f, '.cfg') . ')'), 'owner' => 'Dynamix System Autofan', 'category' => 'checks', 'impact' => [], 'light' => true,
                'link' => '/Settings/FanSettings', 'schedule' => ['type' => 'daemon', 'text' => "checks the disk temperatures every $iv minutes"],
                'source' => ['file' => substr($f, strlen($this->root)), 'line' => null], 'command' => 'autofan']);
        }
    }

    /** Pairs of jobs that run the same command from two different crontab files or .cron files (ex. a plugin's own
     *  line and a copy in the user crontab): crond starts each line on its own, so the job runs twice. */
    private function duplicates(): array
    {
        $seen = []; $out = [];
        foreach ($this->jobs as $id => $j) {
            if (($j['schedule']['type'] ?? '') !== 'cron' || isset($j['source']['via']) || !isset($j['source']['live'])) continue;
            $k = self::norm(preg_replace('/^(root|nobody)\s+/', '', (string)$j['command']));
            $where = preg_replace('/:\d+$/', '', (string)$j['source']['live']);   // the crontab it is in, not the .cron file it matches
            foreach ($seen[$k] ?? [] as [$id2, $where2]) if ($where2 !== $where) { $out[] = [$id2, $id]; continue 2; }
            $seen[$k][] = [$id, $where];
        }
        return $out;
    }

    /** Mover Tuning's "Let scheduled mover run during a parity check / rebuild" (key parity) and the forced move's
     *  forceParity, read as its parse_plugin_cfg() does: the saved cfg over the plugin's default.cfg (default "no").
     *  ca.mover.tuning mover.php:344 skips a scheduled run while var.ini mdResync > 0 (:110-115); before 2026.11.05a it
     *  tested mdResyncPos, which stays set while a check is paused (commit e4f9034). Below Unraid 7.2.1 the plugin puts its
     *  own script in place of /usr/local/sbin/mover (keeping mover.old, ca.mover.tuning.plg:782-799), so Unraid's mover
     *  line obeys the same setting. Nothing is run. */
    private function moverTuning(): ?array
    {
        if (!$this->installed('ca.mover.tuning')) return null;
        $def = $this->ini('/usr/local/emhttp/plugins/ca.mover.tuning/default.cfg') ?? [];
        $cfg = ($this->ini('/boot/config/plugins/ca.mover.tuning/ca.mover.tuning.cfg') ?? []) + $def;
        $plg = $this->read('/var/log/plugins/ca.mover.tuning.plg') ?: $this->read('/boot/config/plugins/ca.mover.tuning.plg');
        $ver = $plg !== null && preg_match('/<!ENTITY\s+version\s+"([^"]+)"/', $plg, $m) ? $m[1] : null;
        $mt = ['parity' => isset($cfg['parity']) ? (string)$cfg['parity'] : null, 'forceParity' => isset($cfg['forceParity']) ? (string)$cfg['forceParity'] : null,
            'version' => $ver, 'pausedCounts' => $ver !== null ? strcmp($ver, '2026.11.05a') < 0 : null,
            'replacesMover' => is_file($this->p('/usr/local/sbin/mover.old')),
            // "Only move if above this threshold of used Primary (cache) space" (Mover.tuning.page, default.cfg 85); 0 moves at every run
            'threshold' => isset($cfg['movingThreshold']) && is_numeric($cfg['movingThreshold']) ? max(0, min(100, (int)$cfg['movingThreshold'])) : null];
        foreach ($this->jobs as &$j) {
            if ($j['category'] !== 'mover') continue;
            $tuned = $j['owner'] === 'Mover Tuning' || ($j['owner'] === 'Unraid' && $mt['replacesMover']);
            if ($tuned && !str_contains($j['title'], 'forced') && $mt['threshold'] > 0) {
                $j['threshold'] = $mt['threshold'];
                $j['conditional'] = "Moves files only when a pool is more than {$mt['threshold']} % full (Mover Tuning: \"Only move if above this threshold of used Primary (cache) space\"; a share can set its own); most runs find nothing to move and touch no array disk.";
            }
            $key = null;
            if ($j['owner'] === 'Mover Tuning') $key = str_contains($j['title'], 'forced') ? 'forceParity' : 'parity';
            elseif ($j['owner'] === 'Unraid' && $mt['replacesMover']) $key = 'parity';
            if ($key === null || $mt[$key] !== 'no') continue;
            $j['skipsDuringCheck'] = ['setting' => $key === 'parity' ? 'Let scheduled mover run during a parity check / rebuild' : 'Allow force mover schedule to run during a parity check/rebuild',
                'pausedCounts' => $mt['pausedCounts']];
        }
        unset($j);
        return $mt;
    }

    /* ---------- context ---------- */

    private function context(): array
    {
        $varIni = $this->ini('/var/local/emhttp/var.ini');
        $var = $varIni ?? [];
        $disk = $this->ini('/boot/config/disk.cfg') ?? [];
        $tz = @readlink($this->p('/etc/localtime'));
        return [
            'startArray' => (string)($var['startArray'] ?? $disk['startArray'] ?? 'yes'),
            'spindownDelay' => (string)($var['spindownDelay'] ?? $disk['spindownDelay'] ?? '0'),
            'mdState' => (string)($var['mdState'] ?? ''),
            'sbSynced' => (int)($var['sbSynced'] ?? 0),
            // a check (or other array operation) that is running or paused: mdResyncPos is where it is, mdResyncSize where it
            // ends, both in 1 KiB blocks; mdResync is 0 while it is paused. null when var.ini does not say.
            'resync' => is_numeric($var['mdResyncPos'] ?? null) ? ['pos' => (int)$var['mdResyncPos'], 'size' => (int)($var['mdResyncSize'] ?? 0), 'running' => (int)($var['mdResync'] ?? 0) > 0] : null,
            'timeZone' => (string)($var['timeZone'] ?? ($tz ? substr($tz, strlen('/usr/share/zoneinfo/')) : date_default_timezone_get())),
        ];
    }

    /* ---------- durations ---------- */

    /** How long each job takes: from the server's own history where it has one, else a stated default. */
    private function durations(array $ctx): void
    {
        $parity = $this->parityHistory();
        $mover = $this->syslogPairs('/ move: mover: started$/', '/ move: mover: finished$/');
        $docker = $this->syslogPairs('/Docker Auto Update: Community Applications Docker Autoupdate running/', '/Docker Auto Update: Community Applications Docker Autoupdate finished/');
        foreach ($this->jobs as &$j) {
            if (($j['schedule']['guard']['kind'] ?? '') === 'every7') $j['schedule']['every7Base'] = $ctx['sbSynced'] ?: null;
            if (isset($j['duration'])) continue;
            if (!empty($j['light'])) { $j['duration'] = ['sec' => 60, 'basis' => 'default', 'note' => 'a short check; counted as 1 minute']; continue; }
            switch ($j['category']) {
                case 'parity':
                    $j['duration'] = $parity ?? $this->paritySizeEstimate();
                    break;
                case 'mover':
                    $j['duration'] = $mover !== null && $j['owner'] === 'Unraid'
                        ? $mover
                        : ['sec' => 3600, 'basis' => 'default', 'note' => ($j['owner'] === 'Unraid' ? 'no finished mover run in the system log' : 'no run history is read for this mover') . '; assumed 1 hour (a mover run takes as long as there is data on the cache to move)'];
                    break;
                case 'backup':
                    $j['duration'] = $this->appdataDuration() ?? ['sec' => 3600, 'basis' => 'default', 'note' => 'no finished backup in its log; assumed 1 hour'];
                    break;
                case 'update':
                    $j['duration'] = ($j['title'] === 'Docker auto update' ? $docker : null) ?? ['sec' => 900, 'basis' => 'default', 'note' => 'no run in the system log; assumed 15 minutes'];
                    break;
                case 'pool':
                    $m = !empty($j['mount']) ? $this->btrfsScrubSeconds($j['mount']) : null;
                    $j['duration'] = $m !== null
                        ? ['sec' => max(60, $m), 'basis' => 'history', 'samples' => 1, 'note' => 'the last finished scrub of this pool (/var/lib/btrfs/scrub.status)']
                        : ['sec' => 7200, 'basis' => 'default', 'note' => (str_starts_with($j['title'], 'Balance') ? 'a balance leaves no run time on the server' : 'no finished scrub on record for this pool') . '; assumed 2 hours (it takes as long as there is data to read or move)'];
                    break;
                case 'trim':
                    $j['duration'] = ['sec' => 600, 'basis' => 'default', 'note' => 'TRIM leaves no start and end in the log; assumed 10 minutes'];
                    break;
                case 'scripts':
                    $j['duration'] = $this->userScriptDuration($j) ?? ['sec' => 900, 'basis' => 'default', 'note' => 'no finished run in its log; assumed 15 minutes'];
                    break;
                case 'checks':
                    $j['duration'] = ['sec' => 300, 'basis' => 'default', 'note' => 'assumed 5 minutes'];
                    break;
                default:
                    $j['duration'] = ['sec' => 900, 'basis' => 'unknown', 'note' => 'what this job does is not known here; assumed 15 minutes'];
            }
        }
        unset($j);
        $this->capParity();
        $this->parityWindowDays($ctx['resync']);
    }

    /** A check that pauses (cumulative, or Parity Check Tuning increments) only runs until the pause time. */
    private function capParity(): void
    {
        $pauseAt = null; $by = '';
        foreach ($this->jobs as $j) {
            if (empty($j['conditional']) || $j['category'] !== 'parity' || ($j['duration']['basis'] ?? '') !== 'config') continue;
            try { $r = TtCron::parse($j['schedule']['expr']); } catch (InvalidArgumentException $e) { continue; }
            $pauseAt = (array_key_first($r['hour']) * 60 + array_key_first($r['min']) + intdiv($j['duration']['sec'], 60)) % 1440;
            // who pauses it: Parity Check Tuning's increments, or Unraid's own cumulative check (Settings > Scheduler)
            $by = $j['owner'] === 'Parity Check Tuning' ? 'Parity Check Tuning' : 'the cumulative parity check setting';
        }
        if ($pauseAt === null) return;
        foreach ($this->jobs as &$j) {
            if ($j['category'] !== 'parity' || !empty($j['conditional']) || ($j['schedule']['type'] ?? '') !== 'cron') continue;
            try { $r = TtCron::parse($j['schedule']['expr']); } catch (InvalidArgumentException $e) { continue; }
            $start = array_key_first($r['hour']) * 60 + array_key_first($r['min']);
            $until = (($pauseAt - $start + 1440) % 1440 ?: 1440) * 60;
            if ($until < $j['duration']['sec']) {
                $j['duration']['total'] = $j['duration']['sec'];   // the whole check, for the Plan tab's count of days
                $j['duration']['note'] .= sprintf('; it pauses at %02d:%02d (%s), so this is the length of its first part and it goes on in the next windows', intdiv($pauseAt, 60), $pauseAt % 60, $by);
                $j['duration']['sec'] = $until;
            }
        }
        unset($j);
    }

    /** A cumulative check's resume line (or Parity Check Tuning's) is in the crontab every day, but it only resumes a check
     *  that is unfinished. So its window is drawn and counted only on the days a check can be unfinished: after each
     *  scheduled start, until the check's whole length (measured, else estimated) is used up in the windows, and, when
     *  var.ini says one is unfinished now (mdResyncPos > 0, running or paused), from today until what is left is used up.
     *  With var.ini read, starts before now count only through mdResyncPos (a check that is done is done); without it
     *  (not known) the days after starts of the last 62 days count too.
     *  An every-7th-day guard counts from the start of the check it resumes (sbSynced): from each scheduled start for
     *  the checks to come, from the sbSynced in var.ini for the check unfinished now. The dates kept are then the whole
     *  answer (TtCron::every7Ok does not apply the guard again). */
    private function parityWindowDays(?array $resync): void
    {
        $checks = array_filter($this->jobs, fn($j) => $j['category'] === 'parity' && empty($j['conditional']) && ($j['schedule']['type'] ?? '') === 'cron');
        foreach ($this->jobs as &$w) {
            if ($w['category'] !== 'parity' || empty($w['conditional']) || ($w['schedule']['type'] ?? '') !== 'cron') continue;
            try { $wp = TtCron::parse($w['schedule']['expr']); } catch (InvalidArgumentException $e) { continue; }
            $len = max(60, (int)$w['duration']['sec']);
            $g = $w['schedule']['guard'] ?? null; $base = $w['schedule']['every7Base'] ?? null;
            $dates = []; $times = [];
            // the resume times from $from on, one window each, until $left seconds are used up; $b is the start of the
            // check (sbSynced) the every-7th-day guard counts from. For the check unfinished now ($fromNow), what is left
            // is counted from now: a window open now has only the rest of it to work in.
            $use = function (int $from, int $left, ?int $b, bool $fromNow = false) use ($wp, $len, $g, &$dates, &$times) {
                foreach (TtCron::expand($wp, $from, $from + 92 * 86400, 400, $g, $b) as $t) {
                    if ($left <= 0) break;
                    $dates[date('Y-m-d', $t)] = true;
                    $times[$t] = true;
                    $left -= $fromNow ? max(0, min($len, $t + $len - $this->now)) : $len;
                }
            };
            $whole = null;
            foreach ($checks as $c) {
                try { $cp = TtCron::parse($c['schedule']['expr']); } catch (InvalidArgumentException $e) { continue; }
                $first = max(60, (int)$c['duration']['sec']); $total = (int)($c['duration']['total'] ?? $first);
                $whole ??= $total;
                if ($total <= $first) continue;   // done in its first part, before the pause
                // a check to come sets sbSynced as crond starts it, about START_DELAY into its minute
                foreach (TtCron::expand($cp, $resync !== null ? $this->now : $this->now - 62 * 86400, $this->now + 400 * 86400, 500, $c['schedule']['guard'] ?? null, $c['schedule']['every7Base'] ?? null) as $s)
                    $use($s + $first, $total - $first, $s + TtCron::START_DELAY);
            }
            $now = '';
            if (($resync['pos'] ?? 0) > 0) {
                $whole ??= ($this->parityHistory() ?? $this->paritySizeEstimate())['sec'];
                $done = $resync['size'] > 0 ? min(1, $resync['pos'] / $resync['size']) : 0;
                $use($this->now - $len, max(60, (int)round($whole * (1 - $done))), $base, true);
                $now = ' A check is unfinished now (' . ($resync['size'] > 0 ? (int)floor($done * 100) . ' % done, ' : '') . ($resync['running'] ? 'running' : 'paused') . '), so the windows from today on until it is done are counted too.';
            }
            $w['schedule']['guard'] = ['kind' => 'dates', 'dates' => $dates, 'times' => $times, 'inner' => $g];
            $w['conditional'] = 'Runs only while a parity check is unfinished: it is drawn and counted on the days after each scheduled check until the check\'s length is used up, not every day.' . $now;
        }
        unset($w);
    }

    /** Median of the last 5 finished parity checks in /boot/config/parity-checks.log (status 0, action "check") on the
     *  parity size the array has now: field 7 is the size the check read (1 KiB blocks, like disks.ini), and a check of a
     *  smaller parity drive took less time. Field 2 is the time it ran, pauses not counted. Rows without a size (before
     *  Unraid 6.10) are left out when the size now is known. */
    private function parityHistory(): ?array
    {
        $t = $this->read('/boot/config/parity-checks.log', true);
        if ($t === null) return null;
        $size = $this->arrayDisks()['size'] ?? 0;
        $d = []; $other = 0;
        foreach (preg_split('/\R/', trim($t)) as $row) {
            $f = explode('|', $row);
            if (count($f) < 6) continue;
            if ((string)$f[3] !== '0' || !str_starts_with(trim($f[5]), 'check') || (int)$f[1] <= 0) continue;
            if ($size > 0 && (int)trim($f[6] ?? '0') !== $size) { $other++; continue; }
            $d[] = (int)$f[1];
        }
        if (!$d) return null;
        $d = array_slice($d, -5);
        return ['sec' => self::median($d), 'basis' => 'history', 'samples' => count($d),
            'note' => ($size > 0 ? (count($d) > 1 ? 'median of the last ' . count($d) . ' finished checks' : 'the one finished check') . sprintf(' of the %.1f TB drive size it has now', $size * 1024 / 1e12)
                : 'median of the last ' . count($d) . ' finished check' . (count($d) > 1 ? 's' : '')) . ' in parity-checks.log, pauses not counted'
                . ($other ? "; $other finished check" . ($other > 1 ? 's' : '') . ' of another size left out' : '')];
    }

    /** No history: the largest parity drive read at an assumed 150 MB/s. */
    private function paritySizeEstimate(): array
    {
        $a = $this->arrayDisks();
        $size = $a['size'] ?? 0;
        if ($size > 0) {
            $sec = (int)round($size * 1024 / 150e6);
            return ['sec' => max(3600, $sec), 'basis' => 'estimate', 'note' => sprintf('no finished check of this size in the history; %.1f TB %s at an assumed 150 MB/s', $size * 1024 / 1e12, $a['parity'] ? 'parity drive' : 'array disk')];
        }
        return ['sec' => 12 * 3600, 'basis' => 'default', 'note' => 'no history and no parity drive size; assumed 12 hours'];
    }

    /** Durations between a start line and the next end line in the system log; median of the last 5. */
    private function syslogPairs(string $start, string $end): ?array
    {
        $lines = $this->syslogLines();
        $d = []; $s = null;
        foreach ($lines as $l) {
            if (preg_match($start, $l)) { $s = self::syslogTime($l); continue; }
            if ($s !== null && preg_match($end, $l)) {
                $e = self::syslogTime($l);
                if ($e !== null && $e >= $s) $d[] = $e - $s;
                $s = null;
            }
        }
        if (!$d) return null;
        $d = array_slice($d, -5);
        return ['sec' => max(60, self::median($d)), 'basis' => 'history', 'samples' => count($d),
            'note' => 'median of the last ' . count($d) . ' run' . (count($d) > 1 ? 's' : '') . ' in the system log'];
    }

    private function syslogLines(): array
    {
        if ($this->syslog !== null) return $this->syslog;
        $this->syslog = [];
        foreach (['/var/log/syslog.1', '/var/log/syslog'] as $f) {
            $p = $this->p($f);
            if (!is_file($p) || !is_readable($p)) continue;
            $size = filesize($p);
            $h = fopen($p, 'r');
            if ($h === false) continue;
            if ($size > 8 << 20) fseek($h, $size - (8 << 20));   // the last 8 MB is plenty for run times
            while (($l = fgets($h, 8192)) !== false) {   // a line longer than this is not a mover or update line
                if (str_contains($l, 'move: mover: ') || str_contains($l, 'Docker Auto')) $this->syslog[] = rtrim($l);
            }
            fclose($h);
        }
        return $this->syslog;
    }

    /** "Nov 12 01:21:51 host ..." -> unix time, in the year that keeps it in the past. */
    private static function syslogTime(string $l): ?int
    {
        if (!preg_match('/^([A-Z][a-z]{2})\s+(\d+) (\d\d:\d\d:\d\d)/', $l, $m)) return null;
        $t = strtotime("$m[1] $m[2] " . date('Y') . " $m[3]");
        if ($t === false) return null;
        if ($t > time() + 86400) $t = strtotime("$m[1] $m[2] " . (date('Y') - 1) . " $m[3]");
        return $t ?: null;
    }

    /** Appdata Backup's log of its last run: "[d.m.Y H:i:s]" lines from "WELCOME" to "DONE!" (backup.php:36, :371). */
    private function appdataDuration(): ?array
    {
        $t = $this->read('/tmp/appdata.backup/ab.log', true);
        if ($t === null) return null;
        $s = $e = null;
        foreach (preg_split('/\R/', $t) as $l) {
            if (!preg_match('/^\[(\d\d)\.(\d\d)\.(\d{4}) (\d\d:\d\d:\d\d)\]/', $l, $m)) continue;
            $ts = strtotime("$m[3]-$m[2]-$m[1] $m[4]");
            if (str_contains($l, 'WELCOME TO APPDATA.BACKUP')) { $s = $ts; $e = null; }
            if (str_contains($l, 'DONE! Thanks for using this plugin') && $s !== null) $e = $ts;
        }
        if ($s === null || $e === null) return null;
        return ['sec' => max(60, $e - $s), 'basis' => 'history', 'samples' => 1, 'note' => 'the last run in /tmp/appdata.backup/ab.log'];
    }

    /** User Scripts' run log: "Script Starting <M d, Y  H:i.s>" ... "Script Finished ..." (startBackground.php:17, :26). */
    private function userScriptDuration(array $j): ?array
    {
        if (empty($j['logFolder'])) return null;
        $t = $this->read('/tmp/user.scripts/tmpScripts/' . $j['logFolder'] . '/log.txt', true);
        if ($t === null) return null;
        $d = []; $s = null;
        foreach (preg_split('/\R/', $t) as $l) {
            if (preg_match('/^Script (Starting|Finished) ([A-Z][a-z]{2} \d\d, \d{4})\s+(\d\d:\d\d)\.(\d\d)/', $l, $m)) {
                $ts = strtotime("$m[2] $m[3]:$m[4]");
                if ($m[1] === 'Starting') $s = $ts;
                elseif ($s !== null && $ts >= $s) { $d[] = $ts - $s; $s = null; }
            }
        }
        if (!$d) return null;
        $d = array_slice($d, -5);
        return ['sec' => max(60, self::median($d)), 'basis' => 'history', 'samples' => count($d), 'note' => 'from the script\'s run log since the last boot'];
    }

    /** A short name for an unknown command: the script it runs, not the interpreter or a user field.
     *  ex. "root /usr/local/bin/php /x/scripts/backup.php >/dev/null" -> "backup.php". */
    private static function cmdName(string $cmd): string
    {
        $c = preg_replace('/\s*(\d?>|&>|\|).*$/s', '', $cmd);
        $w = preg_split('/\s+/', trim((string)$c), -1, PREG_SPLIT_NO_EMPTY);
        foreach ($w as $i => $x) {
            if (in_array($x, ['root', 'nobody', 'nice', 'ionice', 'sudo'], true) || preg_match('/^-/', $x)) continue;
            if (preg_match('#(^|/)(php|bash|sh|python3?|perl|env)$#', $x)) continue;
            $name = str_contains($x, '/') ? basename($x) : mb_strimwidth($x, 0, 60, '...');
            // what it acts on: the first path (its last part), else the first word that is not an option
            $arg = null; $word = null;
            foreach (array_slice($w, $i + 1) as $a) {
                $a = trim($a, '"\'');
                if ($a === '' || $a[0] === '-') continue;
                if (str_contains($a, '/')) { $arg = basename(rtrim($a, '/')); break; }
                $word ??= $a;
            }
            $arg ??= $word;
            return $arg !== null && $arg !== '' ? mb_strimwidth("$name $arg", 0, 80, '...') : $name;
        }
        return self::shortCmd($cmd);
    }

    private static function median(array $v): int
    {
        sort($v);
        $n = count($v);
        return (int)($n % 2 ? $v[intdiv($n, 2)] : ($v[$n / 2 - 1] + $v[$n / 2]) / 2);
    }

    private static function shortCmd(string $cmd): string
    {
        $c = preg_replace('/\s*(\d?>|&>|\|)\s*.*$/', '', $cmd);
        return mb_strimwidth(trim($c) !== '' ? trim($c) : trim($cmd), 0, 80, '...');
    }

    private function add(array $job): void
    {
        $job['impact'] = array_values(array_unique($job['impact'] ?? []));
        // every text that can come from a file: no control characters, bounded length
        foreach (['title' => 160, 'owner' => 160, 'description' => 300, 'note' => 1200, 'command' => 500, 'pool' => 64, 'mount' => 200, 'script' => 300] as $k => $max) {
            if (isset($job[$k])) $job[$k] = self::clean($job[$k], $max);
        }
        foreach (['file', 'via', 'live'] as $k) if (isset($job['source'][$k])) $job['source'][$k] = self::clean($job['source'][$k], 300);
        $base = preg_replace('/[^a-z0-9]+/', '-', strtolower($job['title']));
        $id = trim($base, '-');
        for ($i = 2; isset($this->jobs[$id]); $i++) $id = trim($base, '-') . "-$i";
        $job['id'] = $id;
        $this->jobs[$id] = $job;
    }
}
