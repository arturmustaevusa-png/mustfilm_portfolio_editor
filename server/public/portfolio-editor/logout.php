<?php
declare(strict_types=1);
require __DIR__ . '/_lib.php';
pe_session();
$_SESSION = [];
session_destroy();
header('Location: /portfolio-editor/login.php', true, 302);
