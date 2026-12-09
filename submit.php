<?php
// The address your website's form posts to:  submit.php?f=<form id>
declare(strict_types=1);
require __DIR__ . '/lib.php';

function fb_json(int $code, array $body): never { http_response_code($code); header('Content-Type: application/json'); header('Cache-Control: no-store'); header('X-Content-Type-Options: nosniff'); echo json_encode($body); exit; }
function fb_wants_json(): bool { return stripos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest'; }
function fb_fail(int $code, string $msg): never {
    if (fb_wants_json()) fb_json($code, ['ok' => false, 'error' => $msg]);
    http_response_code($code);
    fb_page('Message not sent', function () use ($msg) { echo '<h1>Message not sent</h1><p class="lead">' . h($msg) . '</p>'; }, ['footer' => 'Please go back and try again.']);
    exit;
}

$form = fb_form((string) ($_GET['f'] ?? ''));
$origin = fb_request_origin();
$allowed = $form ? fb_origins($form['origins']) : [];

if ($form) {
    if (!$allowed) header('Access-Control-Allow-Origin: *');
    elseif (in_array($origin, $allowed, true)) { header('Access-Control-Allow-Origin: ' . $origin); header('Vary: Origin'); }
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { header('Access-Control-Allow-Methods: POST'); header('Access-Control-Allow-Headers: Content-Type, Accept'); http_response_code(204); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { header('Allow: POST'); fb_fail(405, 'This address only accepts a form post.'); }
if (!$form) fb_fail(404, 'This form does not exist.');
if ($allowed && !in_array($origin, $allowed, true)) fb_fail(403, 'This form can not be used from this website.');
if (!fb_limit('sub:' . $form['id'], (int) fb_env('FORMBOX_PER_IP_10MIN', '5'), 600) || !fb_limit('sub-all', 600, 3600, $form['id'])) fb_fail(429, 'Too many messages. Please try again later.');

[$fields, $err] = fb_fields($_POST);
if ($err !== '') fb_fail(413, $err);
if (!$fields) fb_fail(400, 'The form was empty.');
$reason = fb_spam_reason($fields, $_POST, $form);
fb_store($form, $fields, $reason);   // robot catches are kept as spam for 7 days, so a real person caught by mistake can be found

if (fb_wants_json()) fb_json(200, ['ok' => true]);
if (fb_origin($form['redirect']) !== '') { header('Location: ' . $form['redirect'], true, 303); exit; }
fb_page('Thank you', function () { echo '<h1>Thank you</h1><p class="lead">Your message was sent.</p>'; }, ['footer' => 'You can close this page.']);
