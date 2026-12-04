<?php
declare(strict_types=1);

$base = dirname(__DIR__, 2);
$errors = [];
$done = false;
$successMessage = '';
$checks = [
    'PHP 8.1+' => version_compare(PHP_VERSION, '8.1.0', '>='),
    'PDO MySQL' => extension_loaded('pdo_mysql'),
    'OpenSSL' => extension_loaded('openssl'),
    'cURL' => extension_loaded('curl'),
    'JSON' => extension_loaded('json'),
    'storage writable' => is_dir($base . '/storage') ? is_writable($base . '/storage') : is_writable($base),
];

function installer_table_exists(PDO $pdo, string $table): bool {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
    $stmt->execute([$table]);
    return (int)$stmt->fetchColumn() > 0;
}

function installer_column_exists(PDO $pdo, string $table, string $column): bool {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?');
    $stmt->execute([$table, $column]);
    return (int)$stmt->fetchColumn() > 0;
}

function installer_add_column(PDO $pdo, string $table, string $column, string $definition): void {
    // Table/column/definition are internal hard-coded installer values, not user input.
    if (installer_table_exists($pdo, $table) && !installer_column_exists($pdo, $table, $column)) {
        $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
    }
}

function installer_create_schema_tables(PDO $pdo, string $schemaPath): void {
    $schema = file_get_contents($schemaPath);
    if ($schema === false) {
        throw new RuntimeException('File database/schema.sql tidak dapat dibaca.');
    }
    // Run CREATE TABLE IF NOT EXISTS only. In particular, skip the legacy
    // unconditional ALTER TABLE ... ADD CONSTRAINT statement so an existing
    // database is never stopped by a duplicate foreign key.
    $statements = array_filter(array_map('trim', explode(';', $schema)));
    foreach ($statements as $sql) {
        if (preg_match('/^CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+/i', $sql)) {
            $pdo->exec($sql);
        }
    }
}

