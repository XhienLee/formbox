<?php
// A signed timestamp for a form:  token.php?f=<form id>           -> {"t":..., "s":"..."}
//                                 token.php?f=<form id>&js=1      -> a tiny script that fills in the hidden fields
// A message sent faster than a person could type is treated as spam. A missing token is never penalised.
declare(strict_types=1);
require __DIR__ . '/lib.php';

$form = fb_form((string) ($_GET['f'] ?? ''));
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if (!$form || !$form['tt']) { http_response_code(404); header('Content-Type: text/plain'); exit('Not found'); }
$t = time();
$s = fb_token_sig($form['id'], $t);
if (isset($_GET['js'])) {
    header('Content-Type: application/javascript; charset=utf-8');
    $needle = json_encode('submit.php?f=' . $form['id']);
    echo "(function(){var T=" . json_encode((string) $t) . ",S=" . json_encode($s) . ",N=$needle;" .
        "document.querySelectorAll('form').forEach(function(f){if((f.getAttribute('action')||'').indexOf(N)<0)return;" .
        "[['_t',T],['_s',S]].forEach(function(p){var i=f.querySelector('input[name='+p[0]+']');if(!i){i=document.createElement('input');i.type='hidden';i.name=p[0];f.appendChild(i);}i.value=p[1];});});})();";
    exit;
}
$allowed = fb_origins($form['origins']);
$origin = fb_request_origin();
if (!$allowed) header('Access-Control-Allow-Origin: *');
elseif (in_array($origin, $allowed, true)) { header('Access-Control-Allow-Origin: ' . $origin); header('Vary: Origin'); }
header('Content-Type: application/json');
echo json_encode(['t' => (string) $t, 's' => $s]);
