<?php
declare(strict_types=1);

session_start();
date_default_timezone_set('Asia/Jakarta');

$config = [
    'app_name' => 'Pengumuman Kelulusan SMP Negeri 90 Jakarta',
    'reveal_delay_seconds' => 2 * 60,
    'setup_token' => '123123',
    'setup_allowed_ips' => ['127.0.0.1', '::1'],
    'login_attempt_limit' => 3,
    'login_attempt_window_seconds' => 2 * 60,
    'login_lock_seconds' => 10 * 60,
    'relogin_cooldown_seconds' => 10 * 60,
    'sqlite_path' => __DIR__ . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'app.sqlite',
];

function h(string $v): string
{
    return htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
}

function redirect_to(string $url): void
{
    header('Location: ' . $url);
    exit;
}

function db(array $config): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $dir = dirname($config['sqlite_path']);
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    $pdo = new PDO('sqlite:' . $config['sqlite_path'], null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS students (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            nisn TEXT NOT NULL UNIQUE,
            nis_plain TEXT NOT NULL,
            nis_hash TEXT NOT NULL,
            status TEXT NOT NULL CHECK(status IN ("LULUS","TIDAK")),
            cooldown_until TEXT,
            created_at TEXT NOT NULL
        )
    ');
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS profiles (
            student_id INTEGER PRIMARY KEY,
            name TEXT NOT NULL,
            birthplace TEXT NOT NULL,
            birthdate TEXT NOT NULL,
            class TEXT NOT NULL,
            submitted_at TEXT NOT NULL,
            activated_at TEXT,
            FOREIGN KEY(student_id) REFERENCES students(id) ON DELETE CASCADE
        )
    ');
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS settings (
            key TEXT PRIMARY KEY,
            value TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )
    ');

    $cols = $pdo->query('PRAGMA table_info(students)')->fetchAll();
    $hasNisPlain = false;
    $hasCooldownUntil = false;
    foreach ($cols as $c) {
        if (isset($c['name']) && $c['name'] === 'nis_plain') {
            $hasNisPlain = true;
        }
        if (isset($c['name']) && $c['name'] === 'cooldown_until') {
            $hasCooldownUntil = true;
        }
    }
    if (!$hasNisPlain) {
        $pdo->exec('ALTER TABLE students ADD COLUMN nis_plain TEXT NOT NULL DEFAULT ""');
    }
    if (!$hasCooldownUntil) {
        $pdo->exec('ALTER TABLE students ADD COLUMN cooldown_until TEXT');
    }

    $pcols = $pdo->query('PRAGMA table_info(profiles)')->fetchAll();
    $hasActivatedAt = false;
    foreach ($pcols as $c) {
        if (isset($c['name']) && $c['name'] === 'activated_at') {
            $hasActivatedAt = true;
            break;
        }
    }
    if (!$hasActivatedAt) {
        $pdo->exec('ALTER TABLE profiles ADD COLUMN activated_at TEXT');
    }
    return $pdo;
}

function get_setting(PDO $pdo, string $key, string $default = ''): string
{
    $stmt = $pdo->prepare('SELECT value FROM settings WHERE key = :key');
    $stmt->execute([':key' => $key]);
    $row = $stmt->fetch();
    return ($row && isset($row['value'])) ? (string)$row['value'] : $default;
}

function set_setting(PDO $pdo, string $key, string $value): void
{
    $stmt = $pdo->prepare('
        INSERT INTO settings (key, value, updated_at)
        VALUES (:key, :value, :updated_at)
        ON CONFLICT(key) DO UPDATE SET
            value = excluded.value,
            updated_at = excluded.updated_at
    ');
    $stmt->execute([
        ':key' => $key,
        ':value' => $value,
        ':updated_at' => gmdate('c'),
    ]);
}

function require_admin(array $config): void
{
    $token = $_GET['token'] ?? '';
    if (!is_string($token) || !hash_equals((string)$config['setup_token'], $token)) {
        http_response_code(404);
        echo 'Not found';
        exit;
    }
    $remoteAddr = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $allowed = $config['setup_allowed_ips'] ?? ['127.0.0.1', '::1'];
    if (!is_array($allowed) || !in_array($remoteAddr, $allowed, true)) {
        http_response_code(404);
        echo 'Not found';
        exit;
    }
}

function store_uploaded_image(array $file, string $baseDir): string
{
    if (!isset($file['error']) || (int)$file['error'] !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Upload gagal.');
    }
    if (!isset($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
        throw new RuntimeException('File upload tidak valid.');
    }
    $info = @getimagesize($file['tmp_name']);
    if ($info === false || !isset($info['mime'])) {
        throw new RuntimeException('File bukan gambar yang valid.');
    }
    $mime = (string)$info['mime'];
    $ext = '';
    if ($mime === 'image/png') {
        $ext = 'png';
    } elseif ($mime === 'image/jpeg') {
        $ext = 'jpg';
    } else {
        throw new RuntimeException('Format gambar harus PNG atau JPG.');
    }
    $uploadDir = $baseDir . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'uploads';
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0775, true);
    }
    $name = bin2hex(random_bytes(16)) . '.' . $ext;
    $target = $uploadDir . DIRECTORY_SEPARATOR . $name;
    if (!move_uploaded_file($file['tmp_name'], $target)) {
        throw new RuntimeException('Gagal menyimpan file.');
    }
    return 'storage/uploads/' . $name;
}

function delete_uploaded_if_safe(string $relPath, string $baseDir): void
{
    $relPath = trim($relPath);
    if ($relPath === '') {
        return;
    }
    $abs = $baseDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relPath);
    $uploads = realpath($baseDir . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'uploads') ?: '';
    $real = realpath($abs) ?: '';
    if ($uploads !== '' && $real !== '' && str_starts_with($real, $uploads) && is_file($real)) {
        @unlink($real);
    }
}

function is_logged_in(): bool
{
    return isset($_SESSION['student_id']) && is_int($_SESSION['student_id']);
}

function require_login(): void
{
    if (!is_logged_in()) {
        redirect_to('?p=login');
    }
}