function installer_upgrade_compatible_schema(PDO $pdo): void {
    // Additive, idempotent compatibility updates only. Existing rows are never
    // deleted, replaced, truncated, or re-imported.
    $columns = [
        'users' => [
            'email' => 'VARCHAR(190) NULL',
            'is_active' => 'TINYINT(1) NOT NULL DEFAULT 1',
            'last_login_at' => 'DATETIME NULL',
        ],
        'routers' => [
            'identity' => 'VARCHAR(120) NULL',
            'connection_type' => "ENUM('public','vpn') NOT NULL DEFAULT 'vpn'",
            'api_port' => 'INT NOT NULL DEFAULT 8728',
            'timeout_seconds' => 'INT NOT NULL DEFAULT 5',
            'acs_server_id' => 'BIGINT UNSIGNED NULL',
            'location' => 'VARCHAR(190) NULL',
            'status' => "ENUM('unknown','online','offline') NOT NULL DEFAULT 'unknown'",
            'last_seen_at' => 'DATETIME NULL',
        ],
        'genieacs_servers' => [
            'username' => 'VARCHAR(120) NULL',
            'password_enc' => 'TEXT NULL',
            'api_path' => "VARCHAR(190) NOT NULL DEFAULT '/devices/'",
            'is_active' => 'TINYINT(1) NOT NULL DEFAULT 1',
        ],
        'technicians' => [
            'user_id' => 'BIGINT UNSIGNED NULL',
            'area' => 'VARCHAR(120) NULL',
            'is_active' => 'TINYINT(1) NOT NULL DEFAULT 1',
        ],
        'shortcuts' => [
            'logo_path' => 'VARCHAR(255) NULL',
        ],
        'tickets' => [
            'phone' => 'VARCHAR(30) NULL',
            'address' => 'TEXT NULL',
            'router_id' => 'BIGINT UNSIGNED NULL',
            'technician_id' => 'BIGINT UNSIGNED NULL',
            'status' => "ENUM('open','assigned','on_progress','resolved','closed') NOT NULL DEFAULT 'open'",
            'updated_at' => 'DATETIME NULL',
            'ticket_type' => "ENUM('personal','massal','infrastruktur','instalasi') NOT NULL DEFAULT 'personal'",
            'area_id' => 'BIGINT UNSIGNED NULL',
            'assigned_by' => 'BIGINT UNSIGNED NULL',
            'token_hash' => 'CHAR(64) NULL',
            'token_expires_at' => 'DATETIME NULL',
            'started_at' => 'DATETIME NULL',
            'resolved_at' => 'DATETIME NULL',
        ],
    ];
    foreach ($columns as $table => $defs) {
        foreach ($defs as $column => $definition) {
            installer_add_column($pdo, $table, $column, $definition);
        }
    }

    // Tables used by Technician and Work Order modules in later releases.
    $pdo->exec("CREATE TABLE IF NOT EXISTS technician_work_areas (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        technician_id BIGINT UNSIGNED NOT NULL,
        area_name VARCHAR(190) NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_technician_area (technician_id, area_name),
        CONSTRAINT fk_technician_work_area FOREIGN KEY (technician_id) REFERENCES technicians(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS service_areas (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        area_name VARCHAR(190) NOT NULL UNIQUE,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS ticket_reports (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        ticket_id BIGINT UNSIGNED NOT NULL,
        technician_id BIGINT UNSIGNED NOT NULL,
        completion_note TEXT NOT NULL,
        completed_at DATETIME NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE,
        FOREIGN KEY (technician_id) REFERENCES technicians(id) ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS ticket_photos (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        report_id BIGINT UNSIGNED NOT NULL,
        file_path VARCHAR(255) NOT NULL,
        original_name VARCHAR(255) NULL,
        mime_type VARCHAR(100) NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (report_id) REFERENCES ticket_reports(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Ensure router-to-ACS relation exists, without duplicating an existing FK.
    if (installer_table_exists($pdo, 'routers') && installer_table_exists($pdo, 'genieacs_servers')
        && installer_column_exists($pdo, 'routers', 'acs_server_id')) {
        $fk = $pdo->prepare("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'routers'
              AND COLUMN_NAME = 'acs_server_id' AND REFERENCED_TABLE_NAME = 'genieacs_servers'");
        $fk->execute();
        if ((int)$fk->fetchColumn() === 0) {
            $pdo->exec("ALTER TABLE routers ADD CONSTRAINT fk_router_acs FOREIGN KEY (acs_server_id)
                REFERENCES genieacs_servers(id) ON DELETE SET NULL");
        }
    }

    // Preserve legacy technician.area values and map only matching router locations.
    if (installer_table_exists($pdo, 'technicians') && installer_table_exists($pdo, 'routers')
        && installer_column_exists($pdo, 'technicians', 'area') && installer_column_exists($pdo, 'routers', 'location')) {
        $pdo->exec("INSERT IGNORE INTO technician_work_areas (technician_id, area_name)
            SELECT DISTINCT t.id, TRIM(t.area)
            FROM technicians t INNER JOIN routers r ON TRIM(r.location) = TRIM(t.area)
            WHERE TRIM(COALESCE(t.area, '')) <> '' AND TRIM(COALESCE(r.location, '')) <> ''");
    }
}

function installer_database_table_count(PDO $pdo): int {
    return (int)$pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($checks as $name => $ok) {
        if (!$ok) $errors[] = $name . ' belum tersedia.';
    }

    $mode = (($_POST['database_mode'] ?? 'existing') === 'new') ? 'new' : 'existing';
    $host = trim((string)($_POST['host'] ?? '127.0.0.1'));
    $port = (int)($_POST['port'] ?? 3306);
    $db = trim((string)($_POST['database'] ?? ''));
    $user = trim((string)($_POST['db_user'] ?? ''));
    $pass = (string)($_POST['db_pass'] ?? '');
    $admin = trim((string)($_POST['admin_name'] ?? ''));
    $username = trim((string)($_POST['admin_user'] ?? ''));
    $pw = (string)($_POST['admin_pass'] ?? '');
    $previousKey = trim((string)($_POST['previous_app_key'] ?? ''));

    if ($host === '' || $port < 1 || $port > 65535 || !preg_match('/^[A-Za-z0-9_]+$/', $db) || $user === '') {
        $errors[] = 'Host, port, nama database (huruf/angka/underscore), dan username database wajib diisi dengan benar.';
    }

    if (!$errors) {
        try {
            if ($mode === 'new') {
                $pdo = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $pass, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                ]);
                $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$db}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
                $pdo->exec("USE `{$db}`");
                if (installer_database_table_count($pdo) > 0) {
                    throw new RuntimeException('Database yang dipilih sudah berisi tabel. Pilih mode Database Lama agar data tidak tertimpa, atau gunakan database kosong untuk instalasi baru.');
                }
            } else {
                // Existing mode never creates or drops the database.
                $pdo = new PDO("mysql:host={$host};port={$port};dbname={$db};charset=utf8mb4", $user, $pass, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                ]);
                if (!installer_table_exists($pdo, 'users') || !installer_table_exists($pdo, 'routers')) {
                    throw new RuntimeException('Database lama tidak dikenali sebagai database NOC Monitor. Tabel users dan routers harus sudah ada. Tidak ada data yang diubah.');
                }
            }

            installer_create_schema_tables($pdo, $base . '/database/schema.sql');
            installer_upgrade_compatible_schema($pdo);

            if (!installer_table_exists($pdo, 'users')) {
                throw new RuntimeException('Tabel users tidak ditemukan setelah pemeriksaan skema.');
            }
            $userCount = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
            $adminCreated = false;
            if ($userCount === 0) {
                $pwLength = function_exists('mb_strlen') ? mb_strlen($pw, 'UTF-8') : strlen($pw);
                if ($admin === '' || $username === '' || $pwLength < 4) {
                    throw new RuntimeException('Database belum memiliki akun. Isi nama, username, dan password Super Administrator minimal 4 karakter.');
                }
                $q = $pdo->prepare('INSERT INTO users(name, username, password_hash, role) VALUES(?,?,?,?)');
                $q->execute([$admin, $username, password_hash($pw, PASSWORD_DEFAULT), 'superadmin']);
                $adminCreated = true;
            }

            $storage = $base . '/storage';
            if (!is_dir($storage) && !mkdir($storage, 0750, true) && !is_dir($storage)) {
                throw new RuntimeException('Folder storage tidak dapat dibuat.');
            }
            $keyPath = $storage . '/app.key';
            if ($mode === 'existing') {
                // Existing encrypted RouterOS/GenieACS/WhatsApp secrets depend on this key.
                if (is_file($keyPath)) {
                    $appKey = trim((string)file_get_contents($keyPath));
                } elseif ($previousKey !== '') {
                    $appKey = $previousKey;
                } else {
                    throw new RuntimeException('File storage/app.key lama tidak ditemukan. Pulihkan file app.key dari backup instalasi lama atau tempel isi kunci lama pada kolom Kunci Enkripsi Lama. Installer sengaja tidak membuat kunci baru agar password router/ACS terenkripsi tidak rusak.');
                }
                if (strlen($appKey) < 32) {
                    throw new RuntimeException('Kunci enkripsi lama tidak valid (minimal 32 karakter).');
                }
                if (!is_file($keyPath) && file_put_contents($keyPath, $appKey . "\n", LOCK_EX) === false) {
                    throw new RuntimeException('Kunci enkripsi lama gagal disimpan ke storage/app.key.');
                }
            } else {
                $appKey = bin2hex(random_bytes(32));
                if (file_put_contents($keyPath, $appKey . "\n", LOCK_EX) === false) {
                    throw new RuntimeException('Kunci enkripsi aplikasi gagal disimpan.');
                }
            }

            $dbConfig = [
                'host' => $host,
                'port' => $port,
                'database' => $db,
                'username' => $user,
                'password' => $pass,
                'charset' => 'utf8mb4',
            ];
            $configData = "<?php\nreturn " . var_export($dbConfig, true) . ";\n";
            if (file_put_contents($storage . '/database.php', $configData, LOCK_EX) === false) {
                throw new RuntimeException('Konfigurasi database gagal disimpan.');
            }
            if (file_put_contents($storage . '/installed.lock', date(DATE_ATOM), LOCK_EX) === false) {
                throw new RuntimeException('Penanda instalasi gagal disimpan.');
            }

            $done = true;
            if ($mode === 'existing') {
                $successMessage = $adminCreated
                    ? 'Database lama berhasil digunakan. Data lama dipertahankan dan akun Super Administrator baru dibuat karena tabel users sebelumnya kosong.'
                    : 'Database lama berhasil digunakan. Semua akun dan data lama dipertahankan. Login menggunakan akun administrator yang sudah ada.';
            } else {
                $successMessage = 'Database baru berhasil dibuat dan akun Super Administrator berhasil disiapkan.';
            }
        } catch (Throwable $e) {
            $errors[] = 'Instalasi gagal: ' . $e->getMessage();
        }
    }
}

$currentKeyAvailable = is_file($base . '/storage/app.key');
?><!doctype html>
<html lang="id">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Installer · MikroTik NOC</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="../assets/app.css" rel="stylesheet">
</head>
<body class="login-bg">
<div class="login-card" style="width:min(720px,calc(100% - 24px))">
<div class="brand-mark">N</div>
<h3 class="fw-bold mt-3">MikroTik NOC Installer</h3>
<p class="text-secondary">Instalasi baru atau pasang ulang menggunakan database yang sudah ada.</p>
<?php if ($done): ?>
<div class="alert alert-success"><?=htmlspecialchars($successMessage, ENT_QUOTES, 'UTF-8')?></div>
<a class="btn btn-primary w-100" href="../login.php">Buka Login</a>
<?php else: ?>
<?php if ($errors): ?><div class="alert alert-danger"><ul class="mb-0"><?php foreach ($errors as $error): ?><li><?=htmlspecialchars($error, ENT_QUOTES, 'UTF-8')?></li><?php endforeach ?></ul></div><?php endif ?>
<h6>1. Pemeriksaan Server</h6>
<ul class="list-group mb-4"><?php foreach ($checks as $name => $ok): ?><li class="list-group-item d-flex justify-content-between"><?=htmlspecialchars($name)?><b class="<?=$ok ? 'text-success' : 'text-danger'?>"><?=$ok ? 'OK' : 'Gagal'?></b></li><?php endforeach ?></ul>
<form method="post" autocomplete="off">
<h6>2. Pilih Mode Database</h6>
<div class="border rounded p-3 mb-3">
<div class="form-check mb-2">
<input class="form-check-input" type="radio" name="database_mode" id="modeExisting" value="existing" <?=($_POST['database_mode'] ?? 'existing') === 'existing' ? 'checked' : ''?>>
<label class="form-check-label fw-semibold" for="modeExisting">Gunakan database lama (disarankan untuk install ulang)</label>
<div class="form-text">Data pelanggan, router, GenieACS, tiket, administrator, dan pengaturan yang sudah ada tidak dihapus. Installer hanya menambahkan tabel/kolom yang belum tersedia.</div>
</div>
<div class="form-check">
<input class="form-check-input" type="radio" name="database_mode" id="modeNew" value="new" <?=($_POST['database_mode'] ?? '') === 'new' ? 'checked' : ''?>>
<label class="form-check-label fw-semibold" for="modeNew">Buat database baru</label>
<div class="form-text">Hanya dapat dipakai dengan database kosong. Database berisi tabel akan ditolak.</div>
</div>
</div>
<h6>3. Koneksi Database</h6>
<div class="row g-2 mb-3">
<div class="col-md-6"><label class="form-label">DB Host</label><input class="form-control" name="host" placeholder="127.0.0.1" value="<?=htmlspecialchars($_POST['host'] ?? '127.0.0.1', ENT_QUOTES, 'UTF-8')?>" required></div>
<div class="col-md-6"><label class="form-label">DB Port</label><input class="form-control" name="port" type="number" value="<?=htmlspecialchars((string)($_POST['port'] ?? '3306'), ENT_QUOTES, 'UTF-8')?>" required></div>
<div class="col-md-6"><label class="form-label">Nama database</label><input class="form-control" name="database" placeholder="mikrotik_noc" value="<?=htmlspecialchars($_POST['database'] ?? '', ENT_QUOTES, 'UTF-8')?>" required></div>
<div class="col-md-6"><label class="form-label">Database username</label><input class="form-control" name="db_user" placeholder="Username database" value="<?=htmlspecialchars($_POST['db_user'] ?? '', ENT_QUOTES, 'UTF-8')?>" required></div>
<div class="col-12"><label class="form-label">Database password</label><input class="form-control" name="db_pass" type="password" autocomplete="new-password" placeholder="Password database"></div>
</div>
<div class="alert alert-warning small">Penting: untuk mode database lama, jangan kosongkan/ubah isi database. Buat backup database dan folder <code>storage</code> sebelum melanjutkan.</div>
<div class="mb-3" id="oldKeyWrap">
<label class="form-label">Kunci Enkripsi Lama (hanya jika file storage/app.key tidak tersedia)</label>
<input class="form-control" name="previous_app_key" type="password" autocomplete="off" placeholder="Tempel isi app.key lama bila diminta">
<div class="form-text">Status file kunci saat ini: <strong><?=$currentKeyAvailable ? 'Ditemukan di storage/app.key' : 'Belum ditemukan'?></strong>. Jangan membuat kunci baru untuk database lama, karena password router dan GenieACS yang tersimpan terenkripsi memakai kunci tersebut.</div>
</div>
<h6>4. Akun Super Administrator</h6>
<div class="form-text mb-2">Jika database lama sudah memiliki akun, akun tersebut tetap digunakan dan kolom di bawah boleh dikosongkan. Akun baru hanya dibuat jika tabel users belum memiliki pengguna.</div>
<div class="row g-2 mb-4">
<div class="col-md-6"><label class="form-label">Nama administrator</label><input class="form-control" name="admin_name" value="<?=htmlspecialchars($_POST['admin_name'] ?? '', ENT_QUOTES, 'UTF-8')?>" placeholder="Nama lengkap"></div>
<div class="col-md-6"><label class="form-label">Username administrator</label><input class="form-control" name="admin_user" value="<?=htmlspecialchars($_POST['admin_user'] ?? '', ENT_QUOTES, 'UTF-8')?>" placeholder="Username"></div>
<div class="col-12"><label class="form-label">Password administrator</label><input class="form-control" name="admin_pass" type="password" minlength="4" autocomplete="new-password" placeholder="Minimal 4 karakter"></div>
</div>
<button class="btn btn-primary w-100">Lanjutkan Instalasi</button>
</form>
<?php endif ?>
</div>
<script>
(() => {
 const existing = document.getElementById('modeExisting');
 const wrap = document.getElementById('oldKeyWrap');
 function update() { wrap.hidden = !existing.checked; }
 document.querySelectorAll('input[name="database_mode"]').forEach(el => el.addEventListener('change', update));
 update();
})();
</script>
</body>
</html>
