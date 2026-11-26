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

function fb_spam_reason(array $fields, array $post, string $honeypot = '_gotcha'): string {
    if (($post[$honeypot] ?? '') !== '') return 'honeypot';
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
    if ($spamReason !== '') return;
    $reply = '';
    foreach (['email', 'e-mail', 'Email', 'mail'] as $key) if (isset($fields[$key]) && filter_var($fields[$key], FILTER_VALIDATE_EMAIL)) { $reply = $fields[$key]; break; }
    foreach (fb_emails($form['emails']) as $to) fb_mail($to, 'New message: ' . $form['name'], fb_email_body($form, $fields), $reply);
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
