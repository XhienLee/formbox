<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';
fb_page('Formbox', function () { ?>
    <h1>Formbox</h1>
    <p class="lead">This server receives messages from contact forms on other websites and emails them to the site owner.</p>
    <p><a href="admin.php">Owner login</a></p>
<?php }, ['index' => false]);
