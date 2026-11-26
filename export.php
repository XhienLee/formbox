<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';
fb_session();
if (!fb_is_admin()) { http_response_code(401); exit('Please log in.'); }
$form = fb_form((string) ($_GET['f'] ?? ''));
if (!$form) { http_response_code(404); exit('Not found.'); }
$q = fb_db()->prepare('SELECT * FROM submissions WHERE form = ? ORDER BY at DESC, id DESC');
$q->execute([$form['id']]);
$rows = $q->fetchAll(PDO::FETCH_ASSOC);
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="messages-' . $form['id'] . '.csv"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
echo "\xEF\xBB\xBF", fb_csv($rows, fb_columns($rows));
