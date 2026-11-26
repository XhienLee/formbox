<?php
declare(strict_types=1);


function fb_env(string $k, string $d = ''): string { $v = getenv($k); return $v === false || $v === '' ? $d : $v; }
function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

function fb_data_dir(): string {
    $dir = fb_env('FORMBOX_DATA_DIR', dirname(__DIR__) . '/formbox_data');
    if (str_starts_with(rtrim(realpath($dir) ?: $dir, '/') . '/', rtrim(realpath(__DIR__) ?: __DIR__, '/') . '/')) throw new RuntimeException('FORMBOX_DATA_DIR must be outside the web folder.');
    if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) throw new RuntimeException('Cannot create the data folder.');
    return $dir;
}

function fb_db(): PDO {
    static $db;
    if ($db) return $db;
    $dir = fb_data_dir();
    $db = new PDO('sqlite:' . $dir . '/formbox.db');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->exec('PRAGMA busy_timeout = 5000');
    $db->exec('CREATE TABLE IF NOT EXISTS hits (bucket TEXT NOT NULL, who TEXT NOT NULL, at INTEGER NOT NULL)');
    $db->exec('CREATE INDEX IF NOT EXISTS hits_idx ON hits (bucket, who, at)');
    $db->exec('CREATE TABLE IF NOT EXISTS settings (k TEXT PRIMARY KEY, v TEXT NOT NULL)');
    fb_schema($db);
    if (!file_exists($dir . '/secret')) file_put_contents($dir . '/secret', bin2hex(random_bytes(32)));
    @chmod($dir . '/secret', 0600);
    return $db;
}

function fb_secret(): string { fb_db(); return trim((string) file_get_contents(fb_data_dir() . '/secret')); }
function fb_setting(string $k, string $d = ''): string { $q = fb_db()->prepare('SELECT v FROM settings WHERE k = ?'); $q->execute([$k]); $v = $q->fetchColumn(); return $v === false ? $d : (string) $v; }
function fb_set(string $k, string $v): void { fb_db()->prepare('INSERT INTO settings (k, v) VALUES (?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v')->execute([$k, $v]); }

function fb_client(): string {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0';
    $net = str_contains($ip, ':') ? implode(':', array_slice(explode(':', $ip), 0, 4)) : $ip;
    return hash_hmac('sha256', $net, fb_secret());
}

function fb_limit(string $bucket, int $max, int $window, ?string $who = null): bool {
    $db = fb_db();
    $who ??= fb_client();
    $db->prepare('DELETE FROM hits WHERE at < ?')->execute([time() - 86400]);
    $q = $db->prepare('SELECT COUNT(*) FROM hits WHERE bucket = ? AND who = ? AND at > ?');
    $q->execute([$bucket, $who, time() - $window]);
    if ((int) $q->fetchColumn() >= $max) return false;
    $db->prepare('INSERT INTO hits (bucket, who, at) VALUES (?, ?, ?)')->execute([$bucket, $who, time()]);
    return true;
}

function fb_headers(): void {
    header("Content-Security-Policy: default-src 'none'; style-src 'self'; font-src 'self'; img-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header('Cross-Origin-Opener-Policy: same-origin');
    if (!empty($_SERVER['HTTPS'])) header('Strict-Transport-Security: max-age=31536000');
}

function fb_session(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
    session_name('formbox');
    session_start();
    $_SESSION['csrf'] ??= bin2hex(random_bytes(16));
}
function fb_csrf(): string { fb_session(); return $_SESSION['csrf']; }
function fb_csrf_field(): string { return '<input type="hidden" name="csrf" value="' . h(fb_csrf()) . '">'; }
function fb_csrf_ok(): bool { fb_session(); return hash_equals($_SESSION['csrf'], (string) ($_POST['csrf'] ?? '')); }


function fb_admin_hash(): ?string { $f = fb_data_dir() . '/admin.hash'; return is_file($f) ? trim((string) file_get_contents($f)) : null; }
function fb_is_admin(): bool { fb_session(); return !empty($_SESSION['admin']); }

function fb_admin_login(string $password): string {
    $hash = fb_admin_hash();
    if ($hash === null) return 'No admin password is set yet. On the server run: php admin-password.php';
    if (!fb_limit('login', 5, 900)) return 'Too many tries. Please wait 15 minutes.';
    if (!password_verify($password, $hash)) return 'That password is not right.';
    fb_session();
    session_regenerate_id(true);
    $_SESSION['admin'] = true;
    return '';
}

function fb_admin_logout(): void { fb_session(); $_SESSION = []; session_destroy(); }


function fb_mail(string $to, string $subject, string $body, string $replyTo = ''): bool {
    $to = trim($to);
    if (!filter_var($to, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $to)) return false;
    $subject = preg_replace('/[\r\n]+/', ' ', $subject);
    $replyTo = trim($replyTo);
    if ($replyTo !== '' && (!filter_var($replyTo, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $replyTo))) $replyTo = '';
    if (isset($GLOBALS['fb_mailer'])) return (bool) ($GLOBALS['fb_mailer'])($to, $subject, $body, $replyTo);
    if (($log = fb_env('FORMBOX_MAIL_LOG')) !== '') {
        return file_put_contents($log, json_encode(compact('to', 'subject', 'body', 'replyTo')) . "\n", FILE_APPEND | LOCK_EX) !== false;
    }
    $from = fb_env('FORMBOX_MAIL_FROM');
    $headers = "Content-Type: text/plain; charset=UTF-8\r\nMIME-Version: 1.0";
    if (filter_var($from, FILTER_VALIDATE_EMAIL)) $headers .= "\r\nFrom: $from";
    if ($replyTo !== '') $headers .= "\r\nReply-To: $replyTo";
    return @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', str_replace("\r\n", "\n", $body), $headers);
}
function fb_emails(string $list): array {
    return array_values(array_unique(array_filter(array_map('trim', preg_split('/[,\s;]+/', $list) ?: []), fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL) && !preg_match('/[\r\n]/', $e))));
}


function fb_page(string $title, callable $body, array $opt = []): void {
    fb_headers();
    header('Cache-Control: no-store');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="color-scheme" content="light dark">';
    echo '<meta name="robots" content="' . (($opt['index'] ?? false) ? 'index,follow' : 'noindex,nofollow') . '">';
    if (!empty($opt['refresh'])) echo '<meta http-equiv="refresh" content="' . (int) $opt['refresh'] . '">';
    echo '<title>' . h($title) . '</title><link rel="stylesheet" href="app.css"></head><body>';
    echo '<header class="bar"><a class="brand" href="' . h($opt['home'] ?? './') . '">' . h($opt['brand'] ?? 'Formbox') . '</a>';
    if (!empty($opt['nav'])) echo '<nav class="nav">' . $opt['nav'] . '</nav>';
    echo '</header><main class="page">';
    $body();
    echo '</main><footer class="footer"><div class="footer-in"><span>' . h($opt['footer'] ?? 'Formbox is free and open source.') . '</span><span>Made by Ninth Life Labs</span></div></footer></body></html>';
}

function fb_login_form(string $error = ''): void {
    fb_page('Log in', function () use ($error) { ?>
        <h1>Log in</h1>
        <form method="post" class="card narrow">
            <?= fb_csrf_field() ?>
            <label class="label" for="pw">Admin password</label>
            <input class="input" id="pw" type="password" name="password" autocomplete="current-password" required autofocus>
            <?php if ($error): ?><p class="error" role="alert"><?= h($error) ?></p><?php endif; ?>
            <button class="btn" type="submit" name="do" value="login">Log in</button>
        </form>
    <?php });
}