function current_student(PDO $pdo): ?array
{
    if (!is_logged_in()) {
        return null;
    }
    $stmt = $pdo->prepare('SELECT id, nisn, status FROM students WHERE id = :id');
    $stmt->execute([':id' => $_SESSION['student_id']]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function current_profile(PDO $pdo, int $studentId): ?array
{
    $stmt = $pdo->prepare('SELECT student_id, name, birthplace, birthdate, class, submitted_at, activated_at FROM profiles WHERE student_id = :id');
    $stmt->execute([':id' => $studentId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function ensure_profile_activated(PDO $pdo, int $studentId, ?string $activatedAt): string
{
    $activatedAt = is_string($activatedAt) ? trim($activatedAt) : '';
    if ($activatedAt !== '') {
        return $activatedAt;
    }
    $now = gmdate('c');
    $stmt = $pdo->prepare('UPDATE profiles SET activated_at = :now WHERE student_id = :id AND (activated_at IS NULL OR activated_at = "")');
    $stmt->execute([':now' => $now, ':id' => $studentId]);
    return $now;
}

function get_cooldown_until(PDO $pdo, int $studentId): ?string
{
    $stmt = $pdo->prepare('SELECT cooldown_until FROM students WHERE id = :id');
    $stmt->execute([':id' => $studentId]);
    $row = $stmt->fetch();
    if (!$row || !isset($row['cooldown_until'])) {
        return null;
    }
    $v = trim((string)$row['cooldown_until']);
    return $v === '' ? null : $v;
}

function set_cooldown_until(PDO $pdo, int $studentId, string $untilIso): void
{
    $stmt = $pdo->prepare('UPDATE students SET cooldown_until = :u WHERE id = :id');
    $stmt->execute([':u' => $untilIso, ':id' => $studentId]);
}

function normalize_header_key(string $v): string
{
    $v = str_replace("\xEF\xBB\xBF", '', $v);
    $v = strtolower(trim($v));
    $v = str_replace(['-', ' '], '_', $v);
    $v = preg_replace('/_+/', '_', $v);
    $v = preg_replace('/[^a-z0-9_]/', '', $v);
    return trim($v, '_');
}

function parse_csv_upload(array $file): array
{
    if (!isset($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
        return ['ok' => false, 'error' => 'File CSV tidak valid.'];
    }
    $fh = fopen($file['tmp_name'], 'rb');
    if ($fh === false) {
        return ['ok' => false, 'error' => 'Gagal membaca file.'];
    }
    $firstLine = fgets($fh);
    $delimiter = ',';
    if (is_string($firstLine)) {
        $comma = substr_count($firstLine, ',');
        $semi = substr_count($firstLine, ';');
        $delimiter = $semi > $comma ? ';' : ',';
    }
    rewind($fh);
    $rows = [];
    $header = null;
    while (($data = fgetcsv($fh, 0, $delimiter)) !== false) {
        if ($header === null) {
            $header = array_map(static fn($v) => normalize_header_key((string)$v), $data);
            continue;
        }
        $row = [];
        foreach ($header as $i => $key) {
            if ($key === '') {
                continue;
            }
            $row[$key] = isset($data[$i]) ? trim((string)$data[$i]) : '';
        }
        $rows[] = $row;
    }
    fclose($fh);
    return ['ok' => true, 'rows' => $rows, 'delimiter' => $delimiter];
}

function normalize_compact(string $v): string
{
    return preg_replace('/\s+/', '', trim($v));
}

function validate_birthdate(string $birthdate): bool
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $birthdate)) {
        return false;
    }
    $ts = strtotime($birthdate);
    return $ts !== false && $ts > 0;
}

function normalize_birthdate_to_iso(string $input): ?string
{
    $input = trim($input);
    if ($input === '') {
        return null;
    }
    if (validate_birthdate($input)) {
        return $input;
    }

    $clean = strtolower($input);
    $clean = str_replace(["\t", "\r", "\n"], ' ', $clean);
    $clean = preg_replace('/\s+/', ' ', $clean);
    $clean = str_replace(['/', '.', '-'], ' ', $clean);
    $clean = preg_replace('/\s+/', ' ', $clean);
    $parts = explode(' ', trim($clean));
    if (count($parts) !== 3) {
        return null;
    }
    [$d, $m, $y] = $parts;
    if (!ctype_digit($d) || !ctype_digit($y)) {
        return null;
    }
    $day = (int)$d;
    $year = (int)$y;
    if ($day < 1 || $day > 31 || $year < 1900 || $year > 2100) {
        return null;
    }

    $months = [
        'jan' => 1, 'januari' => 1, 'january' => 1,
        'feb' => 2, 'februari' => 2, 'february' => 2, 'pebruari' => 2,
        'mar' => 3, 'maret' => 3, 'march' => 3,
        'apr' => 4, 'april' => 4,
        'mei' => 5, 'may' => 5,
        'jun' => 6, 'juni' => 6, 'june' => 6,
        'jul' => 7, 'juli' => 7, 'july' => 7,
        'agu' => 8, 'agustus' => 8, 'aug' => 8, 'august' => 8,
        'sep' => 9, 'sept' => 9, 'september' => 9,
        'okt' => 10, 'oct' => 10, 'oktober' => 10, 'october' => 10,
        'nov' => 11, 'november' => 11,
        'des' => 12, 'dec' => 12, 'desember' => 12, 'december' => 12,
    ];
    if (!isset($months[$m])) {
        return null;
    }
    $month = $months[$m];
    $iso = sprintf('%04d-%02d-%02d', $year, $month, $day);
    return validate_birthdate($iso) ? $iso : null;
}

function student_id_by_nisn(PDO $pdo, string $nisn): ?int
{
    $stmt = $pdo->prepare('SELECT id FROM students WHERE nisn = :nisn');
    $stmt->execute([':nisn' => $nisn]);
    $row = $stmt->fetch();
    return $row && isset($row['id']) ? (int)$row['id'] : null;
}

function upsert_profile(PDO $pdo, int $studentId, string $name, string $birthplace, string $birthdate, string $class): void
{
    $name = trim($name);
    $birthplace = trim($birthplace);
    $birthdate = trim($birthdate);
    $class = trim($class);
    if ($name === '' || $birthplace === '' || $birthdate === '' || $class === '') {
        throw new RuntimeException('Biodata tidak lengkap.');
    }
    $birthIso = normalize_birthdate_to_iso($birthdate);
    if ($birthIso === null) {
        throw new RuntimeException('Tanggal lahir tidak valid.');
    }

    $stmt = $pdo->prepare('
        INSERT INTO profiles (student_id, name, birthplace, birthdate, class, submitted_at, activated_at)
        VALUES (:id, :name, :birthplace, :birthdate, :class, :submitted_at, NULL)
        ON CONFLICT(student_id) DO UPDATE SET
            name = excluded.name,
            birthplace = excluded.birthplace,
            birthdate = excluded.birthdate,
            class = excluded.class
    ');
    $stmt->execute([
        ':id' => $studentId,
        ':name' => $name,
        ':birthplace' => $birthplace,
        ':birthdate' => $birthIso,
        ':class' => $class,
        ':submitted_at' => gmdate('c'),
    ]);
}

function upsert_student(PDO $pdo, string $nisn, string $nis, string $status): void
{
    $nisn = normalize_compact($nisn);
    $nis = normalize_compact($nis);
    $status = strtoupper(trim($status));
    if ($status !== 'LULUS' && $status !== 'TIDAK') {
        throw new RuntimeException('Status harus LULUS atau TIDAK.');
    }
    if ($nisn === '' || $nis === '') {
        throw new RuntimeException('NISN dan NIS wajib diisi.');
    }
    $hash = password_hash($nis, PASSWORD_DEFAULT);
    $stmt = $pdo->prepare('
        INSERT INTO students (nisn, nis_plain, nis_hash, status, created_at)
        VALUES (:nisn, :nis_plain, :hash, :status, :created_at)
        ON CONFLICT(nisn) DO UPDATE SET
            nis_plain = excluded.nis_plain,
            nis_hash = excluded.nis_hash,
            status = excluded.status
    ');
    $stmt->execute([
        ':nisn' => $nisn,
        ':nis_plain' => $nis,
        ':hash' => $hash,
        ':status' => $status,
        ':created_at' => gmdate('c'),
    ]);
}

$pdo = db($config);
$uiBrand = get_setting($pdo, 'ui_brand', (string)$config['app_name']);
$uiSubtitle = get_setting($pdo, 'ui_subtitle', 'Silakan login menggunakan NISN (User ID) dan NIS (Password)');
$page = $_GET['p'] ?? 'login';
$page = is_string($page) ? $page : 'login';

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

function set_flash(string $type, string $message): void
{
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

function base_layout(array $config, ?array $flash, string $title, string $bodyHtml, ?string $brandOverride = null, ?string $subtitleOverride = null): void
{
    $brand = h($brandOverride !== null && trim($brandOverride) !== '' ? $brandOverride : (string)$config['app_name']);
    $subtitle = h($subtitleOverride !== null && trim($subtitleOverride) !== '' ? $subtitleOverride : 'Silakan login menggunakan NISN (User ID) dan NIS (Password)');
    $pageTitle = h($title) . ' - ' . $brand;
    $flashHtml = '';
    if (is_array($flash) && isset($flash['type'], $flash['message'])) {
        $flashType = $flash['type'] === 'success' ? 'success' : ($flash['type'] === 'warning' ? 'warning' : 'error');
        $flashHtml = '<div class="flash ' . h($flashType) . '">' . h((string)$flash['message']) . '</div>';
    }
    echo '<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
    echo '<title>' . $pageTitle . '</title>';
    echo '<style>
        :root{--bg:#0b1020;--card:#0f1731;--text:#e9eefc;--muted:#aab6da;--line:rgba(255,255,255,.12);--accent:#7aa8ff;--danger:#ff6b6b;--ok:#47d18c;--warn:#ffcc66}
        *{box-sizing:border-box} body{margin:0;font-family:system-ui,-apple-system,Segoe UI,Roboto,Ubuntu,Cantarell,Noto Sans,Arial,sans-serif;background:radial-gradient(1200px 700px at 30% 10%, rgba(122,168,255,.22), transparent 60%),radial-gradient(900px 600px at 80% 20%, rgba(71,209,140,.18), transparent 55%),var(--bg);color:var(--text)}
        a{color:inherit}
        .wrap{min-height:100vh;display:flex;align-items:center;justify-content:center;padding:28px}
        .card{width:100%;max-width:820px;background:linear-gradient(180deg, rgba(255,255,255,.05), rgba(255,255,255,.02));border:1px solid var(--line);border-radius:18px;box-shadow:0 30px 90px rgba(0,0,0,.45);overflow:hidden}
        .top{padding:22px 22px 10px;border-bottom:1px solid var(--line);display:flex;gap:12px;align-items:flex-start;justify-content:space-between}
        .brand{font-weight:700;letter-spacing:.2px}
        .sub{color:var(--muted);font-size:13px;margin-top:4px}
        .content{padding:22px}
        .grid{display:grid;grid-template-columns:1fr 1fr;gap:14px}
        @media (max-width:720px){.grid{grid-template-columns:1fr}}
        label{display:block;font-size:13px;color:var(--muted);margin-bottom:6px}
        input,select{width:100%;padding:12px 12px;border-radius:12px;border:1px solid var(--line);background:rgba(0,0,0,.2);color:var(--text);outline:none}
        input:focus,select:focus{border-color:rgba(122,168,255,.6);box-shadow:0 0 0 4px rgba(122,168,255,.12)}
        .row{display:flex;gap:10px;align-items:center;justify-content:flex-end;margin-top:16px;flex-wrap:wrap}
        .btn{appearance:none;border:1px solid rgba(122,168,255,.5);background:linear-gradient(180deg, rgba(122,168,255,.22), rgba(122,168,255,.12));color:var(--text);padding:12px 14px;border-radius:12px;font-weight:650;cursor:pointer}
        .btn.secondary{border-color:var(--line);background:rgba(255,255,255,.06)}
        .btn.danger{border-color:rgba(255,107,107,.55);background:linear-gradient(180deg, rgba(255,107,107,.18), rgba(255,107,107,.10))}
        .btn:disabled{opacity:.6;cursor:not-allowed}
        .flash{padding:12px 14px;border-radius:12px;border:1px solid var(--line);margin:0 0 14px}
        .flash.success{border-color:rgba(71,209,140,.5);background:rgba(71,209,140,.10)}
        .flash.error{border-color:rgba(255,107,107,.5);background:rgba(255,107,107,.10)}
        .flash.warning{border-color:rgba(255,204,102,.5);background:rgba(255,204,102,.08)}
        .hint{color:var(--muted);font-size:13px;line-height:1.55}
        .kpi{display:flex;gap:14px;flex-wrap:wrap;margin-top:14px}
        .pill{border:1px solid var(--line);border-radius:999px;padding:8px 10px;font-size:12px;color:var(--muted);background:rgba(255,255,255,.05)}
        .center{text-align:center}
        .meter{height:10px;border-radius:999px;border:1px solid var(--line);background:rgba(0,0,0,.2);overflow:hidden}
        .meter > div{height:100%;width:0%;background:linear-gradient(90deg, rgba(122,168,255,.9), rgba(71,209,140,.85));transition:width .6s ease}
        .tension{display:flex;align-items:center;justify-content:center;gap:10px;margin:18px 0 10px;font-weight:750;letter-spacing:.3px}
        .dots{display:inline-flex;gap:6px}
        .dot{width:9px;height:9px;border-radius:99px;background:rgba(122,168,255,.9);animation:pop 1.05s infinite}
        .dot:nth-child(2){animation-delay:.2s}
        .dot:nth-child(3){animation-delay:.4s}
        @keyframes pop{0%,100%{transform:translateY(0);opacity:.55}50%{transform:translateY(-6px);opacity:1}}
        .countdown{font-variant-numeric:tabular-nums;font-size:44px;letter-spacing:1px;margin:6px 0 8px}
        .result{border:1px solid var(--line);border-radius:16px;padding:18px;background:rgba(0,0,0,.18);margin-top:16px}
        .result.ok{border-color:rgba(71,209,140,.55)}
        .result.no{border-color:rgba(255,107,107,.55)}
        .result h2{margin:0 0 8px;font-size:22px}
        .small{font-size:13px;color:var(--muted);line-height:1.6}
        .tbl{width:100%;border-collapse:separate;border-spacing:0;overflow:hidden;border:1px solid var(--line);border-radius:14px;background:rgba(0,0,0,.16)}
        .tbl th,.tbl td{padding:10px 12px;border-bottom:1px solid var(--line);text-align:left;font-size:13px;vertical-align:top}
        .tbl th{color:var(--muted);font-weight:700;background:rgba(255,255,255,.06)}
        .tbl tr:last-child td{border-bottom:none}
        .tbl th.namecol,.tbl td.namecol{min-width:320px;white-space:normal}
        .nowrap{white-space:nowrap}
        .right{text-align:right}
        .print-wrap{max-width:900px;margin:0 auto;padding:22px}
        .paper{background:#fff;color:#111;border-radius:10px;padding:28px;border:1px solid #ddd}
        .paper h1{margin:0 0 8px;font-size:22px}
        .paper .meta{color:#333;font-size:13px;margin-bottom:16px}
        .paper table{width:100%;border-collapse:collapse}
        .paper td{padding:10px;border-bottom:1px solid #e7e7e7;font-size:14px}
        .paper td.key{width:240px;color:#333}
        .paper .stamp{margin-top:24px;display:flex;justify-content:space-between;gap:18px}
        .paper .box{width:46%;border:1px dashed #bbb;padding:14px;border-radius:10px;min-height:120px}
        .paper .box .t{font-weight:700;margin-bottom:8px}
        @media print{
            body{background:#fff}
            .noprint{display:none !important}
            .paper{border:none}
        }
    </style></head><body><div class="wrap">';
    echo '<div class="card"><div class="top"><div><div class="brand">' . $brand . '</div><div class="sub">' . $subtitle . '</div></div>';
    echo '<div class="noprint">';
    if (isset($_SESSION['student_id']) && is_int($_SESSION['student_id'])) {
        echo '<a class="btn secondary" href="?p=logout">Keluar</a>';
    }
    echo '</div></div><div class="content">' . $flashHtml . $bodyHtml . '</div></div></div>';
    echo '<script>
        const fmt = (s) => {
            s = Math.max(0, Math.floor(s));
            const hh = Math.floor(s / 3600);
            const mm = Math.floor((s % 3600) / 60);
            const ss = s % 60;
            const p2 = (n) => String(n).padStart(2, "0");
            if (hh > 0) return `${p2(hh)}:${p2(mm)}:${p2(ss)}`;
            return `${p2(mm)}:${p2(ss)}`;
        };
        const byId = (id) => document.getElementById(id);
        const reveal = window.__REVEAL__ || null;
        if (reveal) {
            const countdownEl = byId("countdown");
            const meterEl = byId("meterFill");
            const boxEl = byId("resultBox");
            const total = reveal.totalSeconds;
            const apiUrl = reveal.apiUrl;
            let remaining = reveal.remainingSeconds;
            const startedAt = Date.now();
            const tick = () => {
                const elapsed = (Date.now() - startedAt) / 1000;
                const nowRemaining = remaining - elapsed;
                if (countdownEl) countdownEl.textContent = fmt(nowRemaining);
                if (meterEl && total > 0) {
                    const done = Math.min(1, Math.max(0, (total - Math.max(0, nowRemaining)) / total));
                    meterEl.style.width = `${Math.round(done * 100)}%`;
                }
                if (nowRemaining <= 0) {
                    clearInterval(timer);
                    fetch(apiUrl, {credentials: "same-origin"})
                        .then(r => r.json())
                        .then(data => {
                            if (!data || !data.ok) {
                                if (boxEl) boxEl.innerHTML = `<div class="flash error">Gagal memuat hasil.</div>`;
                                return;
                            }
                            if (!data.ready) {
                                window.location.reload();
                                return;
                            }
                            const status = String(data.status || "").toUpperCase();
                            const name = data.name ? String(data.name) : "";
                            if (status === "LULUS") {
                                boxEl.className = "result ok";
                                boxEl.innerHTML = `
                                    <h2>Selamat, ${escapeHtml(name)}!</h2>
                                    <div class="small">Anda dinyatakan <strong>LULUS</strong>. Semoga sukses melanjutkan ke jenjang berikutnya.</div>
                                    <div class="row noprint" style="justify-content:flex-start;margin-top:14px">
                                        <a class="btn" href="?p=print" target="_blank" rel="noopener">Cetak Bukti Kelulusan</a>
                                    </div>
                                `;
                            } else {
                                boxEl.className = "result no";
                                boxEl.innerHTML = `
                                    <h2>${escapeHtml(name)}</h2>
                                    <div class="small">Mohon maaf, Anda dinyatakan <strong>TIDAK LULUS</strong>. Silakan hubungi pihak sekolah untuk informasi lebih lanjut.</div>
                                `;
                            }
                        })
                        .catch(() => {
                            if (boxEl) boxEl.innerHTML = `<div class="flash error">Terjadi gangguan jaringan saat memuat hasil.</div>`;
                        });
                }
            };
            const escapeHtml = (str) => String(str)
                .replaceAll("&", "&amp;")
                .replaceAll("<", "&lt;")
                .replaceAll(">", "&gt;")
                .replaceAll("\"", "&quot;")
                .replaceAll(String.fromCharCode(39), "&#039;");
            const timer = setInterval(tick, 250);
            tick();
        }
    </script></body></html>';
}

if ($page === 'setup_import') {
    require_admin($config);
    $token = (string)($_GET['token'] ?? '');

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $mode = $_POST['mode'] ?? 'csv';
        if ($mode === 'clear_students') {
            try {
                $pdo->exec('DELETE FROM students');
                $pdo->exec('DELETE FROM sqlite_sequence WHERE name IN ("students","profiles")');
                set_flash('success', 'Data siswa berhasil dikosongkan.');
            } catch (Throwable $e) {
                set_flash('error', 'Gagal mengosongkan data siswa.');
            }
            redirect_to('?p=setup_import&token=' . urlencode($token));
        }
        if ($mode === 'single') {
            $nisn = (string)($_POST['nisn'] ?? '');
            $nis = (string)($_POST['nis'] ?? '');
            $status = (string)($_POST['status'] ?? 'LULUS');
            try {
                upsert_student($pdo, $nisn, $nis, $status);
                $id = student_id_by_nisn($pdo, normalize_compact($nisn));
                $name = (string)($_POST['name'] ?? '');
                $birthplace = (string)($_POST['birthplace'] ?? '');
                $birthdate = (string)($_POST['birthdate'] ?? '');
                $class = (string)($_POST['class'] ?? '');
                if ($id !== null && trim($name) !== '' && trim($birthplace) !== '' && trim($birthdate) !== '' && trim($class) !== '') {
                    upsert_profile($pdo, $id, $name, $birthplace, $birthdate, $class);
                }
                set_flash('success', 'Data siswa berhasil disimpan.');
            } catch (Throwable $e) {
                set_flash('error', 'Gagal menyimpan: ' . $e->getMessage());
            }
            redirect_to('?p=setup_import&token=' . urlencode($token));
        }

        if (isset($_FILES['csv'])) {
            $parsed = parse_csv_upload($_FILES['csv']);
            if (!$parsed['ok']) {
                set_flash('error', (string)$parsed['error']);
                redirect_to('?p=setup_import&token=' . urlencode($token));
            }
            $rows = $parsed['rows'];
            $okStudents = 0;
            $failStudents = 0;
            $okProfiles = 0;
            $skipProfiles = 0;
            $failProfiles = 0;
            foreach ($rows as $r) {
                $nisn = (string)($r['nisn'] ?? $r['user'] ?? $r['userid'] ?? '');
                $nis = (string)($r['nis'] ?? $r['password'] ?? '');
                $status = (string)($r['status'] ?? '');
                if ($nisn === '' || $nis === '' || $status === '') {
                    $failStudents++;
                    continue;
                }
                try {
                    upsert_student($pdo, $nisn, $nis, $status);
                    $okStudents++;
                } catch (Throwable $e) {
                    $failStudents++;
                    continue;
                }

                $id = student_id_by_nisn($pdo, normalize_compact($nisn));
                if ($id === null) {
                    continue;
                }
                $name = (string)($r['name'] ?? $r['nama'] ?? '');
                $birthplace = (string)($r['birthplace'] ?? $r['tempat_lahir'] ?? $r['tempat'] ?? '');
                $birthdate = (string)($r['birthdate'] ?? $r['tanggal_lahir'] ?? $r['tgl_lahir'] ?? '');
                $class = (string)($r['class'] ?? $r['kelas'] ?? '');
                if (trim($name) === '' || trim($birthplace) === '' || trim($birthdate) === '' || trim($class) === '') {
                    $skipProfiles++;
                    continue;
                }
                try {
                    upsert_profile($pdo, $id, $name, $birthplace, $birthdate, $class);
                    $okProfiles++;
                } catch (Throwable $e) {
                    $failProfiles++;
                }
            }
            $delim = isset($parsed['delimiter']) ? (string)$parsed['delimiter'] : ',';
            set_flash(
                'success',
                'Import selesai. Akun: berhasil ' . $okStudents . ', gagal ' . $failStudents
                . ' | Biodata: berhasil ' . $okProfiles . ', gagal ' . $failProfiles . ', dilewati ' . $skipProfiles
                . ' | Pemisah: ' . ($delim === ';' ? 'titik koma (;)' : 'koma (,)')
            );
            redirect_to('?p=setup_import&token=' . urlencode($token));
        }
    }

    $body = '
        <div class="hint">Halaman ini hanya untuk input data akun siswa dan data biodata dari sekolah. Akses dibatasi untuk komputer admin (localhost) + token.</div>
        <div class="kpi">
            <div class="pill">Format CSV: nisn,nis,status,name,birthplace,birthdate,class</div>
            <div class="pill">status: LULUS / TIDAK</div>
            <div class="pill">birthdate: YYYY-MM-DD</div>
        </div>
        <div class="row" style="justify-content:flex-start;margin-top:12px">
            <a class="btn secondary" href="?p=instansi&token=' . h(urlencode($token)) . '">Setting Identitas Sekolah</a>
            <a class="btn secondary" href="?p=students&token=' . h(urlencode($token)) . '">Daftar Siswa</a>
            <form method="post" style="margin:0" onsubmit="return confirm(\'Yakin mengosongkan semua data siswa?\\n\\nTindakan ini akan menghapus seluruh akun siswa dan biodata.\')">
                <input type="hidden" name="mode" value="clear_students">
                <button class="btn danger" type="submit">Kosongkan Data</button>
            </form>
        </div>
        <div class="result" style="margin-top:16px">
            <h2>Import CSV</h2>
            <form method="post" enctype="multipart/form-data">
                <input type="hidden" name="mode" value="csv">
                <div class="grid" style="margin-top:12px">
                    <div>
                        <label>File CSV</label>
                        <input type="file" name="csv" accept=".csv,text/csv" required>
                    </div>
                    <div>
                        <label>Catatan</label>
                        <div class="hint">Baris pertama dianggap header. Kolom yang dikenali: nisn, nis, status, name/nama, birthplace/tempat_lahir, birthdate/tanggal_lahir, class/kelas. Biodata akan di-lock (siswa tidak mengubah).</div>
                    </div>
                </div>
                <div class="row" style="justify-content:flex-start">
                    <button class="btn" type="submit">Import</button>
                </div>
            </form>
        </div>
        <div class="result" style="margin-top:16px">
            <h2>Tambah / Update Satu Siswa</h2>
            <form method="post">
                <input type="hidden" name="mode" value="single">
                <div class="grid" style="margin-top:12px">
                    <div>
                        <label>NISN</label>
                        <input name="nisn" inputmode="numeric" autocomplete="off" required>
                    </div>
                    <div>
                        <label>NIS (Password)</label>
                        <input name="nis" inputmode="numeric" autocomplete="off" required>
                    </div>
                    <div>
                        <label>Status</label>
                        <select name="status">
                            <option value="LULUS">LULUS</option>
                            <option value="TIDAK">TIDAK</option>
                        </select>
                    </div>
                    <div>
                        <label>&nbsp;</label>
                        <div class="hint">Jika NISN sudah ada, datanya akan diperbarui.</div>
                    </div>
                    <div>
                        <label>Nama</label>
                        <input name="name">
                    </div>
                    <div>
                        <label>Kelas</label>
                        <input name="class" placeholder="Contoh: IX-A">
                    </div>
                    <div>
                        <label>Tempat Lahir</label>
                        <input name="birthplace">
                    </div>
                    <div>
                        <label>Tanggal Lahir</label>
                        <input name="birthdate" type="date">
                    </div>
                </div>
                <div class="row" style="justify-content:flex-start">
                    <button class="btn" type="submit">Simpan</button>
                </div>
            </form>
        </div>
    ';
    base_layout($config, $flash, 'Setup', $body, $uiBrand, $uiSubtitle);
    exit;
}

if ($page === 'students') {
    require_admin($config);
    $token = (string)($_GET['token'] ?? '');

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $mode = isset($_POST['mode']) ? (string)$_POST['mode'] : '';
        if ($mode === 'delete_student') {
            $id = isset($_POST['id']) ? (int)$_POST['id'] : 0;
            if ($id > 0) {
                try {
                    $stmt = $pdo->prepare('DELETE FROM students WHERE id = :id');
                    $stmt->execute([':id' => $id]);
                    set_flash('success', 'Data siswa berhasil dihapus.');
                } catch (Throwable $e) {
                    set_flash('error', 'Gagal menghapus data siswa.');
                }
            }
            redirect_to('?p=students&token=' . urlencode($token));
        }
    }

    $q = isset($_GET['q']) ? trim((string)$_GET['q']) : '';
    $status = isset($_GET['status']) ? strtoupper(trim((string)$_GET['status'])) : '';
    $biodata = isset($_GET['biodata']) ? trim((string)$_GET['biodata']) : '';

    $pageNum = isset($_GET['page']) ? (int)$_GET['page'] : 1;
    if ($pageNum < 1) {
        $pageNum = 1;
    }
    $limit = 50;
    $offset = ($pageNum - 1) * $limit;

    $where = [];
    $params = [];
    if ($q !== '') {
        $where[] = '(s.nisn LIKE :q OR p.name LIKE :q OR p.class LIKE :q)';
        $params[':q'] = '%' . $q . '%';
    }
    if ($status === 'LULUS' || $status === 'TIDAK') {
        $where[] = 's.status = :status';
        $params[':status'] = $status;
    }
    if ($biodata === 'ada') {
        $where[] = 'p.student_id IS NOT NULL';
    } elseif ($biodata === 'belum') {
        $where[] = 'p.student_id IS NULL';
    }
    $whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

    $countStmt = $pdo->prepare('
        SELECT COUNT(*) AS c
        FROM students s
        LEFT JOIN profiles p ON p.student_id = s.id
        ' . $whereSql . '
    ');
    $countStmt->execute($params);
    $total = (int)($countStmt->fetch()['c'] ?? 0);

    $stmt = $pdo->prepare('
        SELECT
            s.id,
            s.nisn,
            s.status,
            s.created_at,
            s.cooldown_until,
            p.name,
            p.class,
            p.activated_at
        FROM students s
        LEFT JOIN profiles p ON p.student_id = s.id
        ' . $whereSql . '
        ORDER BY s.nisn ASC
        LIMIT :limit OFFSET :offset
    ');
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v, PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll();

    $baseQuery = [
        'p' => 'students',
        'token' => $token,
    ];
    if ($q !== '') {
        $baseQuery['q'] = $q;
    }
    if ($status !== '') {
        $baseQuery['status'] = $status;
    }
    if ($biodata !== '') {
        $baseQuery['biodata'] = $biodata;
    }

    $prevUrl = null;
    $nextUrl = null;
    if ($pageNum > 1) {
        $prevQuery = $baseQuery;
        $prevQuery['page'] = $pageNum - 1;
        $prevUrl = '?' . http_build_query($prevQuery);
    }
    if (($offset + $limit) < $total) {
        $nextQuery = $baseQuery;
        $nextQuery['page'] = $pageNum + 1;
        $nextUrl = '?' . http_build_query($nextQuery);
    }

    $rowsHtml = '';
    $rowNo = $offset + 1;
    foreach ($rows as $r) {
        $id = isset($r['id']) ? (int)$r['id'] : 0;
        $name = isset($r['name']) ? (string)$r['name'] : '';
        $class = isset($r['class']) ? (string)$r['class'] : '';
        $activatedAt = isset($r['activated_at']) ? trim((string)$r['activated_at']) : '';
        $cooldownUntil = isset($r['cooldown_until']) ? trim((string)$r['cooldown_until']) : '';
        $editUrl = '?p=student_edit&token=' . urlencode($token) . '&id=' . urlencode((string)$id);
        $deleteForm = '
            <form method="post" style="display:inline" onsubmit="return confirm(\'Yakin hapus data siswa ini?\')">
                <input type="hidden" name="mode" value="delete_student">
                <input type="hidden" name="id" value="' . h((string)$id) . '">
                <button class="btn danger" type="submit" style="padding:8px 10px;border-radius:10px">Delete</button>
            </form>
        ';
        $actionsHtml = '<a class="btn secondary" href="' . h($editUrl) . '" style="padding:8px 10px;border-radius:10px">Edit</a> ' . $deleteForm;
        $rowsHtml .= '<tr>'
            . '<td class="nowrap right">' . h((string)$rowNo) . '</td>'
            . '<td class="nowrap">' . h((string)$r['nisn']) . '</td>'
            . '<td class="namecol">' . h($name) . '</td>'
            . '<td class="nowrap">' . h($class) . '</td>'
            . '<td class="nowrap">' . h((string)$r['status']) . '</td>'
            . '<td class="nowrap">' . ($name !== '' ? 'ADA' : 'BELUM') . '</td>'
            . '<td class="nowrap">' . h($activatedAt !== '' ? date('d-m-Y H:i', strtotime($activatedAt)) : '-') . '</td>'
            . '<td class="nowrap">' . h($cooldownUntil !== '' ? date('d-m-Y H:i', strtotime($cooldownUntil)) : '-') . '</td>'
            . '<td class="nowrap">' . $actionsHtml . '</td>'
            . '</tr>';
        $rowNo++;
    }
    if ($rowsHtml === '') {
        $rowsHtml = '<tr><td colspan="8" class="center">Tidak ada data.</td></tr>';
    }

    $filters = '
        <form method="get" style="margin-top:12px">
            <input type="hidden" name="p" value="students">
            <input type="hidden" name="token" value="' . h($token) . '">
            <div class="grid">
                <div>
                    <label>Cari (NISN/Nama/Kelas)</label>
                    <input name="q" value="' . h($q) . '" placeholder="contoh: 123... / SANTOSO / IX-1">
                </div>
                <div>
                    <label>Status</label>
                    <select name="status">
                        <option value=""' . ($status === '' ? ' selected' : '') . '>Semua</option>
                        <option value="LULUS"' . ($status === 'LULUS' ? ' selected' : '') . '>LULUS</option>
                        <option value="TIDAK"' . ($status === 'TIDAK' ? ' selected' : '') . '>TIDAK</option>
                    </select>
                </div>
                <div>
                    <label>Biodata</label>
                    <select name="biodata">
                        <option value=""' . ($biodata === '' ? ' selected' : '') . '>Semua</option>
                        <option value="ada"' . ($biodata === 'ada' ? ' selected' : '') . '>ADA</option>
                        <option value="belum"' . ($biodata === 'belum' ? ' selected' : '') . '>BELUM</option>
                    </select>
                </div>
                <div>
                    <label>&nbsp;</label>
                    <div class="row" style="justify-content:flex-start;margin-top:0">
                        <button class="btn" type="submit">Terapkan</button>
                        <a class="btn secondary" href="?p=students&token=' . h(urlencode($token)) . '">Reset</a>
                    </div>
                </div>
            </div>
        </form>
    ';

    $pager = '<div class="row" style="justify-content:space-between;margin-top:14px">'
        . '<div class="hint">Total: <strong>' . h((string)$total) . '</strong> | Halaman: <strong>' . h((string)$pageNum) . '</strong></div>'
        . '<div class="row" style="margin-top:0">'
        . ($prevUrl ? '<a class="btn secondary" href="' . h($prevUrl) . '">Sebelumnya</a>' : '<button class="btn secondary" disabled>Sebelumnya</button>')
        . ($nextUrl ? '<a class="btn secondary" href="' . h($nextUrl) . '">Berikutnya</a>' : '<button class="btn secondary" disabled>Berikutnya</button>')
        . '</div></div>';

    $body = '
        <style>.card{max-width:1200px}</style>
        <div class="row" style="justify-content:flex-start">
            <a class="btn secondary" href="?p=setup_import&token=' . h(urlencode($token)) . '">Kembali</a>
            <a class="btn secondary" href="?p=instansi&token=' . h(urlencode($token)) . '">Setting Identitas Sekolah</a>
        </div>
        <h2 style="margin:14px 0 6px">Daftar Siswa</h2>
        <div class="hint">Data ditampilkan dari database SQLite. NIS tidak ditampilkan di halaman ini.</div>
        ' . $filters . '
        <div style="margin-top:14px">
            <table class="tbl">
                <thead>
                    <tr>
                        <th class="nowrap right">No</th>
                        <th class="nowrap">NISN</th>
                        <th class="namecol">Nama</th>
                        <th class="nowrap">Kelas</th>
                        <th class="nowrap">Status</th>
                        <th class="nowrap">Biodata</th>
                        <th class="nowrap">Mulai Hitung</th>
                        <th class="nowrap">Cooldown</th>
                        <th class="nowrap">Aksi</th>
                    </tr>
                </thead>
                <tbody>' . $rowsHtml . '</tbody>
            </table>
        </div>
        ' . $pager . '
    ';
    base_layout($config, $flash, 'Daftar Siswa', $body, $uiBrand, $uiSubtitle);
    exit;
}

if ($page === 'student_edit') {
    require_admin($config);
    $token = (string)($_GET['token'] ?? '');
    $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
    if ($id <= 0) {
        http_response_code(404);
        echo 'Halaman tidak ditemukan.';
        exit;
    }

    $stmt = $pdo->prepare('
        SELECT
            s.id,
            s.nisn,
            s.status,
            p.name,
            p.birthplace,
            p.birthdate,
            p.class
        FROM students s
        LEFT JOIN profiles p ON p.student_id = s.id
        WHERE s.id = :id
        LIMIT 1
    ');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch();
    if (!$row) {
        http_response_code(404);
        echo 'Halaman tidak ditemukan.';
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        try {
            $nisn = normalize_compact((string)($_POST['nisn'] ?? ''));
            $nis = normalize_compact((string)($_POST['nis'] ?? ''));
            $status = strtoupper(trim((string)($_POST['status'] ?? '')));

            if ($nisn === '') {
                throw new RuntimeException('NISN wajib diisi.');
            }
            if ($status !== 'LULUS' && $status !== 'TIDAK') {
                throw new RuntimeException('Status harus LULUS atau TIDAK.');
            }

            $pdo->beginTransaction();

            $dup = $pdo->prepare('SELECT id FROM students WHERE nisn = :nisn AND id != :id');
            $dup->execute([':nisn' => $nisn, ':id' => $id]);
            if ($dup->fetch()) {
                throw new RuntimeException('NISN sudah digunakan siswa lain.');
            }

            if ($nis !== '') {
                $hash = password_hash($nis, PASSWORD_DEFAULT);
                $u = $pdo->prepare('UPDATE students SET nisn = :nisn, nis_plain = :nis, nis_hash = :hash, status = :status WHERE id = :id');
                $u->execute([':nisn' => $nisn, ':nis' => $nis, ':hash' => $hash, ':status' => $status, ':id' => $id]);
            } else {
                $u = $pdo->prepare('UPDATE students SET nisn = :nisn, status = :status WHERE id = :id');
                $u->execute([':nisn' => $nisn, ':status' => $status, ':id' => $id]);
            }

            $name = trim((string)($_POST['name'] ?? ''));
            $birthplace = trim((string)($_POST['birthplace'] ?? ''));
            $birthdate = trim((string)($_POST['birthdate'] ?? ''));
            $class = trim((string)($_POST['class'] ?? ''));

            if ($name !== '' || $birthplace !== '' || $birthdate !== '' || $class !== '') {
                if ($name === '' || $birthplace === '' || $birthdate === '' || $class === '') {
                    throw new RuntimeException('Biodata harus diisi lengkap.');
                }
                upsert_profile($pdo, $id, $name, $birthplace, $birthdate, $class);
            }

            $pdo->commit();
            set_flash('success', 'Data siswa berhasil diperbarui.');
            redirect_to('?p=students&token=' . urlencode($token));
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            set_flash('error', $e->getMessage());
            redirect_to('?p=student_edit&token=' . urlencode($token) . '&id=' . urlencode((string)$id));
        }
    }

    $body = '
        <div class="row" style="justify-content:flex-start">
            <a class="btn secondary" href="?p=students&token=' . h(urlencode($token)) . '">Kembali</a>
        </div>
        <h2 style="margin:14px 0 6px">Edit Siswa</h2>
        <form method="post" style="margin-top:12px">
            <div class="grid">
                <div>
                    <label>NISN</label>
                    <input name="nisn" value="' . h((string)$row['nisn']) . '" required>
                </div>
                <div>
                    <label>NIS (Password)</label>
                    <input name="nis" placeholder="Kosongkan jika tidak diubah">
                </div>
                <div>
                    <label>Status</label>
                    <select name="status">
                        <option value="LULUS"' . ((string)$row['status'] === 'LULUS' ? ' selected' : '') . '>LULUS</option>
                        <option value="TIDAK"' . ((string)$row['status'] === 'TIDAK' ? ' selected' : '') . '>TIDAK</option>
                    </select>
                </div>
                <div>
                    <label>&nbsp;</label>
                    <div class="hint">Mengubah NIS akan mengganti password login siswa.</div>
                </div>
                <div>
                    <label>Nama</label>
                    <input name="name" value="' . h((string)($row['name'] ?? '')) . '">
                </div>
                <div>
                    <label>Kelas</label>
                    <input name="class" value="' . h((string)($row['class'] ?? '')) . '">
                </div>
                <div>
                    <label>Tempat Lahir</label>
                    <input name="birthplace" value="' . h((string)($row['birthplace'] ?? '')) . '">
                </div>
                <div>
                    <label>Tanggal Lahir</label>
                    <input name="birthdate" type="date" value="' . h((string)($row['birthdate'] ?? '')) . '">
                </div>
            </div>
            <div class="row" style="justify-content:flex-start">
                <button class="btn" type="submit">Simpan</button>
                <a class="btn secondary" href="?p=students&token=' . h(urlencode($token)) . '">Batal</a>
            </div>
        </form>
    ';
    base_layout($config, $flash, 'Edit Siswa', $body, $uiBrand, $uiSubtitle);
    exit;
}

if ($page === 'instansi') {
    require_admin($config);
    $token = (string)($_GET['token'] ?? '');

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        try {
            $uiBrandPost = trim((string)($_POST['ui_brand'] ?? ''));
            $uiSubtitlePost = trim((string)($_POST['ui_subtitle'] ?? ''));
            $lh1 = trim((string)($_POST['lh_line1'] ?? ''));
            $lh2 = trim((string)($_POST['lh_line2'] ?? ''));
            $lh3 = trim((string)($_POST['lh_line3'] ?? ''));
            $lh4 = trim((string)($_POST['lh_line4'] ?? ''));
            $docTitle = trim((string)($_POST['print_doc_title'] ?? ''));
            $docSub = trim((string)($_POST['print_doc_subtitle'] ?? ''));
            $announceDate = trim((string)($_POST['announce_date'] ?? ''));
            $school = trim((string)($_POST['school_name'] ?? ''));
            $city = trim((string)($_POST['city'] ?? ''));
            $head = trim((string)($_POST['headmaster_name'] ?? ''));
            $nip = trim((string)($_POST['headmaster_nip'] ?? ''));

            if ($uiBrandPost !== '') {
                set_setting($pdo, 'ui_brand', $uiBrandPost);
            }
            if ($uiSubtitlePost !== '') {
                set_setting($pdo, 'ui_subtitle', $uiSubtitlePost);
            }
            if ($lh1 !== '') {
                set_setting($pdo, 'lh_line1', $lh1);
            }
            if ($lh2 !== '') {
                set_setting($pdo, 'lh_line2', $lh2);
            }
            if ($lh3 !== '') {
                set_setting($pdo, 'lh_line3', $lh3);
            }
            if ($lh4 !== '') {
                set_setting($pdo, 'lh_line4', $lh4);
            }
            if ($docTitle !== '') {
                set_setting($pdo, 'print_doc_title', $docTitle);
            }
            set_setting($pdo, 'print_doc_subtitle', $docSub);
            if ($announceDate !== '' && validate_birthdate($announceDate)) {
                set_setting($pdo, 'announce_date', $announceDate);
            }

            if ($school !== '') {
                set_setting($pdo, 'inst_school_name', $school);
            }
            if ($city !== '') {
                set_setting($pdo, 'inst_city', $city);
            }
            set_setting($pdo, 'inst_headmaster_name', $head);
            set_setting($pdo, 'inst_headmaster_nip', $nip);

            if (isset($_FILES['signature']) && is_array($_FILES['signature']) && isset($_FILES['signature']['tmp_name']) && (string)($_FILES['signature']['tmp_name'] ?? '') !== '') {
                $old = get_setting($pdo, 'inst_signature_path', '');
                $rel = store_uploaded_image($_FILES['signature'], __DIR__);
                set_setting($pdo, 'inst_signature_path', $rel);
                delete_uploaded_if_safe($old, __DIR__);
            }

            if (isset($_FILES['stamp']) && is_array($_FILES['stamp']) && isset($_FILES['stamp']['tmp_name']) && (string)($_FILES['stamp']['tmp_name'] ?? '') !== '') {
                $old = get_setting($pdo, 'inst_stamp_path', '');
                $rel = store_uploaded_image($_FILES['stamp'], __DIR__);
                set_setting($pdo, 'inst_stamp_path', $rel);
                delete_uploaded_if_safe($old, __DIR__);
            }

            if (isset($_FILES['logo']) && is_array($_FILES['logo']) && isset($_FILES['logo']['tmp_name']) && (string)($_FILES['logo']['tmp_name'] ?? '') !== '') {
                $old = get_setting($pdo, 'inst_logo_path', '');
                $rel = store_uploaded_image($_FILES['logo'], __DIR__);
                set_setting($pdo, 'inst_logo_path', $rel);
                delete_uploaded_if_safe($old, __DIR__);
            }

            set_flash('success', 'Pengaturan instansi tersimpan.');
        } catch (Throwable $e) {
            set_flash('error', 'Gagal menyimpan: ' . $e->getMessage());
        }
        redirect_to('?p=instansi&token=' . urlencode($token));
    }

    $uiBrandVal = get_setting($pdo, 'ui_brand', (string)$config['app_name']);
    $uiSubtitleVal = get_setting($pdo, 'ui_subtitle', 'Silakan login menggunakan NISN (User ID) dan NIS (Password)');
    $lh1 = get_setting($pdo, 'lh_line1', 'DINAS PENDIDIKAN PROVINSI DKI JAKARTA');
    $lh2 = get_setting($pdo, 'lh_line2', 'SMP NEGERI 90');
    $lh3 = get_setting($pdo, 'lh_line3', 'Jl.Raya Bekasi KM.18 Cakung Jakarta Timur');
    $lh4 = get_setting($pdo, 'lh_line4', 'Tlp.021-4603764 http://smpn90.sch.id email smpn90@yahoo.co.id');
    $docTitle = get_setting($pdo, 'print_doc_title', 'Bukti Kelulusan');
    $docSub = get_setting($pdo, 'print_doc_subtitle', 'Pengumuman Kelulusan');
    $announceDate = get_setting($pdo, 'announce_date', date('Y-m-d'));
    $school = get_setting($pdo, 'inst_school_name', 'SMP Negeri 90 Jakarta');
    $city = get_setting($pdo, 'inst_city', 'Jakarta');
    $head = get_setting($pdo, 'inst_headmaster_name', '');
    $nip = get_setting($pdo, 'inst_headmaster_nip', '');
    $sig = get_setting($pdo, 'inst_signature_path', '');
    $stamp = get_setting($pdo, 'inst_stamp_path', '');
    $logo = get_setting($pdo, 'inst_logo_path', '');

    $previewSig = $sig !== '' ? '<div class="pill">TTD: ' . h($sig) . '</div>' : '<div class="pill">TTD: (belum diupload)</div>';
    $previewStamp = $stamp !== '' ? '<div class="pill">Stempel: ' . h($stamp) . '</div>' : '<div class="pill">Stempel: (belum diupload)</div>';
    $previewLogo = $logo !== '' ? '<div class="pill">Logo: ' . h($logo) . '</div>' : '<div class="pill">Logo: (belum diupload)</div>';

    $body = '
        <div class="hint">Halaman ini untuk mengisi identitas sekolah, kop surat, judul dokumen, serta data kepala sekolah (nama/NIP) dan upload tanda tangan + stempel untuk bukti cetak.</div>
        <div class="kpi">' . $previewSig . $previewStamp . $previewLogo . '</div>
        <div class="result" style="margin-top:16px">
            <h2>Setting Identitas Sekolah</h2>
            <form method="post" enctype="multipart/form-data" style="margin-top:12px">
                <div class="grid">
                    <div>
                        <label>Judul Website</label>
                        <input name="ui_brand" value="' . h($uiBrandVal) . '" required>
                    </div>
                    <div>
                        <label>Sub Judul Website</label>
                        <input name="ui_subtitle" value="' . h($uiSubtitleVal) . '" required>
                    </div>
                    <div>
                        <label>Kop Surat Baris 1</label>
                        <input name="lh_line1" value="' . h($lh1) . '" required>
                    </div>
                    <div>
                        <label>Kop Surat Baris 2</label>
                        <input name="lh_line2" value="' . h($lh2) . '" required>
                    </div>
                    <div>
                        <label>Kop Surat Baris 3</label>
                        <input name="lh_line3" value="' . h($lh3) . '" required>
                    </div>
                    <div>
                        <label>Kop Surat Baris 4</label>
                        <input name="lh_line4" value="' . h($lh4) . '" required>
                    </div>
                    <div>
                        <label>Judul Dokumen Cetak</label>
                        <input name="print_doc_title" value="' . h($docTitle) . '" required>
                    </div>
                    <div>
                        <label>Sub Judul Dokumen Cetak</label>
                        <input name="print_doc_subtitle" value="' . h($docSub) . '">
                    </div>
                    <div>
                        <label>Tanggal Pengumuman</label>
                        <input name="announce_date" type="date" value="' . h($announceDate) . '" required>
                    </div>
                    <div>
                        <label>&nbsp;</label>
                        <div class="hint">Tanggal ini dipakai untuk dokumen cetak (bukan tanggal saat mencetak).</div>
                    </div>
                    <div>
                        <label>Nama Sekolah</label>
                        <input name="school_name" value="' . h($school) . '" required>
                    </div>
                    <div>
                        <label>Kota</label>
                        <input name="city" value="' . h($city) . '" required>
                    </div>
                    <div>
                        <label>Nama Kepala Sekolah</label>
                        <input name="headmaster_name" value="' . h($head) . '">
                    </div>
                    <div>
                        <label>NIP Kepala Sekolah</label>
                        <input name="headmaster_nip" inputmode="numeric" value="' . h($nip) . '">
                    </div>
                    <div>
                        <label>Upload Tanda Tangan (PNG/JPG)</label>
                        <input type="file" name="signature" accept="image/png,image/jpeg">
                    </div>
                    <div>
                        <label>Upload Stempel (PNG/JPG)</label>
                        <input type="file" name="stamp" accept="image/png,image/jpeg">
                    </div>
                    <div>
                        <label>Upload Logo Sekolah (PNG/JPG)</label>
                        <input type="file" name="logo" accept="image/png,image/jpeg">
                    </div>
                    <div>
                        <label>&nbsp;</label>
                        <div class="hint">Logo akan tampil di kop surat (sebelah kiri).</div>
                    </div>
                </div>
                <div class="row" style="justify-content:flex-start">
                    <button class="btn" type="submit">Simpan</button>
                    <a class="btn secondary" href="?p=setup_import&token=' . h(urlencode($token)) . '">Kembali</a>
                </div>
            </form>
        </div>
    ';
    base_layout($config, $flash, 'Instansi', $body, $uiBrand, $uiSubtitle);
    exit;
}

if ($page === 'logout') {
    if (is_logged_in()) {
        try {
            $student = current_student($pdo);
            if ($student !== null) {
                $profile = current_profile($pdo, (int)$student['id']);
                if ($profile !== null) {
                    $activatedAt = ensure_profile_activated($pdo, (int)$student['id'], isset($profile['activated_at']) ? (string)$profile['activated_at'] : null);
                    $startTs = strtotime($activatedAt);
                    if ($startTs !== false && $startTs > 0) {
                        $revealAt = $startTs + (int)$config['reveal_delay_seconds'];
                        if (time() < $revealAt) {
                            $until = gmdate('c', time() + (int)$config['relogin_cooldown_seconds']);
                            set_cooldown_until($pdo, (int)$student['id'], $until);
                        }
                    }
                }
            }
        } catch (Throwable $e) {
        }
    }
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], (bool)$params['secure'], (bool)$params['httponly']);
    }
    session_destroy();
    redirect_to('?p=login');
}

if ($page === 'login') {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $now = time();
        $cdUntil = isset($_SESSION['cooldown_until']) ? (string)$_SESSION['cooldown_until'] : '';
        if ($cdUntil !== '') {
            $cdUntilTs = strtotime($cdUntil);
            if ($cdUntilTs !== false && $cdUntilTs > $now) {
                redirect_to('?p=login');
            }
            unset($_SESSION['cooldown_until']);
        }

        $nisn = (string)($_POST['nisn'] ?? '');
        $nis = (string)($_POST['nis'] ?? '');
        $nisn = normalize_compact($nisn);
        $nis = normalize_compact($nis);
        if ($nisn === '' || $nis === '') {
            set_flash('error', 'NISN dan NIS wajib diisi.');
            redirect_to('?p=login');
        }
        $stmt = $pdo->prepare('SELECT id, nis_hash, cooldown_until FROM students WHERE nisn = :nisn');
        $stmt->execute([':nisn' => $nisn]);
        $row = $stmt->fetch();
        if ($row && isset($row['cooldown_until'])) {
            $untilTs = strtotime((string)$row['cooldown_until']);
            if ($untilTs !== false && $untilTs > $now) {
                $_SESSION['cooldown_until'] = (string)$row['cooldown_until'];
                redirect_to('?p=login');
            }
        }
        if (!$row || !password_verify($nis, (string)$row['nis_hash'])) {
            $window = (int)($config['login_attempt_window_seconds'] ?? 600);
            $limit = (int)($config['login_attempt_limit'] ?? 5);
            $firstAt = isset($_SESSION['login_first_at']) ? (int)$_SESSION['login_first_at'] : 0;
            $count = isset($_SESSION['login_fail_count']) ? (int)$_SESSION['login_fail_count'] : 0;
            if ($firstAt === 0 || ($now - $firstAt) > $window) {
                $firstAt = $now;
                $count = 0;
            }
            $count++;
            $_SESSION['login_first_at'] = $firstAt;
            $_SESSION['login_fail_count'] = $count;
            if ($count >= $limit) {
                $_SESSION['login_fail_count'] = 0;
                $_SESSION['login_first_at'] = 0;
                $_SESSION['cooldown_until'] = gmdate('c', $now + (int)$config['relogin_cooldown_seconds']);
                redirect_to('?p=login');
            }
            set_flash('error', 'Login gagal. Periksa NISN/NIS.');
            redirect_to('?p=login');
        }
        $_SESSION['login_fail_count'] = 0;
        $_SESSION['login_first_at'] = 0;
        unset($_SESSION['cooldown_until']);
        $_SESSION['student_id'] = (int)$row['id'];
        redirect_to('?p=form');
    }

    if (is_logged_in()) {
        redirect_to('?p=form');
    }

    $cooldownHtml = '';
    $cdUntil = isset($_SESSION['cooldown_until']) ? (string)$_SESSION['cooldown_until'] : '';
    if ($cdUntil !== '') {
        $cdUntilTs = strtotime($cdUntil);
        $now = time();
        if ($cdUntilTs !== false && $cdUntilTs > $now) {
            $remaining = max(0, $cdUntilTs - $now);
            $cooldownHtml = '
                <div class="result center" style="margin-bottom:14px">
                    <div id="cooldownTitle" style="font-weight:750;font-size:22px;margin:0 0 8px">Server sibuk silahkan menunggu</div>
                    <div class="countdown" id="cooldownCountdown">' . h('00:00') . '</div>
                    <div class="hint" id="cooldownHint">Silakan tunggu sampai hitung mundur selesai, lalu login kembali.</div>
                </div>
                <script>
                    (() => {
                        const el = document.getElementById("cooldownCountdown");
                        const titleEl = document.getElementById("cooldownTitle");
                        const hintEl = document.getElementById("cooldownHint");
                        if (!el) return;
                        let remaining = ' . (int)$remaining . ';
                        const startedAt = Date.now();
                        const fmt = (s) => {
                            s = Math.max(0, Math.floor(s));
                            const mm = Math.floor(s / 60);
                            const ss = s % 60;
                            const p2 = (n) => String(n).padStart(2, "0");
                            return `${p2(mm)}:${p2(ss)}`;
                        };
                        const tick = () => {
                            const elapsed = (Date.now() - startedAt) / 1000;
                            const nowRemaining = remaining - elapsed;
                            el.textContent = fmt(nowRemaining);
                            if (nowRemaining <= 0) {
                                clearInterval(timer);
                                el.textContent = "00:00";
                                if (titleEl) titleEl.textContent = "Terima kasih sudah menunggu, silahkan login kembali";
                                if (hintEl) hintEl.textContent = "";
                            }
                        };
                        const timer = setInterval(tick, 250);
                        tick();
                    })();
                </script>
            ';
        } else {
            unset($_SESSION['cooldown_until']);
        }
    }

    $body = $cooldownHtml . '
        <div class="grid">
            <div>
                <h2 style="margin:0 0 8px">Login Siswa</h2>
                <div class="hint">User ID menggunakan NISN, password menggunakan NIS.</div>
                <form method="post" autocomplete="off" style="margin-top:14px">
                    <div class="grid">
                        <div>
                            <label>NISN (User ID)</label>
                            <input name="nisn" inputmode="numeric" autocomplete="off" required>
                        </div>
                        <div>
                            <label>NIS (Password)</label>
                            <input name="nis" inputmode="numeric" autocomplete="off" required>
                        </div>
                    </div>
                    <div class="row" style="justify-content:flex-start">
                        <button class="btn" type="submit">Masuk</button>
                    </div>
                </form>
            </div>
            <div>
                <div class="result">
                    <h2 style="margin:0 0 8px">Perhatian</h2>
                    <div class="small">
                        Biodata dikunci sesuai data sekolah. Jika biodata Anda belum muncul, hubungi panitia sekolah.
                    </div>
                    <div class="kpi">
                        <div class="pill">HITUNG MUNDUR mulai saat dibuka</div>
                        <div class="pill">Hasil muncul otomatis</div>
                        <div class="pill">Cetak bukti kelulusan</div>
                    </div>
                </div>
            </div>
        </div>
    ';
    base_layout($config, $flash, 'Login', $body, $uiBrand, $uiSubtitle);
    exit;
}

if ($page === 'form') {
    require_login();
    $student = current_student($pdo);
    if ($student === null) {
        $_SESSION = [];
        session_destroy();
        redirect_to('?p=login');
    }
    $profile = current_profile($pdo, (int)$student['id']);
    if ($profile !== null) {
        redirect_to('?p=reveal');
    }
    $body = '
        <h2 style="margin:0 0 6px">Biodata</h2>
        <div class="hint">Akun: NISN <strong>' . h((string)$student['nisn']) . '</strong></div>
        <div class="result">
            <div class="small">Biodata Anda belum terdaftar di sistem sekolah. Silakan hubungi panitia/ operator sekolah untuk perbaikan data.</div>
            <div class="row" style="justify-content:flex-start">
                <a class="btn secondary" href="?p=logout">Keluar</a>
            </div>
        </div>
    ';
    base_layout($config, $flash, 'Biodata', $body, $uiBrand, $uiSubtitle);
    exit;
}

if ($page === 'api_status') {
    require_login();
    header('Content-Type: application/json; charset=utf-8');
    $student = current_student($pdo);
    if ($student === null) {
        echo json_encode(['ok' => false], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $profile = current_profile($pdo, (int)$student['id']);
    if ($profile === null) {
        echo json_encode(['ok' => true, 'ready' => false, 'needs_profile' => true], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $activatedAt = ensure_profile_activated($pdo, (int)$student['id'], isset($profile['activated_at']) ? (string)$profile['activated_at'] : null);
    $startTs = strtotime($activatedAt);
    if ($startTs === false || $startTs <= 0) {
        $startTs = strtotime((string)$profile['submitted_at']);
    }
    $revealAt = $startTs + (int)$config['reveal_delay_seconds'];
    $now = time();
    $remaining = max(0, $revealAt - $now);
    $ready = $remaining === 0;
    echo json_encode([
        'ok' => true,
        'ready' => $ready,
        'remaining_seconds' => $remaining,
        'status' => $ready ? (string)$student['status'] : null,
        'name' => $ready ? (string)$profile['name'] : null,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($page === 'reveal') {
    require_login();
    $student = current_student($pdo);
    if ($student === null) {
        $_SESSION = [];
        session_destroy();
        redirect_to('?p=login');
    }
    $profile = current_profile($pdo, (int)$student['id']);
    if ($profile === null) {
        set_flash('warning', 'Biodata Anda belum terdaftar. Silakan hubungi panitia sekolah.');
        redirect_to('?p=form');
    }
    $activatedAt = ensure_profile_activated($pdo, (int)$student['id'], isset($profile['activated_at']) ? (string)$profile['activated_at'] : null);
    $startTs = strtotime($activatedAt);
    if ($startTs === false || $startTs <= 0) {
        $startTs = strtotime((string)$profile['submitted_at']);
    }
    $revealAt = $startTs + (int)$config['reveal_delay_seconds'];
    $now = time();
    $remaining = max(0, $revealAt - $now);
    $total = (int)$config['reveal_delay_seconds'];

    $body = '
        <div class="center">
            <div class="tension">Memproses hasil <span class="dots"><span class="dot"></span><span class="dot"></span><span class="dot"></span></span></div>
            <div class="countdown" id="countdown">' . h('00:00') . '</div>
            <div class="hint">Harap tetap tenang. Jangan tutup halaman ini.</div>
            <div style="max-width:520px;margin:16px auto 0">
                <div class="meter"><div id="meterFill"></div></div>
            </div>
        </div>
        <div id="resultBox" class="result" style="display:block">
            <div class="small">Hasil akan muncul otomatis setelah hitung mundur selesai.</div>
        </div>
        <script>
            window.__REVEAL__ = {
                remainingSeconds: ' . (int)$remaining . ',
                totalSeconds: ' . (int)$total . ',
                apiUrl: ' . json_encode('?p=api_status', JSON_UNESCAPED_SLASHES) . '
            };
        </script>
    ';
    base_layout($config, $flash, 'Pengumuman', $body, $uiBrand, $uiSubtitle);
    exit;
}

if ($page === 'print') {
    require_login();
    $student = current_student($pdo);
    if ($student === null) {
        redirect_to('?p=login');
    }
    $profile = current_profile($pdo, (int)$student['id']);
    if ($profile === null) {
        redirect_to('?p=form');
    }
    $submittedAt = strtotime((string)$profile['submitted_at']);
    $revealAt = $submittedAt + (int)$config['reveal_delay_seconds'];
    if (time() < $revealAt) {
        http_response_code(403);
        echo 'Belum waktunya melihat hasil.';
        exit;
    }
    if ((string)$student['status'] !== 'LULUS') {
        http_response_code(403);
        echo 'Bukti cetak hanya tersedia untuk status LULUS.';
        exit;
    }

    $lh1 = get_setting($pdo, 'lh_line1', 'DINAS PENDIDIKAN PROVINSI DKI JAKARTA');
    $lh2 = get_setting($pdo, 'lh_line2', 'SMP NEGERI 90');
    $lh3 = get_setting($pdo, 'lh_line3', 'Jl.Raya Bekasi KM.18 Cakung Jakarta Timur');
    $lh4 = get_setting($pdo, 'lh_line4', 'Tlp.021-4603764 http://smpn90.sch.id email smpn90@yahoo.co.id');
    $docTitle = get_setting($pdo, 'print_doc_title', 'Bukti Kelulusan');
    $docSub = get_setting($pdo, 'print_doc_subtitle', 'Pengumuman Kelulusan');
    $announceDate = get_setting($pdo, 'announce_date', date('Y-m-d'));
    $announceDateDisplay = validate_birthdate($announceDate) ? date('d-m-Y', strtotime($announceDate)) : $announceDate;

    $instSchool = get_setting($pdo, 'inst_school_name', 'SMP Negeri 90 Jakarta');
    $instCity = get_setting($pdo, 'inst_city', 'Jakarta');
    $instHead = get_setting($pdo, 'inst_headmaster_name', '');
    $instNip = get_setting($pdo, 'inst_headmaster_nip', '');
    $instSig = get_setting($pdo, 'inst_signature_path', '');
    $instStamp = get_setting($pdo, 'inst_stamp_path', '');
    $instLogo = get_setting($pdo, 'inst_logo_path', '');

    $stmt = $pdo->prepare('SELECT nis_plain FROM students WHERE id = :id');
    $stmt->execute([':id' => (int)$student['id']]);
    $row = $stmt->fetch();
    $nisDisplay = ($row && isset($row['nis_plain'])) ? (string)$row['nis_plain'] : '';

    echo '<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Cetak - ' . h($config['app_name']) . '</title>';
    echo '<style>
        body{margin:0;font-family:system-ui,-apple-system,Segoe UI,Roboto,Ubuntu,Cantarell,Noto Sans,Arial,sans-serif;background:#f3f5fa}
        .noprint{padding:16px;text-align:center}
        .btn{appearance:none;border:1px solid #cfd7ee;background:#fff;color:#111;padding:10px 12px;border-radius:10px;font-weight:650;cursor:pointer}
        .btn.primary{border-color:#5b8cff;background:linear-gradient(180deg, rgba(91,140,255,.18), rgba(91,140,255,.08))}
        .print-wrap{max-width:920px;margin:0 auto;padding:18px}
        .paper{background:#fff;color:#111;border-radius:12px;padding:22px;border:1px solid #e2e7f3;font-size:12pt}
        .letterhead{display:flex;gap:12px;align-items:center;margin:0 0 10px}
        .lhlogo{width:70px;flex:0 0 70px}
        .lhlogo img{width:70px;height:70px;object-fit:contain;display:block}
        .lhtext{flex:1;text-align:center}
        .lh1{font-weight:750;font-size:14px;letter-spacing:.2px}
        .lh2{font-weight:850;font-size:18px;letter-spacing:.6px;margin-top:2px}
        .lh3{font-size:12.5px;margin-top:2px}
        .lh4{font-size:12.5px;margin-top:2px}
        .doubleline{border-top:3px double #111;margin-top:8px;margin-bottom:18px}
        .docsub{text-align:center;font-size:12.5px;margin:2px 0 48px}
        h1{margin:10px 0 6px;font-size:20px;text-align:center}
        .meta{color:#333;font-size:12.5px;margin-bottom:16px;line-height:1.55}
        table{width:100%;border-collapse:collapse}
        td{padding:7px 8px;border-bottom:none;font-size:13.5px;vertical-align:top}
        td.key{width:210px;color:#333}
        .stamp{margin-top:14px;display:flex;justify-content:flex-end}
        .box{width:52%;border:none;padding:12px;border-radius:10px;min-height:150px;position:relative}
        .box{text-align:center}
        .place-date{margin:0 0 6px}
        .role{font-weight:700;margin:0 0 8px;white-space:nowrap;font-size:12.5px}
        .sigarea{position:relative;margin-top:18px;height:90px}
        .sigarea{width:330px;margin-left:auto;margin-right:auto}
        .sigarea .stampimg{position:absolute;left:0;bottom:0;width:110px;height:auto;opacity:.92}
        .sigarea .sigimg{position:absolute;left:62px;bottom:28px;max-width:280px;max-height:72px;height:auto;width:auto;display:block}
        .line{margin-top:2px}
        .nameuline{display:inline-block;border-bottom:1px solid #111;padding:0 10px 2px}
        @page{size:A4;margin:0}
        @media print{
            html,body{background:#fff;width:210mm;height:297mm}
            .noprint{display:none}
            .print-wrap{max-width:none;margin:0;padding:0}
            .paper{box-sizing:border-box;width:210mm;min-height:297mm;border:none;border-radius:0;padding:15mm 25mm 25mm 30mm;font-size:12pt}
        }
    </style></head><body>';
    echo '<div class="noprint"><button class="btn primary" onclick="window.print()">Cetak</button> <a class="btn" href="?p=reveal">Kembali</a></div>';
    echo '<div class="print-wrap"><div class="paper">';
    $logoHtml = $instLogo !== '' ? '<div class="lhlogo"><img src="' . h($instLogo) . '" alt="Logo"></div>' : '<div class="lhlogo"></div>';
    echo '<div class="letterhead">
        ' . $logoHtml . '
        <div class="lhtext">
            <div class="lh1">' . h($lh1) . '</div>
            <div class="lh2">' . h($lh2) . '</div>
            <div class="lh3">' . h($lh3) . '</div>
            <div class="lh4">' . h($lh4) . '</div>
        </div>
    </div>
    <div class="doubleline"></div>';
    echo '<h1>' . h($docTitle) . '</h1>';
    if (trim($docSub) !== '') {
        echo '<div class="docsub">' . h($docSub) . '</div>';
    }
    echo '<div class="meta">Yang bertanda tangan di bawah ini Kepala Sekolah ' . h($instSchool) . ' menyatakan dengan sebenar-benarnya bahwa :</div>';
    echo '<table>
        <tr><td class="key">Nama</td><td>' . h((string)$profile['name']) . '</td></tr>
        <tr><td class="key">Tempat Lahir</td><td>' . h((string)$profile['birthplace']) . '</td></tr>
        <tr><td class="key">Tanggal Lahir</td><td>' . h(date('d-m-Y', strtotime((string)$profile['birthdate']))) . '</td></tr>
        <tr><td class="key">Kelas</td><td>' . h((string)$profile['class']) . '</td></tr>
        <tr><td class="key">NISN</td><td>' . h((string)$student['nisn']) . '</td></tr>
        <tr><td class="key">NIS</td><td>' . h($nisDisplay) . '</td></tr>
        <tr><td class="key">Dinyatakan</td><td><strong>LULUS</strong></td></tr>
    </table>';
    $sigHtml = '';
    $stampHtml = $instStamp !== '' ? '<img class="stampimg" src="' . h($instStamp) . '" alt="Stempel">' : '';
    $headName = trim((string)$instHead);
    $nipLine = $instNip !== '' ? 'NIP: ' . h($instNip) : 'NIP:';
    $signDateDisplay = '02 Juni 2026';
    echo '<div class="stamp">
        <div class="box">
            <div class="place-date">' . h($instCity) . ', ' . h($signDateDisplay) . '</div>
            <div class="role">Kepala ' . h($instSchool) . '</div>
            <div class="sigarea">' . $stampHtml . $sigHtml . '</div>
            <div class="line"><span class="nameuline">' . h($headName) . '</span></div>
            <div>' . $nipLine . '</div>
        </div>
    </div>';
    echo '</div></div></body></html>';
    exit;
}

http_response_code(404);
echo 'Halaman tidak ditemukan.';
