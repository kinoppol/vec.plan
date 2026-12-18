<?php
declare(strict_types=1);

/**
 * "Update the system" from git: git fetch + reset --hard to the upstream branch (never pull, so never a merge conflict).
 * Files that must survive (config/config.php, config/oa.local.php, storage/, uploads/) are git-ignored, so reset leaves them alone.
 * Every git argv is fixed here and run as an array through proc_open (no shell): nothing from the user reaches the command.
 * Turn it off with 'self_update' => false in config/config.php.
 */
class SelfUpdate
{
    private string $root;

    public function __construct()
    {
        $this->root = APP_ROOT;
    }

    /** Why the button cannot work here (then the page shows manual commands instead), or null. */
    public function unavailable(): ?string
    {
        if (((app_config() ?? [])['self_update'] ?? true) === false) return 'ปิดการอัปเดตผ่านหน้าเว็บไว้ใน config/config.php (self_update => false)';
        if (!is_dir($this->root . '/.git')) return 'ระบบไม่ได้ติดตั้งด้วย git clone (ไม่พบโฟลเดอร์ .git)';
        if (!function_exists('proc_open')) return 'proc_open ถูกปิดใน php.ini (disable_functions) ของเว็บเซิร์ฟเวอร์';
        $v = $this->git(['--version'], 15);
        if ($v['code'] !== 0) return 'ไม่พบคำสั่ง git ใน PATH ของบัญชีที่เว็บเซิร์ฟเวอร์ใช้';
        return null;
    }

