<?php
declare(strict_types=1);
require_once __DIR__ . '/core.php';

const FB_MAX_FIELDS = 40;
const FB_MAX_VALUE = 5000;
const FB_MAX_TOTAL = 20000;

function fb_schema(PDO $db): void {
    $db->exec('CREATE TABLE IF NOT EXISTS forms (id TEXT PRIMARY KEY, name TEXT NOT NULL, emails TEXT NOT NULL DEFAULT "", origins TEXT NOT NULL DEFAULT "", redirect TEXT NOT NULL DEFAULT "", created INTEGER NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS submissions (id INTEGER PRIMARY KEY, form TEXT NOT NULL, at INTEGER NOT NULL, data TEXT NOT NULL, spam INTEGER NOT NULL DEFAULT 0, reason TEXT NOT NULL DEFAULT "", seen INTEGER NOT NULL DEFAULT 0)');
    $db->exec('CREATE INDEX IF NOT EXISTS sub_idx ON submissions (form, spam, at)');
    // later additions, added to databases made by older versions
    $have = array_column($db->query('PRAGMA table_info(forms)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    foreach (['hp' => 'INTEGER NOT NULL DEFAULT 1', 'hp_name' => 'TEXT NOT NULL DEFAULT ""', 'tt' => 'INTEGER NOT NULL DEFAULT 1'] as $col => $def)
        if (!in_array($col, $have, true)) $db->exec("ALTER TABLE forms ADD COLUMN $col $def");
}

/** A fresh trap name for a form. It must start with _ so it never shows up as a field. */
function fb_new_trap(): string { return '_' . bin2hex(random_bytes(4)); }
/** The trap name a form uses. Forms made before random names existed keep using _gotcha. */
function fb_trap_name(array $form): string { return ($form['hp_name'] ?? '') !== '' ? $form['hp_name'] : '_gotcha'; }

function fb_token_sig(string $formId, int $t): string { return hash_hmac('sha256', "tt|$formId|$t", fb_secret()); }
/** Age in seconds of a valid signed token, or null if it is missing, forged or too old to mean anything. */
function fb_token_age(string $formId, array $post): ?int {
    $t = $post['_t'] ?? ''; $s = $post['_s'] ?? '';
    if (!is_string($t) || !is_string($s) || !ctype_digit($t) || strlen($t) > 12) return null;
    if (!hash_equals(fb_token_sig($formId, (int) $t), $s)) return null;
    $age = time() - (int) $t;
    return $age < -60 || $age > 172800 ? null : max(0, $age);
}

function fb_form(string $id): ?array {
    if (!preg_match('/^[0-9a-f]{12}$/', $id)) return null;
    $q = fb_db()->prepare('SELECT * FROM forms WHERE id = ?');
    $q->execute([$id]);
    return $q->fetch(PDO::FETCH_ASSOC) ?: null;
}

function fb_origin(string $url): string {
    $p = parse_url(trim($url));
    if (!$p || empty($p['host']) || !in_array(strtolower($p['scheme'] ?? ''), ['http', 'https'], true)) return '';
    return strtolower($p['scheme']) . '://' . strtolower($p['host']) . (isset($p['port']) ? ':' . $p['port'] : '');
}

function fb_origins(string $list): array {
    return array_values(array_unique(array_filter(array_map('fb_origin', preg_split('/[,\s]+/', $list) ?: []))));
}

function fb_request_origin(): string {
    $o = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($o !== '' && $o !== 'null') return fb_origin($o);
    return fb_origin($_SERVER['HTTP_REFERER'] ?? '');
}

function fb_fields(array $post): array {
    $out = [];
    $total = 0;
    foreach ($post as $k => $v) {
        $k = (string) $k;
        if ($k === '' || $k[0] === '_' || $k === 'csrf') continue;
        if (is_array($v)) $v = implode(', ', array_map(fn($x) => is_scalar($x) ? (string) $x : '', $v));
        $v = (string) $v;
        if (mb_strlen($k) > 60 || mb_strlen($v) > FB_MAX_VALUE) return [[], 'A field is too long.'];
        $v = str_replace("\0", '', $v);
        $total += strlen($k) + strlen($v);
        $out[$k] = $v;
        if (count($out) > FB_MAX_FIELDS || $total > FB_MAX_TOTAL) return [[], 'The form is too big.'];
    }
    return [$out, ''];
}

function fb_spam_reason(array $fields, array $post, array $form = []): string {
    if (($form['hp'] ?? 1) && (($post[fb_trap_name($form)] ?? '') !== '' || ($post['_gotcha'] ?? '') !== '')) return 'honeypot';
    if (($form['tt'] ?? 0) && isset($form['id'])) {
        $age = fb_token_age((string) $form['id'], $post);
        if ($age !== null && $age < (int) fb_env('FORMBOX_MIN_SECONDS', '3')) return 'too fast';
    }
    $all = implode("\n", $fields);
    if (preg_match_all('#https?://|www\.#i', $all) > 3) return 'too many links';
    return '';
}

function fb_email_body(array $form, array $fields): string {
    $lines = ["New message from your form \"{$form['name']}\"", str_repeat('-', 40)];
    foreach ($fields as $k => $v) $lines[] = $k . ":\n" . $v . "\n";
    $lines[] = 'Open your inbox to reply, mark spam or export.';
    return implode("\n", $lines);
}

function fb_store(array $form, array $fields, string $spamReason): void {
    fb_db()->prepare('INSERT INTO submissions (form, at, data, spam, reason) VALUES (?, ?, ?, ?, ?)')
        ->execute([$form['id'], time(), json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $spamReason !== '' ? 1 : 0, $spamReason]);
    fb_purge();
    if ($spamReason !== '') return;
    if (!fb_limit('mail:' . $form['id'], (int) fb_env('FORMBOX_EMAILS_PER_HOUR', '60'), 3600, $form['id'])) {
        fb_db()->prepare('UPDATE submissions SET reason = ? WHERE id = ?')->execute(['not emailed: hourly limit reached', (int) fb_db()->lastInsertId()]);
        return;
    }
    $reply = '';
    foreach (['email', 'e-mail', 'Email', 'mail'] as $key) if (isset($fields[$key]) && filter_var($fields[$key], FILTER_VALIDATE_EMAIL)) { $reply = $fields[$key]; break; }
    foreach (fb_emails($form['emails']) as $to) fb_mail($to, 'New message: ' . $form['name'], fb_email_body($form, $fields), $reply);
}

/** Housekeeping, at most once an hour: robot catches go after 7 days, other spam and messages after the days you set (0 keeps them). */
function fb_purge(bool $force = false): void {
    if (!$force && time() - (int) fb_setting('purged_at', '0') < 3600) return;
    fb_set('purged_at', (string) time());
    $db = fb_db(); $now = time();
    $db->prepare('DELETE FROM submissions WHERE spam = 1 AND reason = ? AND at < ?')->execute(['honeypot', $now - 7 * 86400]);
    if (($d = (int) fb_setting('spam_days', '30')) > 0) $db->prepare('DELETE FROM submissions WHERE spam = 1 AND at < ?')->execute([$now - $d * 86400]);
    if (($d = (int) fb_setting('msg_days', '0')) > 0) $db->prepare('DELETE FROM submissions WHERE spam = 0 AND at < ?')->execute([$now - $d * 86400]);
}

function fb_csv(array $rows, array $columns): string {
    $f = fopen('php://temp', 'w+');
    fputcsv($f, array_merge(['Date', 'Spam'], $columns), ',', '"', '');
    foreach ($rows as $r) {
        $data = json_decode($r['data'], true) ?: [];
        $line = [gmdate('Y-m-d H:i:s', (int) $r['at']), $r['spam'] ? 'yes' : 'no'];
        foreach ($columns as $c) $line[] = fb_csv_safe((string) ($data[$c] ?? ''));
        fputcsv($f, $line, ',', '"', '');
    }
    rewind($f);
    return (string) stream_get_contents($f);
}
function fb_csv_safe(string $v): string { return preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v; }

function fb_columns(array $rows): array {
    $cols = [];
    foreach ($rows as $r) foreach (array_keys(json_decode($r['data'], true) ?: []) as $k) $cols[$k] = true;
    return array_keys($cols);
}
