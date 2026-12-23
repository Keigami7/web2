<?php
declare(strict_types=1);
/* =========================================================
   Sistem Autentikasi + Panel Admin (PHP 8+ & SQLite)
   Satu file. Database dibuat otomatis di folder ./data
   ========================================================= */

/* ---------- KONFIGURASI ---------- */
const ADMIN_USER     = 'admin';       // username admin awal
const ADMIN_PASS     = 'Admin123!';   // password admin awal (akan diminta ganti)
const SESSION_MIN    = 60;            // sesi habis setelah tidak aktif (menit)
const MAX_ATTEMPTS   = 5;             // batas gagal login
const LOCK_MIN       = 5;             // lama terkunci (menit)
const ALLOW_REGISTER = true;          // izinkan pendaftaran publik (role: user)
const DB_DIR         = __DIR__ . '/data';
const MAX_SITES      = 10;            // batas jumlah situs di dashboard

/* ---------- SESI & HEADER ---------- */
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
session_set_cookie_params(['httponly' => true, 'secure' => $https, 'samesite' => 'Lax']);
date_default_timezone_set('Asia/Jakarta');   // ubah sesuai zona waktu Anda
session_start();
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
$nonce = base64_encode(random_bytes(16));
header("Content-Security-Policy: default-src 'self'; style-src 'unsafe-inline'; script-src 'nonce-$nonce'; frame-src https:; form-action 'self'; base-uri 'none'");