    /** Files the web account cannot write (git would fail half-way), with the chown command that fixes it. Linux only. */
    public function permissionProblem(): ?array
    {
        if (DIRECTORY_SEPARATOR === '\\' || !function_exists('posix_geteuid')) return null;
        $uid = posix_geteuid();
        $bad = [];
        $it = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            fn($f) => !in_array($f->getFilename(), ['backups', 'logs', 'uploads', 'node_modules'], true)
        ), RecursiveIteratorIterator::SELF_FIRST);
        foreach ($it as $f) {
            if (@fileowner($f->getPathname()) !== $uid) {
                $bad[] = substr($f->getPathname(), strlen($this->root) + 1);
                if (count($bad) >= 10) break;
            }
        }
        if (!$bad) return null;
        $user = function_exists('posix_getpwuid') ? (posix_getpwuid($uid)['name'] ?? (string)$uid) : (string)$uid;
        return ['user' => $user, 'files' => $bad, 'fix' => 'sudo chown -R ' . $user . ':' . $user . ' ' . $this->root];
    }

    /** Current version, branch → upstream and tracked files changed on the server (they will be overwritten). No network. */
    public function status(): array
    {
        $head = $this->git(['log', '-1', '--format=%h%x09%cI%x09%s'], 15);
        [$hash, $date, $subject] = array_pad(explode("\t", trim($head['out']), 3), 3, '');
        $branch = trim($this->git(['rev-parse', '--abbrev-ref', 'HEAD'], 15)['out']);
        $changed = array_values(array_filter(array_map('rtrim', explode("\n", $this->git(['status', '--porcelain', '--untracked-files=no'], 30)['out']))));
        return ['hash' => $hash, 'date' => $date, 'subject' => $subject, 'branch' => $branch, 'upstream' => $this->upstream(), 'changed' => $changed];
    }

    /** Fetches, then lists the commits not yet installed. */
    public function check(): array
    {
        $f = $this->fetch();
        if (!$f['ok']) return $f + ['commits' => []];
        $log = $this->git(['log', '--format=%h%x09%cI%x09%an%x09%s', 'HEAD..' . $this->upstream()], 30);
        $commits = [];
        foreach (array_filter(explode("\n", trim($log['out']))) as $line) {
            [$h, $d, $a, $s] = array_pad(explode("\t", $line, 4), 4, '');
            $commits[] = ['hash' => $h, 'date' => $d, 'author' => $a, 'subject' => $s];
        }
        return ['ok' => true, 'commits' => $commits, 'output' => $f['output']];
    }

    /** fetch → reset --hard upstream → opcache_reset. */
    public function update(): array
    {
        $before = trim($this->git(['rev-parse', '--short', 'HEAD'], 15)['out']);
        $f = $this->fetch();
        if (!$f['ok']) return $f;
        $r = $this->git(['reset', '--hard', $this->upstream()], 120);
        $output = $f['output'] . "\n" . $r['out'];
        if ($r['code'] !== 0) return ['ok' => false, 'message' => $this->explain($r['out']), 'output' => $output];
        if (function_exists('opcache_reset')) @opcache_reset();
        $after = trim($this->git(['rev-parse', '--short', 'HEAD'], 15)['out']);
        return ['ok' => true, 'from' => $before, 'to' => $after, 'output' => $output];
    }

    private function upstream(): string
    {
        $u = $this->git(['rev-parse', '--abbrev-ref', '--symbolic-full-name', '@{u}'], 15);
        return $u['code'] === 0 && trim($u['out']) !== '' ? trim($u['out']) : 'origin/main';
    }

    /** git fetch, retried on DNS failures only; errors translated into advice. */
    private function fetch(): array
    {
        for ($i = 1; ; $i++) {
            $r = $this->git(['fetch', '--prune', 'origin'], 120);
            if ($r['code'] === 0) return ['ok' => true, 'output' => $r['out']];
            if ($i >= 3 || stripos($r['out'], 'Could not resolve host') === false) {
                return ['ok' => false, 'message' => $this->explain($r['out'], $r['timeout']), 'output' => $r['out']];
            }
            sleep(2);
        }
    }

    private function explain(string $out, bool $timeout = false): string
    {
        if ($timeout) return 'git ใช้เวลานานเกินกำหนด (เครือข่ายช้าหรือเชื่อมต่อ remote ไม่ได้)';
        $map = [
            'Could not resolve host' => 'แปลงชื่อเซิร์ฟเวอร์ git ไม่ได้ (DNS) ตรวจ /etc/resolv.conf และการออกเน็ตของเว็บเซิร์ฟเวอร์',
            'could not read Username' => 'ไม่มีสิทธิ์อ่าน repo (repo ส่วนตัว) ตั้ง deploy key แบบ read-only ให้บัญชีเว็บเซิร์ฟเวอร์',
            'Permission denied (publickey)' => 'ไม่มีสิทธิ์อ่าน repo ผ่าน SSH ตั้ง deploy key แบบ read-only ให้บัญชีเว็บเซิร์ฟเวอร์',
            'Permission denied' => 'บัญชีเว็บเซิร์ฟเวอร์เขียนไฟล์ในโปรเจกต์ไม่ได้ (เช่น .git/FETCH_HEAD) ให้ chown โฟลเดอร์โปรเจกต์เป็นของบัญชีเว็บ',
            'index.lock' => 'มี git อีกโปรเซสทำงานอยู่ (.git/index.lock) รอสักครู่แล้วลองใหม่',
            'dubious ownership' => 'เจ้าของไฟล์ไม่ตรงกับบัญชีที่รัน git ให้ chown โฟลเดอร์โปรเจกต์เป็นของบัญชีเว็บ',
        ];
        foreach ($map as $needle => $msg) if (stripos($out, $needle) !== false) return $msg;
        return 'git ทำงานไม่สำเร็จ ดูรายละเอียดในผลลัพธ์ของ git';
    }

    /** @return array{code:int,out:string,timeout:bool} */
    private function git(array $args, int $timeout): array
    {
        $home = getenv('HOME');
        return self::run(
            array_merge(['git', '-c', 'safe.directory=' . $this->root, '-c', 'core.quotepath=off'], $args),
            $timeout, $this->root,
            ['GIT_TERMINAL_PROMPT' => '0', 'HOME' => $home !== false && $home !== '' && is_writable($home) ? $home : $this->root . '/storage/logs', 'LC_ALL' => 'C']
        );
    }

    /** Runs argv directly (no shell) with a timeout; stdout+stderr go to a temp file. */
    private static function run(array $argv, int $timeout, string $cwd, array $env): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'upd');
        $proc = @proc_open($argv, [0 => ['pipe', 'r'], 1 => ['file', $tmp, 'w'], 2 => ['redirect', 1]], $pipes, $cwd, array_merge(getenv(), $env));
        if (!is_resource($proc)) { @unlink($tmp); return ['code' => -1, 'out' => 'start failed', 'timeout' => false]; }
        fclose($pipes[0]);
        $deadline = microtime(true) + $timeout;
        $exit = -1;
        $timedOut = false;
        while (true) {
            $st = proc_get_status($proc);
            if (!$st['running']) { $exit = (int)$st['exitcode']; break; }
            if (microtime(true) > $deadline) { $timedOut = true; proc_terminate($proc); break; }
            usleep(50000);
        }
        proc_close($proc);
        $out = (string)@file_get_contents($tmp);
        @unlink($tmp);
        return ['code' => $timedOut ? -1 : $exit, 'out' => $out, 'timeout' => $timedOut];
    }
}
