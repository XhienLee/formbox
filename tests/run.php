<?php
// Run with: php tests/run.php   (needs curl and pdo_sqlite)
declare(strict_types=1);
$root = dirname(__DIR__);
$work = sys_get_temp_dir() . '/formbox-test-' . bin2hex(random_bytes(4));
mkdir("$work/data", 0700, true);
putenv("FORMBOX_DATA_DIR=$work/data");
putenv("FORMBOX_MAIL_LOG=$work/mail.log");
$passed = $failed = 0;
function check(string $name, bool $ok, string $info = ''): void {
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok || $info === '' ? '' : "  ($info)") . "\n";
}
require "$root/lib.php";

check('origin: paths and case are dropped', fb_origin('HTTPS://Example.com/a/b?x') === 'https://example.com' && fb_origin('http://a.com:8080/x') === 'http://a.com:8080');
check('origin: junk and other schemes are empty', fb_origin('javascript:alert(1)') === '' && fb_origin('not a url') === '' && fb_origin('ftp://a.com') === '');
[$f, $e] = fb_fields(['name' => 'Ann', '_gotcha' => '', '_secret' => 'x', 'tags' => ['a', 'b'], 'csrf' => 'zzz']);
check('fields: reserved names are dropped, arrays joined', $f === ['name' => 'Ann', 'tags' => 'a, b'] && $e === '');
check('fields: too long, too many and too big are refused', fb_fields(['a' => str_repeat('x', 5001)])[1] !== '' && fb_fields(array_fill_keys(array_map(fn($i) => "f$i", range(1, 41)), 'x'))[1] !== '' && fb_fields(array_fill_keys(array_map(fn($i) => "f$i", range(1, 10)), str_repeat('y', 4000)))[1] !== '');
check('spam: many links or the hidden field mean spam', fb_spam_reason(['m' => 'http://a http://b http://c http://d'], []) === 'too many links' && fb_spam_reason(['m' => 'hi'], ['_gotcha' => 'bot']) === 'honeypot' && fb_spam_reason(['m' => 'See https://a.com please'], []) === '');
check('csv: formulas are neutralised', fb_csv_safe('=HYPERLINK("x")') === "'=HYPERLINK(\"x\")" && fb_csv_safe('+1') === "'+1" && fb_csv_safe('@a') === "'@a" && fb_csv_safe('hello') === 'hello');

