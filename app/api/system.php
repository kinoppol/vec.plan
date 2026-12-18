<?php
declare(strict_types=1);

// System tools: database migrations, backups, environment info (system admin), audit log (scoped per institution),
// and switching a single-institution system to multi-institution mode.

function sys_admin(): array
{
    return require_system_admin();
}

function migrator(): Migrator
{
    return new Migrator(db());
}

function migration_name(array $b): string
{
    $name = (string)($b['name'] ?? '');
    if (!preg_match('/^\d{4}_\d{2}_\d{2}_\d{6}_[a-z0-9_]+\.(sql|php)$/', $name)) fail('ชื่อ migration ไม่ถูกต้อง');
    return $name;
}

function maybe_backup(array $b, string $label): ?array
{
    if (empty($b['backup'])) return null;
    return Backup::create(db(), $label);
}

return [
    'GET migrations' => function () {
        sys_admin();
        $m = migrator();
        $list = $m->status();
        return [
            'migrations' => $list,
            'pending' => count(array_filter($list, fn($x) => !$x['applied'])),
            'writable' => is_writable(MIGRATIONS_DIR),
            'directory' => 'migrations/',
        ];
    },

    'GET migration_source' => function () {
        sys_admin();
        $name = migration_name($_GET);
        try {
            return ['name' => $name, 'source' => migrator()->source($name)];
        } catch (RuntimeException $e) {
            fail($e->getMessage(), 404);
        }
    },

    'POST migrate' => function () {
        $u = sys_admin();
        $b = body();
        $only = !empty($b['name']) ? migration_name($b) : null;
        $backup = maybe_backup($b, 'before_migrate');
        try {
            $results = migrator()->migrate((int)$u['id'], $only);
        } catch (RuntimeException $e) {
            fail($e->getMessage());
        }
        audit('migration.run', 'migration', null, null, ['only' => $only, 'results' => $results, 'backup' => $backup['file'] ?? null]);
        $failed = array_filter($results, fn($r) => !$r['ok']);
        return ['ok' => !$failed, 'results' => $results, 'backup' => $backup];
    },

    'POST rollback' => function () {
        sys_admin();
        $b = body();
        $only = !empty($b['name']) ? migration_name($b) : null;
        $backup = maybe_backup($b, 'before_rollback');
        try {
            $results = migrator()->rollback($only);
        } catch (RuntimeException $e) {
            fail($e->getMessage());
        }
        audit('migration.rollback', 'migration', null, null, ['only' => $only, 'results' => $results, 'backup' => $backup['file'] ?? null]);
        $failed = array_filter($results, fn($r) => !$r['ok']);
        return ['ok' => !$failed, 'results' => $results, 'backup' => $backup];
    },

    'POST mark' => function () {
        $u = sys_admin();
        $b = body();
        $name = migration_name($b);
        try {
            if (!empty($b['applied'])) migrator()->markApplied($name, (int)$u['id']);
            else migrator()->markPending($name);
        } catch (RuntimeException $e) {
            fail($e->getMessage());
        }
        audit('migration.mark', 'migration', null, null, ['name' => $name, 'applied' => !empty($b['applied'])]);
        return ['ok' => true];
    },

    'POST create_migration' => function () {
        sys_admin();
        $b = body();
        try {
            $name = migrator()->create((string)($b['slug'] ?? ''), (string)($b['description'] ?? ''), (string)($b['up'] ?? ''), (string)($b['down'] ?? ''));
        } catch (RuntimeException $e) {
            fail($e->getMessage());
        }
        audit('migration.create', 'migration', null, null, ['name' => $name]);
        return ['ok' => true, 'name' => $name];
    },

    'GET backups' => function () {
        sys_admin();
        // Fiscal years that can be backed up on their own, grouped by institution.
        $years = db()->query('SELECT f.id, f.year_be, f.status, i.id AS institution_id, i.code AS institution_code, i.name AS institution_name
            FROM fiscal_years f JOIN institutions i ON i.id = f.institution_id ORDER BY i.name, i.id, f.year_be DESC')->fetchAll();
        return ['backups' => Backup::list(), 'writable' => is_dir(BACKUP_DIR) && is_writable(BACKUP_DIR), 'fiscal_years' => $years];
    },

    // Body: {} = whole database, or {fiscal_year_ids: [...]} = only those years of one institution.
    'POST backup' => function () {
        sys_admin();
        $ids = (array)(body()['fiscal_year_ids'] ?? []);
        try {
            $r = $ids ? Backup::create(db(), 'fy', $ids) : Backup::create(db(), 'manual');
        } catch (RuntimeException $e) {
            fail($e->getMessage());
        }
        audit('backup.create', 'backup', null, null, $r + ['fiscal_year_ids' => array_map('intval', $ids)]);
        return ['ok' => true] + $r;
    },

    'GET backup_download' => function () {
        sys_admin();
        try {
            $path = Backup::path((string)($_GET['file'] ?? ''));
        } catch (RuntimeException $e) {
            fail($e->getMessage(), 404);
        }
        audit('backup.download', 'backup', null, null, ['file' => basename($path)]);
        header('Content-Type: application/gzip');
        header('Content-Length: ' . filesize($path));
        header('Content-Disposition: attachment; filename="' . basename($path) . '"');
        readfile($path);
        exit;
    },

    'POST backup_delete' => function () {
        sys_admin();
        try {
            $path = Backup::path((string)(body()['file'] ?? ''));
        } catch (RuntimeException $e) {
            fail($e->getMessage(), 404);
        }
        unlink($path);
        audit('backup.delete', 'backup', null, null, ['file' => basename($path)]);
        return ['ok' => true];
    },

    'GET audit' => function () {
        // The central admin sees every institution; an institution admin sees only their own.
        $u = require_login();
        $where = ['1 = 1'];
        $params = [];
        if (is_super_admin($u)) {
            if (!empty($_GET['institution_id'])) { $where[] = 'a.institution_id = ?'; $params[] = (int)$_GET['institution_id']; }
        } else {
            require_institution();
            if (!has_role('admin', null, $u)) fail('ไม่มีสิทธิ์ดำเนินการนี้', 403);
            $where[] = 'a.institution_id = ?';
            $params[] = $u['institution_id'];
        }
        if (!empty($_GET['action'])) { $where[] = 'a.action LIKE ?'; $params[] = $_GET['action'] . '%'; }
        if (!empty($_GET['user_id'])) { $where[] = 'a.user_id = ?'; $params[] = (int)$_GET['user_id']; }
        if (!empty($_GET['subject_type'])) { $where[] = 'a.subject_type = ?'; $params[] = (string)$_GET['subject_type']; }
        $page = max(1, (int)($_GET['page'] ?? 1));
        $st = db()->prepare('SELECT COUNT(*) FROM audit_logs a WHERE ' . implode(' AND ', $where));
        $st->execute($params);
        $total = (int)$st->fetchColumn();
        $st = db()->prepare('SELECT a.*, u.name AS user_name, u.username, i.name AS institution_name FROM audit_logs a
            LEFT JOIN users u ON u.id = a.user_id LEFT JOIN institutions i ON i.id = a.institution_id
            WHERE ' . implode(' AND ', $where) . ' ORDER BY a.id DESC LIMIT 100 OFFSET ' . (($page - 1) * 100));
        $st->execute($params);
        return ['rows' => $st->fetchAll(), 'total' => $total, 'page' => $page];
    },

    /**
     * Switch a single-institution system to multi-institution mode. The admin who does it becomes the
     * central admin (no institution); the existing data stays as the first institution.
     */
    'POST enable_multi' => function () {
        $u = require_system_admin();
        if (is_multi()) fail('ระบบเปิดใช้งานแบบหลายสถานศึกษาอยู่แล้ว');
        $b = body();
        $st = db()->prepare('SELECT password_hash FROM users WHERE id = ?');
        $st->execute([$u['id']]);
        if (!password_verify((string)($b['password'] ?? ''), (string)$st->fetchColumn())) fail('รหัสผ่านไม่ถูกต้อง');
        $systemName = trim((string)($b['system_name'] ?? '')) ?: 'ระบบแผนงานและงบประมาณสถานศึกษา';
        $instId = (int)$u['institution_id'];
        return tx(function (PDO $pdo) use ($u, $systemName, $instId) {
            set_setting('tenancy_mode', 'multi', 0);
            set_setting('system_name', mb_substr($systemName, 0, 200), 0);
            audit('system.enable_multi', 'institution', $instId, null, ['system_name' => $systemName, 'central_admin' => $u['username']]);
            $pdo->prepare('DELETE FROM role_assignments WHERE user_id = ?')->execute([$u['id']]);
            $pdo->prepare('UPDATE users SET institution_id = NULL, position_title = ? WHERE id = ?')->execute(['ผู้ดูแลระบบกลาง', $u['id']]);
            $pdo->prepare("INSERT INTO role_assignments (user_id, role, org_unit_id, fiscal_year_id) VALUES (?, 'super_admin', NULL, NULL)")->execute([$u['id']]);
            $st = $pdo->prepare("SELECT COUNT(DISTINCT u.id) FROM users u JOIN role_assignments r ON r.user_id = u.id AND r.role = 'admin' WHERE u.institution_id = ? AND u.active = 1");
            $st->execute([$instId]);
            return ['ok' => true, 'institution_has_admin' => (int)$st->fetchColumn() > 0];
        });
    },

    'GET login_methods' => function () {
        sys_admin();
        return ['login_methods' => login_methods()];
    },

    'POST login_methods' => function () {
        sys_admin();
        $m = (string)(body()['login_methods'] ?? '');
        if (!in_array($m, LOGIN_METHODS, true)) fail('วิธีเข้าสู่ระบบไม่ถูกต้อง');
        $before = login_methods();
        set_setting('login_methods', $m, 0);
        audit('settings.login_methods', 'settings', null, ['login_methods' => $before], ['login_methods' => $m]);
        return ['ok' => true, 'login_methods' => $m];
    },

    // RVC-ONE client secret: write-only from the page (never returned), stored encrypted.
    'GET oa_secret' => function () {
        sys_admin();
        $c = RvcOne::config();
        return ['client_id' => $c['client_id'], 'redirect_uri' => $c['redirect_uri'], 'source' => RvcOne::secretSource()];
    },

    'POST oa_secret' => function () {
        sys_admin();
        $secret = trim((string)(body()['secret'] ?? ''));
        if (mb_strlen($secret) > 255 || preg_match('/\s/', $secret)) fail('client secret ไม่ถูกต้อง');
        $before = RvcOne::secretSource();
        RvcOne::saveSecret($secret);
        audit('settings.oa_client_secret', 'settings', null, ['set' => $before === 'form'], ['set' => $secret !== '']);
        return ['ok' => true, 'source' => RvcOne::secretSource()];
    },

    'POST oa_test' => function () {
        sys_admin();
        session_write_close();
        return RvcOne::testConnection();
    },

    'GET info' => function () {
        sys_admin();
        $pdo = db();
        return [
            'app_version' => APP_VERSION,
            'php_version' => PHP_VERSION,
            'db_version' => $pdo->query('SELECT VERSION()')->fetchColumn(),
            'db_name' => $pdo->query('SELECT DATABASE()')->fetchColumn(),
            'db_size_mb' => round((float)$pdo->query('SELECT SUM(data_length + index_length) / 1048576 FROM information_schema.TABLES WHERE table_schema = DATABASE()')->fetchColumn(), 2),
            'installed' => is_file(LOCK_FILE) ? json_decode((string)file_get_contents(LOCK_FILE), true) : null,
            'extensions' => array_map(fn($e) => ['name' => $e, 'ok' => extension_loaded($e)], REQUIRED_EXTENSIONS),
            'upload_max_filesize' => ini_get('upload_max_filesize'),
        ];
    },

    // ---------------------------------------------------------------- self-update from git (system admin only)
    'GET update_status' => function () {
        sys_admin();
        $s = new SelfUpdate();
        if ($why = $s->unavailable()) return ['available' => false, 'reason' => $why, 'version' => APP_VERSION];
        $st = db()->prepare("SELECT a.created_at, a.after, u.name AS user_name FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id
            WHERE a.action = 'system.self_update' ORDER BY a.id DESC LIMIT 10");
        $st->execute();
        return ['available' => true, 'version' => APP_VERSION, 'status' => $s->status(), 'permission' => $s->permissionProblem(), 'history' => $st->fetchAll()];
    },

    'POST update_check' => function () {
        sys_admin();
        @set_time_limit(180);
        session_write_close();   // don't block the admin's other tabs while git talks to the remote
        $s = new SelfUpdate();
        if ($why = $s->unavailable()) fail($why);
        if ($p = $s->permissionProblem()) fail('บัญชี ' . $p['user'] . ' เขียนไฟล์ของระบบได้ไม่ครบ แก้ด้วย: ' . $p['fix']);
        return $s->check();
    },

    'POST update_run' => function () {
        $u = sys_admin();
        @set_time_limit(300);
        session_write_close();
        $s = new SelfUpdate();
        if ($why = $s->unavailable()) fail($why);
        if ($p = $s->permissionProblem()) fail('บัญชี ' . $p['user'] . ' เขียนไฟล์ของระบบได้ไม่ครบ แก้ด้วย: ' . $p['fix']);
        $r = $s->update();
        $migrations = null;
        if ($r['ok']) {
            try {
                $migrations = migrator()->migrate((int)$u['id']);
            } catch (Throwable $e) {
                $migrations = [['name' => '-', 'ok' => false, 'error' => $e->getMessage()]];
            }
        }
        audit('system.self_update', 'system', null, null, ['ok' => $r['ok'], 'from' => $r['from'] ?? null, 'to' => $r['to'] ?? null,
            'message' => $r['message'] ?? null, 'migrations' => $migrations, 'output' => mb_substr((string)$r['output'], 0, 4000)]);
        return $r + ['migrations' => $migrations];
    },
];
