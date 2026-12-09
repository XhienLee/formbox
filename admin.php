<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';
fb_session();

$msg = $err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!fb_csrf_ok()) { http_response_code(403); exit('The form expired. Go back and try again.'); }
    $do = (string) ($_POST['do'] ?? '');
    if ($do === 'login') {
        $err = fb_admin_login((string) ($_POST['password'] ?? ''));
        if ($err === '') { header('Location: admin.php'); exit; }
        http_response_code(401); fb_login_form($err); exit;
    }
    if (!fb_is_admin()) { http_response_code(401); fb_login_form('Please log in.'); exit; }
    $db = fb_db();
    if ($do === 'logout') { fb_admin_logout(); header('Location: admin.php'); exit; }
    if ($do === 'create' || $do === 'update') {
        $name = trim((string) ($_POST['name'] ?? ''));
        $emails = fb_emails((string) ($_POST['emails'] ?? ''));
        $origins = fb_origins((string) ($_POST['origins'] ?? ''));
        $redirect = trim((string) ($_POST['redirect'] ?? ''));
        $hp = isset($_POST['hp']) ? 1 : 0; $tt = isset($_POST['tt']) ? 1 : 0;
        if ($name === '' || mb_strlen($name) > 80) $err = 'Give the form a name (up to 80 characters).';
        elseif (!$emails) $err = 'Add at least one valid email address for the messages.';
        elseif ($redirect !== '' && fb_origin($redirect) === '') $err = 'The thank-you page must be a full web address, like https://example.com/thanks.';
        elseif (strlen($redirect) > 500) $err = 'The thank-you address is too long.';
        elseif ($do === 'create') {
            if ((int) $db->query('SELECT COUNT(*) FROM forms')->fetchColumn() >= 100) $err = 'You can have up to 100 forms.';
            else {
                $id = bin2hex(random_bytes(6));
                $db->prepare('INSERT INTO forms (id, name, emails, origins, redirect, created, hp, hp_name, tt) VALUES (?, ?, ?, ?, ?, ?, 1, ?, 1)')->execute([$id, $name, implode(', ', $emails), implode(', ', $origins), $redirect, time(), fb_new_trap()]);
                header('Location: admin.php?f=' . $id . '&made=1'); exit;
            }
        } else {
            $db->prepare('UPDATE forms SET name = ?, emails = ?, origins = ?, redirect = ?, hp = ?, tt = ? WHERE id = ?')->execute([$name, implode(', ', $emails), implode(', ', $origins), $redirect, $hp, $tt, (string) ($_POST['f'] ?? '')]);
            $msg = 'Saved.';
        }
    } elseif ($do === 'new_trap') {
        $db->prepare('UPDATE forms SET hp_name = ? WHERE id = ?')->execute([fb_new_trap(), (string) ($_POST['f'] ?? '')]);
        $msg = 'New hidden-field name made. Paste the updated code into your website. The old one still works for now.';
    } elseif ($do === 'retention') {
        $clamp = fn($v) => (string) max(0, min(3650, (int) $v));
        fb_set('spam_days', $clamp($_POST['spam_days'] ?? 30)); fb_set('msg_days', $clamp($_POST['msg_days'] ?? 0));
        fb_purge(true);
        $msg = 'Saved.';
    } elseif ($do === 'delete_form') {
        $f = (string) ($_POST['f'] ?? '');
        $db->prepare('DELETE FROM submissions WHERE form = ?')->execute([$f]);
        $db->prepare('DELETE FROM forms WHERE id = ?')->execute([$f]);
        header('Location: admin.php'); exit;
    } elseif (in_array($do, ['spam', 'notspam', 'delete'], true)) {
        $id = (int) ($_POST['id'] ?? 0);
        if ($do === 'delete') $db->prepare('DELETE FROM submissions WHERE id = ?')->execute([$id]);
        else $db->prepare('UPDATE submissions SET spam = ?, reason = ? WHERE id = ?')->execute([$do === 'spam' ? 1 : 0, $do === 'spam' ? 'marked by you' : '', $id]);
        $msg = 'Done.';
    } elseif ($do === 'clear_spam') {
        $db->prepare('DELETE FROM submissions WHERE form = ? AND spam = 1')->execute([(string) ($_POST['f'] ?? '')]);
        $msg = 'Spam deleted.';
    }
}