$port = 19800 + random_int(0, 150);
$web = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $root], [0 => ['pipe', 'r'], 1 => ['file', "$work/w.log", 'a'], 2 => ['file', "$work/w.log", 'a']], $pipes, $root, ['FORMBOX_DATA_DIR' => "$work/data", 'FORMBOX_MAIL_LOG' => "$work/mail.log", 'FORMBOX_PER_IP_10MIN' => '14', 'PHP_CLI_SERVER_WORKERS' => '4'] + getenv());
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $path, ?array $post = null, array $headers = [], string $jar = 'jar', string $method = ''): array {
    global $port, $work;
    $c = curl_init("http://127.0.0.1:$port/$path");
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIEFILE => "$work/$jar", CURLOPT_COOKIEJAR => "$work/$jar", CURLOPT_PROXY => '', CURLOPT_HTTPHEADER => $headers]);
    if ($method !== '') curl_setopt($c, CURLOPT_CUSTOMREQUEST, $method);
    if ($post !== null) curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post));
    $raw = curl_exec($c); $n = curl_getinfo($c, CURLINFO_HEADER_SIZE);
    $o = ['status' => curl_getinfo($c, CURLINFO_RESPONSE_CODE), 'headers' => substr((string) $raw, 0, $n), 'body' => substr((string) $raw, $n)];
    curl_close($c);
    return $o;
}
$csrf = fn(string $html) => preg_match('/name="csrf" value="([0-9a-f]+)"/', $html, $m) ? $m[1] : '';
$mail = fn() => array_map(fn($l) => json_decode($l, true), array_filter(explode("\n", (string) @file_get_contents("$work/mail.log"))));
try {
    $tok = $csrf(req('admin.php')['body']);
    file_put_contents("$work/data/admin.hash", password_hash('correct horse battery', PASSWORD_DEFAULT));
    check('admin: wrong password refused', req('admin.php', ['csrf' => $tok, 'do' => 'login', 'password' => 'nope'])['status'] === 401);
    check('admin: forged form refused', req('admin.php', ['csrf' => 'bad', 'do' => 'create', 'name' => 'x', 'emails' => 'a@b.com'], [], 'other')['status'] === 403);
    check('admin: actions need a login', req('admin.php', ['csrf' => $tok, 'do' => 'create', 'name' => 'x', 'emails' => 'a@b.com'])['status'] === 401);
    check('admin: right password logs in', req('admin.php', ['csrf' => $tok, 'do' => 'login', 'password' => 'correct horse battery'])['status'] === 302);
    $tok = $csrf(req('admin.php')['body']);
    $bad = fn(array $x) => req('admin.php', array_replace(['csrf' => $tok, 'do' => 'create', 'name' => 'Contact', 'emails' => 'owner@example.com', 'origins' => 'https://site.example', 'redirect' => ''], $x))['body'];
    check('admin: a form needs a name and a real email', str_contains($bad(['name' => ' ']), 'Give the form a name') && str_contains($bad(['emails' => 'nonsense']), 'valid email') && str_contains($bad(['redirect' => 'javascript:alert(1)']), 'full web address'));
    $made = req('admin.php', ['csrf' => $tok, 'do' => 'create', 'name' => 'Contact', 'emails' => 'owner@example.com, boss@example.com', 'origins' => 'https://site.example/', 'redirect' => '']);
    preg_match('/f=([0-9a-f]{12})/', $made['headers'], $mm);
    $id = $mm[1] ?? '';
    check('admin: a form is created and shows the embed code', $made['status'] === 302 && $id !== '' && str_contains(req("admin.php?f=$id&made=1")['body'], '_gotcha') && str_contains(req("admin.php?f=$id")['body'], "submit.php?f=$id"));

    $site = ['Origin: https://site.example'];
    $send = fn(array $post, array $h = [], ?string $fid = null) => req('submit.php?f=' . ($fid ?? $id), $post, $h, 'visitor');
    $r = $send(['name' => 'Ann', 'email' => 'ann@example.com', 'message' => "Hello\nthere"], $site);
    check('submit: a message is accepted and thanked', $r['status'] === 200 && str_contains($r['body'], 'Thank you'));
    $m = $mail();
    check('submit: every owner gets an email with the fields', count($m) === 2 && $m[0]['to'] === 'owner@example.com' && $m[1]['to'] === 'boss@example.com' && str_contains($m[0]['body'], 'Ann') && str_contains($m[0]['body'], "Hello\nthere") && $m[0]['subject'] === 'New message: Contact');
    check('submit: the visitor email becomes Reply-To', $m[0]['replyTo'] === 'ann@example.com');
    $json = $send(['name' => 'Bo', 'message' => 'hi'], array_merge($site, ['Accept: application/json']));
    check('submit: json callers get json and CORS for their site', $json['status'] === 200 && trim($json['body']) === '{"ok":true}' && stripos($json['headers'], 'access-control-allow-origin: https://site.example') !== false);
    $other = $send(['name' => 'Eve', 'message' => 'x'], ['Origin: https://evil.example', 'Accept: application/json']);
    check('submit: another website is refused', $other['status'] === 403 && stripos($other['headers'], 'access-control-allow-origin') === false);
    check('submit: no Origin at all is refused when origins are set', $send(['name' => 'x'], ['Accept: application/json'])['status'] === 403);
    check('submit: the Referer works when Origin is missing', $send(['name' => 'Ref', 'message' => 'y'], ['Referer: https://site.example/contact', 'Accept: application/json'])['status'] === 200);
    $before = count($mail());
    $honey = $send(['name' => 'Bot', 'message' => 'buy', '_gotcha' => 'x'], array_merge($site, ['Accept: application/json']));
    check('spam: a robot is told it worked but nothing is kept or sent', $honey['status'] === 200 && count($mail()) === $before && (int) fb_db()->query('SELECT COUNT(*) FROM submissions WHERE data LIKE "%Bot%"')->fetchColumn() === 0);
    $links = $send(['name' => 'Sam', 'message' => 'http://a.com http://b.com http://c.com http://d.com'], array_merge($site, ['Accept: application/json']));
    check('spam: a link-stuffed message is saved as spam without an email', $links['status'] === 200 && count($mail()) === $before && (int) fb_db()->query('SELECT COUNT(*) FROM submissions WHERE spam = 1')->fetchColumn() === 1);
    check('submit: unknown forms are 404 and bad ids are not looked up', $send(['a' => 'b'], $site, 'ffffffffffff')['status'] === 404 && $send(['a' => 'b'], $site, urlencode("x' OR '1'='1"))['status'] === 404);
    check('submit: only POST works', req("submit.php?f=$id")['status'] === 405);
    $pre = req("submit.php?f=$id", null, ['Origin: https://site.example', 'Access-Control-Request-Method: POST'], 'visitor', 'OPTIONS');
    check('submit: the browser preflight is answered', $pre['status'] === 204 && stripos($pre['headers'], 'access-control-allow-methods') !== false);
    check('submit: an empty form is refused', $send(['_gotcha' => ''], array_merge($site, ['Accept: application/json']))['status'] === 400);
    check('submit: a huge field is refused', $send(['message' => str_repeat('a', 6000)], array_merge($site, ['Accept: application/json']))['status'] === 413);
    $inj = $send(['name' => "Eve\r\nBcc: spy@example.com", 'email' => "x@y.com\r\nBcc: spy@example.com", 'message' => '<script>alert(1)</script>'], array_merge($site, ['Accept: application/json']));
    check('mail: header injection through fields does not work', $inj['status'] === 200 && !str_contains(json_encode(array_column($mail(), 'to')), 'spy@') && !str_contains(json_encode(array_column($mail(), 'replyTo')), 'spy@'));

    $inbox = req("admin.php?f=$id")['body'];
    check('inbox: messages are listed and escaped', str_contains($inbox, 'Ann') && str_contains($inbox, '&lt;script&gt;alert(1)&lt;/script&gt;') && !str_contains($inbox, '<script>alert'));
    check('inbox: the tabs show the real counts', preg_match('/Messages \\((\\d+)\\)/', $inbox, $cm) && (int) $cm[1] >= 4 && preg_match('/Spam \\((\\d+)\\)/', $inbox, $sm) && (int) $sm[1] === 1);
    check('inbox: spam is kept apart', str_contains(req("admin.php?f=$id&view=spam")['body'], 'too many links') && !str_contains($inbox, 'too many links'));
    $row = (int) fb_db()->query('SELECT id FROM submissions WHERE spam = 1')->fetchColumn();
    req('admin.php', ['csrf' => $tok, 'do' => 'notspam', 'id' => (string) $row]);
    check('inbox: not spam moves it back', (int) fb_db()->query("SELECT spam FROM submissions WHERE id = $row")->fetchColumn() === 0);
    req('admin.php', ['csrf' => $tok, 'do' => 'delete', 'id' => (string) $row]);
    check('inbox: delete removes it', (int) fb_db()->query("SELECT COUNT(*) FROM submissions WHERE id = $row")->fetchColumn() === 0);
    $csv = req("export.php?f=$id");
    check('export: csv has the columns and neutralises formulas', $csv['status'] === 200 && str_contains($csv['headers'], 'text/csv') && str_contains($csv['body'], 'Date,Spam,name,email,message'));
    $send(['name' => '=cmd|calc', 'message' => 'x'], array_merge($site, ['Accept: application/json']));
    check('export: a formula in a field is defanged', str_contains(req("export.php?f=$id")['body'], "'=cmd|calc"));
    check('export: needs a login', req("export.php?f=$id", null, [], 'anon')['status'] === 401);
    req('admin.php', ['csrf' => $tok, 'do' => 'update', 'f' => $id, 'name' => 'Contact', 'emails' => 'new@example.com', 'origins' => '', 'redirect' => 'https://site.example/thanks']);
    $red = req('submit.php?f=' . $id, ['name' => 'Redir', 'message' => 'x'], [], 'visitor2');
    check('settings: with no origins any site works, and the thank-you page redirects', $red['status'] === 303 && str_contains($red['headers'], 'Location: https://site.example/thanks') && stripos($red['headers'], 'access-control-allow-origin: *') !== false);
    check('page: the pages are served with a strict policy', preg_match("/content-security-policy:[^\n]*default-src 'none'/i", req('')['headers']) === 1);
    check('page: private files are not served', req('core.php')['body'] === '' && req('admin-password.php')['status'] === 404);
    for ($i = 0; $i < 16; $i++) $r = req('submit.php?f=' . $id, ['name' => "flood$i"], ['Accept: application/json'], 'visitor3');
    check('limit: a flood is slowed down', $r['status'] === 429);
    req('admin.php', ['csrf' => $tok, 'do' => 'delete_form', 'f' => $id]);
    check('admin: deleting a form deletes its messages', (int) fb_db()->query('SELECT COUNT(*) FROM submissions')->fetchColumn() === 0 && fb_form($id) === null);
} finally {
    proc_terminate($web); proc_close($web);
    exec('rm -rf ' . escapeshellarg($work));
}
echo "$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