/* ---------- DATABASE ---------- */
function db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    if (!is_dir(DB_DIR)) {
        mkdir(DB_DIR, 0750, true);
        file_put_contents(DB_DIR . '/.htaccess', "Require all denied\nDeny from all\n");
    }
    $pdo = new PDO('sqlite:' . DB_DIR . '/app.sqlite', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec("CREATE TABLE IF NOT EXISTS users(
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        username TEXT NOT NULL UNIQUE COLLATE NOCASE,
        name TEXT NOT NULL,
        role TEXT NOT NULL DEFAULT 'user',
        pass TEXT NOT NULL,
        must_change INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS attempts(k TEXT PRIMARY KEY, n INTEGER, until INTEGER)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS feedback(
        id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, message TEXT NOT NULL,
        is_read INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS sites(id INTEGER PRIMARY KEY, name TEXT NOT NULL, url TEXT NOT NULL)");
    if ((int)$pdo->query("PRAGMA user_version")->fetchColumn() === 0) {   // seed sekali saja
        $ins = $pdo->prepare("INSERT OR IGNORE INTO sites(id,name,url) VALUES(?,?,?)");
        foreach ([1, 2, 3] as $i) $ins->execute([$i, "Situs $i", 'https://example.com']);   // ganti lewat panel admin
        $pdo->exec("PRAGMA user_version = 1");
    }
    if ((int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn() === 0) {
        $pdo->prepare("INSERT INTO users(username,name,role,pass,must_change) VALUES(?,?,?,?,1)")
            ->execute([ADMIN_USER, 'Administrator', 'admin', password_hash(ADMIN_PASS, PASSWORD_DEFAULT)]);
    }
    return $pdo;
}

/* ---------- HELPER ---------- */
function brand(): string {
    return '<div class="brand"><span class="logo"><svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path d="M5 2.5v17l4.6-4.2 3 6.4 2.6-1.2-3-6.2 6.3-.5z" fill="#fff"/></svg></span><span>MR.Redirected</span></div>';
}
function e(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function redirect(): never { header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?')); exit; }
function flash(string $type, string $msg): void { $_SESSION['flash'] = [$type, $msg]; }
function csrf(): string { return $_SESSION['csrf'] ??= bin2hex(random_bytes(32)); }
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . csrf() . '">'; }

function me(): ?array {
    if (empty($_SESSION['uid'])) return null;
    if (time() - ($_SESSION['t'] ?? 0) > SESSION_MIN * 60) { logout(); return null; }
    $_SESSION['t'] = time();
    $st = db()->prepare("SELECT * FROM users WHERE id=?");
    $st->execute([$_SESSION['uid']]);
    $u = $st->fetch();
    if (!$u) { logout(); return null; }
    return $u;
}
function logout(): void {
    $_SESSION = [];
    session_regenerate_id(true);
}
function admin_count(): int { return (int)db()->query("SELECT COUNT(*) FROM users WHERE role='admin'")->fetchColumn(); }
function validate_new(string $username, string $name, string $pass): ?string {
    if (!preg_match('/^[A-Za-z0-9_]{3,20}$/', $username)) return 'Username 3–20 karakter: huruf, angka, atau garis bawah.';
    if ($name === '' || mb_strlen($name) > 60) return 'Nama lengkap wajib diisi (maks. 60 karakter).';
    if (!strong($pass)) return 'Password minimal 8 karakter dan mengandung huruf serta angka.';
    $st = db()->prepare("SELECT 1 FROM users WHERE username=?"); $st->execute([$username]);
    return $st->fetch() ? 'Username sudah dipakai.' : null;
}
function strong(string $p): bool { return strlen($p) >= 8 && preg_match('/[A-Za-z]/', $p) && preg_match('/\d/', $p); }
function create_user(string $username, string $name, string $pass, string $role): void {
    db()->prepare("INSERT INTO users(username,name,role,pass) VALUES(?,?,?,?)")
        ->execute([$username, $name, $role === 'admin' ? 'admin' : 'user', password_hash($pass, PASSWORD_DEFAULT)]);
}

/* ---------- PROSES FORM (POST) ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals(csrf(), (string)($_POST['csrf'] ?? ''))) { http_response_code(419); exit('Sesi formulir tidak valid. Muat ulang halaman.'); }
    $a = (string)($_POST['a'] ?? '');
    $u = me();
    $pdo = db();

    if ($a === 'login') {
        $name = trim((string)($_POST['username'] ?? ''));
        $key  = strtolower($name) . '|' . ($_SERVER['REMOTE_ADDR'] ?? '');
        $st = $pdo->prepare("SELECT n, until FROM attempts WHERE k=?"); $st->execute([$key]);
        $at = $st->fetch() ?: ['n' => 0, 'until' => 0];
        if ($at['until'] > time()) {
            flash('err', 'Terlalu banyak percobaan. Coba lagi dalam ' . ceil(($at['until'] - time()) / 60) . ' menit.');
            redirect();
        }
        $st = $pdo->prepare("SELECT * FROM users WHERE username=?"); $st->execute([$name]);
        $row = $st->fetch();
        // verifikasi tetap dijalankan agar waktu respons seragam
        $ok = password_verify((string)($_POST['password'] ?? ''), $row['pass'] ?? '$2y$10$usesomesillystringforsalt$......................................');
        if ($row && $ok) {
            $pdo->prepare("DELETE FROM attempts WHERE k=?")->execute([$key]);
            session_regenerate_id(true);
            $_SESSION['uid'] = (int)$row['id']; $_SESSION['t'] = time();
            if (password_needs_rehash($row['pass'], PASSWORD_DEFAULT))
                $pdo->prepare("UPDATE users SET pass=? WHERE id=?")->execute([password_hash((string)$_POST['password'], PASSWORD_DEFAULT), $row['id']]);
        } else {
            $n = $at['n'] + 1; $until = 0;
            if ($n >= MAX_ATTEMPTS) { $n = 0; $until = time() + LOCK_MIN * 60; }
            $pdo->prepare("INSERT INTO attempts(k,n,until) VALUES(?,?,?) ON CONFLICT(k) DO UPDATE SET n=excluded.n, until=excluded.until")->execute([$key, $n, $until]);
            flash('err', 'Username atau password salah.');
        }
        redirect();
    }

    if ($a === 'register' && ALLOW_REGISTER && !$u) {
        $un = trim((string)$_POST['username']); $nm = trim((string)$_POST['name']); $pw = (string)$_POST['password'];
        if ($err = validate_new($un, $nm, $pw)) { flash('err', $err); $_SESSION['view'] = 'register'; }
        else { create_user($un, $nm, $pw, 'user'); flash('ok', 'Akun dibuat. Silakan masuk.'); unset($_SESSION['view']); }
        redirect();
    }

    if ($a === 'view' && !$u) { $_SESSION['view'] = ($_POST['v'] ?? '') === 'register' ? 'register' : 'login'; redirect(); }

    if (!$u) { redirect(); }   // semua aksi di bawah wajib login

    if ($a === 'logout') { logout(); redirect(); }

    if ($a === 'change_pw') {
        if (!password_verify((string)$_POST['old'], $u['pass'])) flash('err', 'Password lama salah.');
        elseif (!strong((string)$_POST['new'])) flash('err', 'Password baru minimal 8 karakter, berisi huruf dan angka.');
        else {
            $pdo->prepare("UPDATE users SET pass=?, must_change=0 WHERE id=?")->execute([password_hash((string)$_POST['new'], PASSWORD_DEFAULT), $u['id']]);
            session_regenerate_id(true);
            flash('ok', 'Password diperbarui.');
        }
        redirect();
    }

    if ($a === 'send_feedback') {
        $msg = trim((string)($_POST['message'] ?? '')); $len = mb_strlen($msg);
        $st = $pdo->prepare("SELECT COUNT(*) FROM feedback WHERE user_id=? AND created_at > ?");
        $st->execute([$u['id'], date('Y-m-d H:i:s', time() - 3600)]);
        if ($len < 5 || $len > 1000) flash('err', 'Pesan harus 5–1000 karakter.');
        elseif ((int)$st->fetchColumn() >= 5) flash('err', 'Batas 5 pesan per jam tercapai. Coba lagi nanti.');
        else {
            $pdo->prepare("INSERT INTO feedback(user_id,message,created_at) VALUES(?,?,?)")->execute([$u['id'], $msg, date('Y-m-d H:i:s')]);
            flash('ok', 'Terima kasih! Pesan Anda sudah dikirim ke admin.');
        }
        redirect();
    }

    // ---- Aksi khusus admin ----
    if ($u['role'] !== 'admin') { http_response_code(403); exit('Akses ditolak.'); }
    $tid = (int)($_POST['id'] ?? 0);
    $st = $pdo->prepare("SELECT * FROM users WHERE id=?"); $st->execute([$tid]);
    $t = $st->fetch();

    if ($a === 'site_add' || $a === 'site_save') {
        $nm = trim((string)($_POST['name'] ?? '')); $url = trim((string)($_POST['url'] ?? '')); $sid = (int)($_POST['sid'] ?? 0);
        if ($nm === '' || mb_strlen($nm) > 30) flash('err', 'Nama situs wajib diisi (maks. 30 karakter).');
        elseif (!preg_match('~^https://[^\s<>"\']+$~i', $url) || !filter_var($url, FILTER_VALIDATE_URL)) flash('err', 'URL harus valid dan diawali https://');
        elseif ($a === 'site_add') {
            if ((int)$pdo->query("SELECT COUNT(*) FROM sites")->fetchColumn() >= MAX_SITES) flash('err', 'Batas maksimal ' . MAX_SITES . ' situs tercapai.');
            else { $pdo->prepare("INSERT INTO sites(name,url) VALUES(?,?)")->execute([$nm, $url]); flash('ok', "Situs \"$nm\" ditambahkan."); }
        } else { $pdo->prepare("UPDATE sites SET name=?, url=? WHERE id=?")->execute([$nm, $url, $sid]); flash('ok', 'Situs diperbarui.'); }
    } elseif ($a === 'site_del') {
        $pdo->prepare("DELETE FROM sites WHERE id=?")->execute([(int)($_POST['sid'] ?? 0)]);
        flash('ok', 'Situs dihapus.');
    } elseif ($a === 'admin_add') {
        $un = trim((string)$_POST['username']); $nm = trim((string)$_POST['name']); $pw = (string)$_POST['password'];
        if ($err = validate_new($un, $nm, $pw)) flash('err', $err);
        else { create_user($un, $nm, $pw, (string)$_POST['role']); flash('ok', "Pengguna @$un ditambahkan."); }
    } elseif ($a === 'fb_read') {
        $pdo->prepare("UPDATE feedback SET is_read=1-is_read WHERE id=?")->execute([(int)($_POST['fid'] ?? 0)]);
    } elseif ($a === 'fb_del') {
        $pdo->prepare("DELETE FROM feedback WHERE id=?")->execute([(int)($_POST['fid'] ?? 0)]);
        flash('ok', 'Pesan dihapus.');
    } elseif ($t && $a === 'admin_role') {
        if ($t['id'] == $u['id']) flash('err', 'Anda tidak bisa mengubah role akun sendiri.');
        elseif ($t['role'] === 'admin' && admin_count() <= 1) flash('err', 'Harus ada minimal satu admin.');
        else { $pdo->prepare("UPDATE users SET role=? WHERE id=?")->execute([$t['role'] === 'admin' ? 'user' : 'admin', $t['id']]); flash('ok', "Role @{$t['username']} diperbarui."); }
    } elseif ($t && $a === 'admin_reset') {
        if (!strong((string)$_POST['password'])) flash('err', 'Password baru terlalu lemah (min. 8 karakter, huruf + angka).');
        else { $pdo->prepare("UPDATE users SET pass=?, must_change=1 WHERE id=?")->execute([password_hash((string)$_POST['password'], PASSWORD_DEFAULT), $t['id']]); flash('ok', "Password @{$t['username']} direset."); }
    } elseif ($t && $a === 'admin_del') {
        if ($t['id'] == $u['id']) flash('err', 'Anda tidak bisa menghapus akun sendiri.');
        elseif ($t['role'] === 'admin' && admin_count() <= 1) flash('err', 'Harus ada minimal satu admin.');
        else { $pdo->prepare("DELETE FROM users WHERE id=?")->execute([$t['id']]); flash('ok', "Akun @{$t['username']} dihapus."); }
    }
    redirect();
}

/* ---------- TAMPILAN ---------- */
$user = me();
$fl = $_SESSION['flash'] ?? null; unset($_SESSION['flash']);
$view = $_SESSION['view'] ?? 'login';
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>MR.Redirected</title>
<style>
:root{--bg:#f3f5f8;--card:#fff;--ink:#14213d;--mut:#5c6b84;--line:#d9dfe9;--acc:#1f5eff;--accink:#fff;--ok:#0f8a5f;--bad:#c62f3b;--warn:#fff4d6;color-scheme:light}
@media(prefers-color-scheme:dark){:root{--bg:#0f1520;--card:#18212f;--ink:#e8edf6;--mut:#93a1ba;--line:#2a364a;--acc:#5b8cff;--accink:#0b1020;--ok:#38c690;--bad:#ff6b76;--warn:#3a3217;color-scheme:dark}}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--ink);font:16px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif;min-height:100vh,}
main{max-width:820px;margin:0 auto;padding:20px 16px 48px}
.card{background:var(--card);border:1px solid var(--line);border-radius:12px;padding:22px;margin-top:16px}
.auth{max-width:400px;margin:8vh auto 0}
h1{font-size:1.5rem;margin:0 0 4px}h2{font-size:1.15rem;margin:0 0 12px}
p.s{color:var(--mut);margin:0 0 16px}
label{display:block;font-size:.9rem;font-weight:600;margin:12px 0 4px}
input,select{width:100%;padding:10px 12px;border:1px solid var(--line);border-radius:8px;background:var(--bg);color:var(--ink);font:inherit}
input:focus,select:focus,button:focus-visible{outline:2px solid var(--acc);outline-offset:1px}
button{font:inherit;font-weight:600;border:0;border-radius:8px;padding:10px 16px;cursor:pointer;background:var(--acc);color:var(--accink)}
button.g{background:transparent;color:var(--ink);border:1px solid var(--line)}
button.d{background:transparent;color:var(--bad);border:1px solid var(--line)}
button.l{background:none;border:0;padding:0;color:var(--acc)}
button.sm,input.sm{padding:6px 10px;font-size:.85rem}
input.sm{width:150px}
.full{width:100%;margin-top:18px}
.msg{margin-top:12px;padding:10px 12px;border-radius:8px;font-size:.92rem}
.msg.err{background:var(--warn);color:var(--bad)}.msg.ok{background:var(--warn);color:var(--ok)}
.top{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap}
.badge{font-size:.75rem;padding:2px 8px;border-radius:99px;border:1px solid var(--line);color:var(--mut)}
.badge.admin{background:var(--acc);color:var(--accink);border-color:var(--acc)}
.warn{background:var(--warn);border-radius:8px;padding:10px 12px;margin-top:16px;font-size:.92rem}
.sw{text-align:center;margin-top:14px;font-size:.9rem;color:var(--mut)}
.tw{overflow-x:auto}
table{width:100%;border-collapse:collapse;font-size:.92rem}
th,td{text-align:left;padding:10px 8px;border-bottom:1px solid var(--line);white-space:nowrap;vertical-align:middle}
th{color:var(--mut);font-weight:600}
.act{display:flex;gap:6px;align-items:center}.act form{display:flex;gap:6px;margin:0}
.row{display:grid;grid-template-columns:1fr 1fr;gap:10px}
@media(max-width:520px){.row{grid-template-columns:1fr}}
main.wide{max-width:1200px}
[hidden]{display:none!important}
.tabs{display:flex;gap:6px;margin-top:16px;overflow-x:auto;border-bottom:1px solid var(--line)}
.tab{background:transparent;color:var(--mut);border-radius:8px 8px 0 0;padding:10px 16px;white-space:nowrap;border-bottom:3px solid transparent}
.tab.on{color:var(--ink);border-bottom-color:var(--acc)}
.bar{display:flex;justify-content:space-between;gap:12px;padding:10px 0;font-size:.85rem;color:var(--mut)}
.bar span{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.bar a{color:var(--acc);font-weight:600;white-space:nowrap}
iframe{display:block;width:100%;height:calc(100vh - 210px);min-height:480px;border:1px solid var(--line);border-radius:12px;background:#fff}

/* ---------- BRAND & SARAN ---------- */
.brand{display:flex;align-items:center;gap:10px;font-weight:800;font-size:1.3rem;letter-spacing:-.02em;animation:slideDown .5s ease both}
@keyframes slideDown {
    0% {opacity:0;transform:translateY(-12px)}
    100% {opacity:1;transform:translateY(0)}
}
main.wide .brand{margin:4px 0 6px}
.auth .brand{justify-content:center;margin-bottom:18px;font-size:1.5rem}
.logo{width:38px;height:38px;border-radius:11px;display:grid;place-items:center;background:linear-gradient(135deg,#1f5eff,#6a3dff);animation:glow 3s ease-in-out infinite}
@keyframes glow {
    0% {box-shadow:0 0 0 0 rgba(31,94,255,.4)}
    50% {box-shadow:0 0 20px 6px rgba(31,94,255,.4)}
    100% {box-shadow:0 0 0 0 rgba(31,94,255,.4)}
}
.logo svg{animation:cursorMove 3s ease-in-out infinite}
@keyframes cursorMove {
    0% {transform:translate(0,0) rotate(0deg)}
    50% {transform:translate(-2px,2px) rotate(-15deg)}
    100% {transform:translate(0,0) rotate(0deg)}
}
.tab:nth-child(5){animation:fadeUp .4s .42s both}
@keyframe .acts fadeUp {
    0% {opacity:0;transform:translateY(8px)}
    100% {opacity:1;transform:translateY(0)}
}
.dot{display:inline-block;min-width:20px;padding:0 6px;margin-left:4px;border-radius:99px;background:var(--bad);color:#fff;font-size:.72rem;line-height:20px;text-align:center}
textarea{width:100%;padding:10px 12px;border:1px solid var(--line);border-radius:8px;background:var(--bg);color:var(--ink);font:inherit;resize:vertical;transition:box-shadow .2s,border-color .2s}
textarea:focus{outline:2px solid var(--acc);outline-offset:1px;box-shadow:0 0 0 3px color-mix(in srgb,var(--acc) 25%,transparent)}
.fb{border:1px solid var(--line);border-radius:10px;padding:14px;margin-top:12px;animation:fadeUp .4s ease both;transition:border-color .2s}
@keyframes fadeUp {
    0% {opacity:0;transform:translateY(8px)}
    100% {opacity:1;transform:translateY(0)}
}
.fb.new{border-left:4px solid var(--acc)}
.fb:hover{border-color:var(--acc)}
.fb p{margin:8px 0 12px;overflow-wrap:anywhere}
.fh{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.when{margin-left:auto;font-size:.8rem;color:var(--mut)}
/* ---------- ANIMASI TAMBAHAN ---------- */

body::before{content:"";position:fixed;inset:-20%;z-index:-1;pointer-events:none;background:radial-gradient(circle at 50% 50%,rgba(255, 0, 0, 0.16),transparent 42%),radial-gradient(circle at 50% 30%,rgba(255, 255, 255, 0.14),transparent 30%);animation:drift 1s ease-in infinite alternate}
@keyframes drift {
    0% {transform: translate(0,0) rotate(0deg)}
    50% {transform: translate(-10%,10%) rotate(180deg)}
    100% {transform: translate(0,0) rotate(360deg)}
}
button{position:relative;overflow:hidden}
.rip{position:absolute;border-radius:50%;background:rgba(255,255,255,.45);transform:scale(0);opacity:1;animation:ripple .6s ease-out;pointer-events:none}
@keyframes ripple {
    to {transform:scale(4);opacity:0}
}
.card{transition:box-shadow .3s,border-color .3s}
.card:hover{box-shadow:0 12px 32px rgba(20,33,61,.12);border-color:color-mix(in srgb,var(--acc) 40%,var(--line))}
.tabs{position:relative}
.tabs .tab{animation:fadeUp .4s calc(var(--i,0) * .07s + .1s) both}
.tab.on{border-bottom-color:transparent}
.ink{position:absolute;left:0;bottom:0;height:3px;width:0;border-radius:3px;background:var(--acc);transition:transform .38s cubic-bezier(.2,.8,.2,1),width .38s cubic-bezier(.2,.8,.2,1);pointer-events:none}
.dot{animation:pulse 1.8s ease-out infinite}
.srow{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-top:10px;animation:fadeUp .4s ease both}
.srow form{margin:0}
.srow form:first-child{display:flex;gap:8px;flex:1 1 380px;flex-wrap:wrap}
.srow input{flex:1 1 150px;width:auto}
.panel.loading .bar span{background:linear-gradient(90deg,var(--mut),var(--ink),var(--mut));background-size:200% 100%;-webkit-background-clip:text;background-clip:text;color:transparent;animation:shimmer 1.4s linear infinite}
@keyframes shimmer{0%{background-position:200% 0}100%{background-position:-200% 0}}
</style>
</head>
<body>
<main class="<?= $user ? 'wide' : '' ?>">
<?php if ($fl): ?><div class="msg <?= e($fl[0]) ?>" role="alert" style="<?= $user ? '' : 'max-width:400px;margin:24px auto 0' ?>"><?= e($fl[1]) ?></div><?php endif; ?>

<?php if (!$user && $view === 'register' && ALLOW_REGISTER): ?>
  <div class="card auth"><?= brand() ?><h1>Buat akun</h1><p class="s">Akun baru otomatis berperan sebagai user.</p>
  <form method="post" autocomplete="on"><?= csrf_field() ?><input type="hidden" name="a" value="register">
    <label for="n">Nama lengkap</label><input id="n" name="name" autocomplete="name" required>
    <label for="u">Username</label><input id="u" name="username" autocomplete="username" required>
    <label for="p">Password</label><input id="p" name="password" type="password" autocomplete="new-password" required>
    <button class="full">Daftar</button></form>
  <form method="post" class="sw"><?= csrf_field() ?><input type="hidden" name="a" value="view"><input type="hidden" name="v" value="login">Sudah punya akun? <button class="l">Masuk</button></form></div>

<?php elseif (!$user): ?>
  <div class="card auth"><?= brand() ?><h1>Masuk</h1><p class="s">Gunakan akun Anda untuk melanjutkan.</p>
  <form method="post" autocomplete="on"><?= csrf_field() ?><input type="hidden" name="a" value="login">
    <label for="u">Username</label><input id="u" name="username" autocomplete="username" required autofocus>
    <label for="p">Password</label><input id="p" name="password" type="password" autocomplete="current-password" required>
    <button class="full">Masuk</button></form>
  <?php if (ALLOW_REGISTER): ?>
  <form method="post" class="sw"><?= csrf_field() ?><input type="hidden" name="a" value="view"><input type="hidden" name="v" value="register">Belum punya akun? <button class="l">Daftar</button></form>
  <?php endif; ?></div>

<?php else:
  $sites = db()->query("SELECT * FROM sites ORDER BY id")->fetchAll();
  $isAdmin = $user['role'] === 'admin';
  $unread = $isAdmin ? (int)db()->query("SELECT COUNT(*) FROM feedback WHERE is_read=0")->fetchColumn() : 0; ?>
  <?= brand() ?>
  <div class="top"><div><strong><?= e($user['name']) ?></strong>
    <span class="badge <?= $isAdmin ? 'admin' : '' ?>"><?= e($user['role']) ?></span>
    <span class="badge">@<?= e($user['username']) ?></span></div>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="a" value="logout"><button class="g sm">Keluar</button></form></div>

  <?php if ($user['must_change']): ?><div class="warn">Anda masih memakai password sementara. Ganti password di tab Akun sekarang.</div><?php endif; ?>

  <nav class="tabs" role="tablist" <?= $user['must_change'] ? 'data-default="akun"' : '' ?>>
    <span class="ink"></span>
    <?php foreach ($sites as $s): ?>
      <button type="button" role="tab" class="tab" style="--i:<?= $tabi = ($tabi ?? 0) + 1 ?>" data-tab="s<?= (int)$s['id'] ?>"><?= e($s['name']) ?></button>
    <?php endforeach; ?>
    <button type="button" role="tab" class="tab" style="--i:<?= $tabi = ($tabi ?? 0) + 1 ?>" data-tab="saran"><?= $isAdmin ? 'Kotak Saran' : 'Saran' ?><?php if ($unread): ?> <span class="dot"><?= $unread ?></span><?php endif; ?></button>
    <button type="button" role="tab" class="tab" style="--i:<?= $tabi = ($tabi ?? 0) + 1 ?>" data-tab="akun"><?= $isAdmin ? 'Akun &amp; Admin' : 'Akun' ?></button>
  </nav>

  <?php foreach ($sites as $s): ?>
  <section class="panel" id="s<?= (int)$s['id'] ?>" hidden>
    <div class="bar"><span><?= e($s['url']) ?></span>
      <a href="<?= e($s['url']) ?>" target="_blank" rel="noopener noreferrer">Buka di tab baru</a></div>
    <iframe title="<?= e($s['name']) ?>" data-src="<?= e($s['url']) ?>"
      sandbox="allow-scripts allow-same-origin allow-forms allow-popups allow-popups-to-escape-sandbox"
      referrerpolicy="no-referrer"></iframe>
  </section>
  <?php endforeach; ?>

  <section class="panel" id="saran" hidden>
    <div class="card"><h2>Kirim komentar / saran</h2><p class="s">Pesan Anda akan dibaca oleh admin.</p>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="a" value="send_feedback">
      <label for="fm">Pesan</label><textarea id="fm" name="message" rows="4" maxlength="1000" required></textarea>
      <button style="margin-top:14px">Kirim</button></form></div>

    <?php if ($isAdmin):
      $fbs = db()->query("SELECT f.*, u.name, u.username FROM feedback f LEFT JOIN users u ON u.id=f.user_id ORDER BY f.id DESC LIMIT 100")->fetchAll(); ?>
    <div class="card"><h2>Kotak masuk</h2>
    <?php if (!$fbs): ?><p class="s">Belum ada saran masuk.</p><?php endif; ?>
    <?php foreach ($fbs as $f): ?>
      <div class="fb <?= $f['is_read'] ? '' : 'new' ?>">
        <div class="fh"><strong><?= e($f['name'] ?? 'Pengguna terhapus') ?></strong>
          <?php if ($f['username']): ?><span class="badge">@<?= e($f['username']) ?></span><?php endif; ?>
          <?php if (!$f['is_read']): ?><span class="badge admin">Baru</span><?php endif; ?>
          <span class="when"><?= e(substr($f['created_at'], 0, 16)) ?></span></div>
        <p><?= nl2br(e($f['message'])) ?></p>
        <div class="act">
          <form method="post"><?= csrf_field() ?><input type="hidden" name="a" value="fb_read"><input type="hidden" name="fid" value="<?= (int)$f['id'] ?>"><button class="g sm"><?= $f['is_read'] ? 'Tandai belum dibaca' : 'Tandai dibaca' ?></button></form>
          <form method="post" data-confirm="Hapus pesan ini?"><?= csrf_field() ?><input type="hidden" name="a" value="fb_del"><input type="hidden" name="fid" value="<?= (int)$f['id'] ?>"><button class="d sm">Hapus</button></form>
        </div>
      </div>
    <?php endforeach; ?></div>
    <?php else:
      $st = db()->prepare("SELECT message, created_at FROM feedback WHERE user_id=? ORDER BY id DESC LIMIT 20"); $st->execute([$user['id']]);
      $mine = $st->fetchAll(); if ($mine): ?>
    <div class="card"><h2>Riwayat pesan Anda</h2>
    <?php foreach ($mine as $f): ?>
      <div class="fb"><div class="fh"><span class="when"><?= e(substr($f['created_at'], 0, 16)) ?></span></div><p><?= nl2br(e($f['message'])) ?></p></div>
    <?php endforeach; ?></div>
    <?php endif; endif; ?>
  </section>

  <section class="panel" id="akun" hidden>
    <div class="card"><h2>Ganti password</h2>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="a" value="change_pw">
      <div class="row">
        <div><label for="op">Password lama</label><input id="op" name="old" type="password" autocomplete="current-password" required></div>
        <div><label for="np">Password baru</label><input id="np" name="new" type="password" autocomplete="new-password" required></div>
      </div><button style="margin-top:14px">Simpan password</button></form></div>

    <?php if ($isAdmin):
      $all = db()->query("SELECT * FROM users ORDER BY id")->fetchAll(); ?>
    <div class="card"><h2>Kelola situs</h2><p class="s">Maksimal <?= MAX_SITES ?> situs. Wajib https:// dan harus mengizinkan ditampilkan di dalam frame.</p>
    <?php foreach ($sites as $s): $i = (int)$s['id']; ?>
      <div class="srow">
        <form method="post"><?= csrf_field() ?><input type="hidden" name="a" value="site_save"><input type="hidden" name="sid" value="<?= $i ?>">
          <input name="name" value="<?= e($s['name']) ?>" maxlength="30" aria-label="Nama situs" required>
          <input name="url" type="url" value="<?= e($s['url']) ?>" aria-label="URL situs" placeholder="https://" required>
          <button class="g sm">Simpan</button></form>
        <form method="post" data-confirm="Hapus situs ini dari dashboard?"><?= csrf_field() ?><input type="hidden" name="a" value="site_del"><input type="hidden" name="sid" value="<?= $i ?>"><button class="d sm">Hapus</button></form>
      </div>
    <?php endforeach; ?>
    <h2 style="margin-top:24px">Tambah situs</h2>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="a" value="site_add">
      <div class="row">
        <div><label for="nsn">Nama situs</label><input id="nsn" name="name" maxlength="30" required></div>
        <div><label for="nsu">URL</label><input id="nsu" name="url" type="url" placeholder="https://" required></div>
      </div><button style="margin-top:14px">Tambah situs</button></form></div>

    <div class="card"><h2>Kelola pengguna</h2>
    <div class="tw"><table><thead><tr><th>Nama</th><th>Username</th><th>Role</th><th>Aksi</th></tr></thead><tbody>
    <?php foreach ($all as $r): ?>
      <tr><td><?= e($r['name']) ?></td><td>@<?= e($r['username']) ?></td>
      <td><span class="badge <?= $r['role'] === 'admin' ? 'admin' : '' ?>"><?= e($r['role']) ?></span></td>
      <td><div class="act">
        <form method="post"><?= csrf_field() ?><input type="hidden" name="a" value="admin_role"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="g sm">Ubah role</button></form>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="a" value="admin_reset"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
          <input class="sm" name="password" type="password" placeholder="Password baru" aria-label="Password baru untuk <?= e($r['username']) ?>" autocomplete="new-password" required><button class="g sm">Reset</button></form>
        <form method="post" data-confirm="Hapus akun ini? Tindakan ini tidak bisa dibatalkan."><?= csrf_field() ?><input type="hidden" name="a" value="admin_del"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="d sm">Hapus</button></form>
      </div></td></tr>
    <?php endforeach; ?>
    </tbody></table></div></div>

    <div class="card"><h2>Tambah pengguna</h2>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="a" value="admin_add">
      <div class="row">
        <div><label for="an">Nama lengkap</label><input id="an" name="name" required></div>
        <div><label for="au">Username</label><input id="au" name="username" required></div>
        <div><label for="ap">Password</label><input id="ap" name="password" type="password" autocomplete="new-password" required></div>
        <div><label for="ar">Role</label><select id="ar" name="role"><option value="user">user</option><option value="admin">admin</option></select></div>
      </div><button style="margin-top:14px">Tambah pengguna</button></form></div>
    <?php endif; ?>
  </section>

  <script nonce="<?= $nonce ?>">
  (function () {
    document.querySelectorAll('form[data-confirm]').forEach(function (f) {
      f.addEventListener('submit', function (e) { if (!confirm(f.dataset.confirm)) e.preventDefault(); });
    });
    var nav = document.querySelector('.tabs'), tabs = [].slice.call(document.querySelectorAll('.tab'));
    var ink = nav.querySelector('.ink');
    function show(id) {
      tabs.forEach(function (t) { var on = t.dataset.tab === id; t.classList.toggle('on', on); t.setAttribute('aria-selected', on);
        if (on && ink) { ink.style.width = t.offsetWidth + 'px'; ink.style.transform = 'translateX(' + t.offsetLeft + 'px)'; t.scrollIntoView({ inline: 'nearest', block: 'nearest' }); } });
      document.querySelectorAll('.panel').forEach(function (p) { p.hidden = p.id !== id; });
      var f = document.querySelector('#' + id + ' iframe');
      if (f && !f.getAttribute('src')) {
        var pn = f.parentNode;
        var done = function () { pn.classList.remove('loading'); f.classList.add('ready'); };
        pn.classList.add('loading');
        f.addEventListener('load', done);
        setTimeout(done, 8000);
        f.setAttribute('src', f.dataset.src);
      }
      try { sessionStorage.setItem('tab', id); } catch (e) {}
    }
    tabs.forEach(function (t) { t.addEventListener('click', function () { show(t.dataset.tab); }); });
    var start = nav.dataset['default'];
    try { start = start || sessionStorage.getItem('tab'); } catch (e) {}
    if (!tabs.some(function (t) { return t.dataset.tab === start; })) start = tabs[0].dataset.tab;
    show(start);
    window.addEventListener('resize', function () { var a = document.querySelector('.tab.on'); if (a && ink) { ink.style.width = a.offsetWidth + 'px'; ink.style.transform = 'translateX(' + a.offsetLeft + 'px)'; } });
  })();
  </script>
<?php endif; ?>
</main>
<script nonce="<?= $nonce ?>">
document.addEventListener('click', function (e) {
  var b = e.target.closest ? e.target.closest('button') : null;
  if (!b || /\b(l|tab|g|d)\b/.test(b.className)) return;
  var r = b.getBoundingClientRect(), d = Math.max(r.width, r.height) * 2, s = document.createElement('span');
  s.className = 'rip'; s.style.width = s.style.height = d + 'px';
  s.style.left = (e.clientX - r.left - d / 2) + 'px'; s.style.top = (e.clientY - r.top - d / 2) + 'px';
  b.appendChild(s); setTimeout(function () { s.remove(); }, 650);
});
</script>
</body>
</html>