if (!fb_is_admin()) { fb_login_form(); exit; }
$db = fb_db();
$nav = '<a href="admin.php">All forms</a><form method="post">' . fb_csrf_field() . '<button name="do" value="logout">Log out</button></form>';
$form = isset($_GET['f']) ? fb_form((string) $_GET['f']) : null;
$self = (kit_is_https() ? 'https' : 'http') . '://' . preg_replace('/[^A-Za-z0-9.:\[\]-]/', '', (string) ($_SERVER['HTTP_HOST'] ?? 'your-server'));
$dir = rtrim(dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/')), '/');

if ($form) {
    $spamView = ($_GET['view'] ?? '') === 'spam';
    $q = $db->prepare('SELECT * FROM submissions WHERE form = ? AND spam = ? ORDER BY at DESC, id DESC LIMIT 200');
    $q->execute([$form['id'], $spamView ? 1 : 0]);
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    $counts = $db->prepare('SELECT spam, COUNT(*) FROM submissions WHERE form = ? GROUP BY spam');
    $counts->execute([$form['id']]);
    $n = array_replace([0 => 0, 1 => 0], $counts->fetchAll(PDO::FETCH_KEY_PAIR));
    $trap = fb_trap_name($form);
    $snippet = "<form action=\"$self$dir/submit.php?f={$form['id']}\" method=\"post\">\n  <input name=\"name\" placeholder=\"Your name\" required>\n  <input name=\"email\" type=\"email\" placeholder=\"Your email\" required>\n  <textarea name=\"message\" placeholder=\"Your message\" required></textarea>\n" . ($form['hp'] ? "  <input name=\"$trap\" tabindex=\"-1\" autocomplete=\"off\" style=\"position:absolute;left:-9999px\" aria-hidden=\"true\">\n" : '') . "  <button type=\"submit\">Send</button>\n</form>" . ($form['tt'] ? "\n<script src=\"$self$dir/token.php?f={$form['id']}&js=1\" defer></script>" : '');
    fb_page($form['name'], function () use ($form, $rows, $n, $spamView, $msg, $err, $snippet, $trap) { ?>
        <p class="back"><a href="admin.php">&larr; All forms</a></p>
        <h1><?= h($form['name']) ?></h1>
        <?php if (isset($_GET['made'])): ?><p class="notice">Your form is ready. Copy the code below into your website.</p><?php endif; ?>
        <?php if ($msg): ?><p class="notice" role="status"><?= h($msg) ?></p><?php endif; ?>
        <?php if ($err): ?><p class="error" role="alert"><?= h($err) ?></p><?php endif; ?>
        <div class="actions"><a class="badge <?= $spamView ? '' : 'ok' ?>" href="admin.php?f=<?= h($form['id']) ?>">Messages (<?= (int) $n[0] ?>)</a> <a class="badge <?= $spamView ? 'spam' : '' ?>" href="admin.php?f=<?= h($form['id']) ?>&amp;view=spam">Spam (<?= (int) $n[1] ?>)</a> <a class="badge" href="export.php?f=<?= h($form['id']) ?>">Download CSV</a></div>
        <?php if (!$rows): ?><p class="muted mt"><?= $spamView ? 'No spam.' : 'No messages yet. They show up here and in your email.' ?></p><?php endif; ?>
        <?php foreach ($rows as $r): $data = json_decode($r['data'], true) ?: []; ?>
        <article class="item <?= $r['spam'] ? 'warn' : 'pass' ?>">
            <p class="muted"><?= h(gmdate('j M Y, H:i', (int) $r['at'])) ?> UTC<?= $r['reason'] !== '' ? ' &middot; ' . h($r['reason']) : '' ?></p>
            <?php foreach ($data as $k => $v): ?><p><strong><?= h((string) $k) ?>:</strong> <?= nl2br(h((string) $v)) ?></p><?php endforeach; ?>
            <form method="post" class="actions"><?= fb_csrf_field() ?><input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                <button class="btn small ghost" name="do" value="<?= $r['spam'] ? 'notspam' : 'spam' ?>"><?= $r['spam'] ? 'Not spam' : 'Mark as spam' ?></button>
                <button class="btn small danger" name="do" value="delete">Delete</button></form>
        </article>
        <?php endforeach; ?>
        <?php if ($spamView && $rows): ?><form method="post" class="mt"><?= fb_csrf_field() ?><input type="hidden" name="f" value="<?= h($form['id']) ?>"><button class="btn small danger" name="do" value="clear_spam">Delete all spam</button></form><?php endif; ?>

        <h2 class="mt">Put it on your website</h2>
        <p>Paste this where the form should appear. Keep the hidden <code><?= h($trap) ?></code> field and the script line: they catch robots. Robot catches stay in the Spam tab for 7 days.</p>
        <?php if ($form['hp'] && $trap === '_gotcha'): ?><div class="help">This form uses the old shared hidden-field name, so robots can learn it. <form method="post" style="display:inline"><?= fb_csrf_field() ?><input type="hidden" name="f" value="<?= h($form['id']) ?>"><button class="btn small ghost" name="do" value="new_trap">Make a private name</button></form></div><?php elseif ($form['hp']): ?><div class="help"><form method="post" style="display:inline"><?= fb_csrf_field() ?><input type="hidden" name="f" value="<?= h($form['id']) ?>"><button class="btn small ghost" name="do" value="new_trap">Change the hidden-field name</button></form> if robots start skipping it.</div><?php endif; ?>
        <p class="help">If your page sends <code>Referrer-Policy: no-referrer</code> and you limited the websites above, browsers may hide where the message came from and it will be refused. Use <code>strict-origin-when-cross-origin</code> instead.</p>
        <pre><?= h($snippet) ?></pre>
        <p class="help">Any field names work. A field called <code>email</code> becomes the reply address in the notification.</p>

        <form method="post" class="card mt"><?= fb_csrf_field() ?><input type="hidden" name="f" value="<?= h($form['id']) ?>">
            <h2>Settings</h2>
            <label class="field"><span class="label">Name</span><input class="input" name="name" value="<?= h($form['name']) ?>" maxlength="80" required></label>
            <label class="field mt"><span class="label">Send messages to</span><input class="input" name="emails" value="<?= h($form['emails']) ?>" required></label>
            <label class="field mt"><span class="label">Only accept messages from these websites (optional)</span><input class="input" name="origins" value="<?= h($form['origins']) ?>" placeholder="https://example.com, https://www.example.com"></label>
            <p class="help">Strongly recommended. Leave empty to accept messages from anywhere.</p>
            <label class="field mt"><span class="label">Thank-you page (optional)</span><input class="input" name="redirect" value="<?= h($form['redirect']) ?>" placeholder="https://example.com/thanks"></label>
            <label class="check mt"><input type="checkbox" name="hp" value="1" <?= $form['hp'] ? 'checked' : '' ?>> Hidden trap field: catches robots that fill every box</label>
            <label class="check"><input type="checkbox" name="tt" value="1" <?= $form['tt'] ? 'checked' : '' ?>> Speed check: flags messages sent within seconds of the page loading</label>
            <div class="actions mt"><button class="btn small" name="do" value="update">Save</button></div>
        </form>
        <details class="del mt"><summary>Delete this form and all its messages</summary>
            <form method="post"><?= fb_csrf_field() ?><input type="hidden" name="f" value="<?= h($form['id']) ?>"><button class="btn small danger" name="do" value="delete_form">Yes, delete it</button></form></details>
    <?php }, ['nav' => $nav, 'home' => 'admin.php']);
    exit;
}

$forms = $db->query('SELECT f.*, (SELECT COUNT(*) FROM submissions s WHERE s.form = f.id AND s.spam = 0) AS msgs, (SELECT COUNT(*) FROM submissions s WHERE s.form = f.id AND s.spam = 1) AS spam FROM forms f ORDER BY created DESC')->fetchAll(PDO::FETCH_ASSOC);
fb_page('Forms', function () use ($forms, $err) { ?>
    <h1>Your forms</h1>
    <?php if ($err): ?><p class="error" role="alert"><?= h($err) ?></p><?php endif; ?>
    <?php if ($forms): ?><div class="scroll"><table><tr><th>Form</th><th>Messages</th><th>Spam</th></tr>
        <?php foreach ($forms as $f): ?><tr><td><a href="admin.php?f=<?= h($f['id']) ?>"><?= h($f['name']) ?></a></td><td><?= (int) $f['msgs'] ?></td><td><?= (int) $f['spam'] ?></td></tr><?php endforeach; ?>
    </table></div><?php else: ?><p class="muted">No forms yet. Make your first one below.</p><?php endif; ?>
    <form method="post" class="card mt"><?= fb_csrf_field() ?>
        <h2>New form</h2>
        <label class="field"><span class="label">Name</span><input class="input" name="name" placeholder="Contact form" maxlength="80" required></label>
        <label class="field mt"><span class="label">Send messages to</span><input class="input" name="emails" placeholder="you@example.com" required></label>
        <label class="field mt"><span class="label">Only accept messages from these websites (optional)</span><input class="input" name="origins" placeholder="https://example.com"></label>
        <label class="field mt"><span class="label">Thank-you page (optional)</span><input class="input" name="redirect" placeholder="https://example.com/thanks"></label>
        <button class="btn small mt" name="do" value="create">Create form</button>
    </form>
    <form method="post" class="card mt"><?= fb_csrf_field() ?>
        <h2>How long to keep things</h2>
        <label class="field"><span class="label">Delete spam after this many days (0 keeps it)</span><input class="input" name="spam_days" type="number" min="0" max="3650" value="<?= (int) fb_setting('spam_days', '30') ?>"></label>
        <label class="field mt"><span class="label">Delete real messages after this many days (0 keeps them)</span><input class="input" name="msg_days" type="number" min="0" max="3650" value="<?= (int) fb_setting('msg_days', '0') ?>"></label>
        <p class="help">Robot catches from the hidden field always go after 7 days.</p>
        <button class="btn small mt" name="do" value="retention">Save</button>
    </form>
<?php }, ['nav' => $nav, 'home' => 'admin.php']);
