<?php
/* Редактор портфолио: сначала проверка входа, затем сам интерфейс (app.html). */
declare(strict_types=1);
require __DIR__ . '/_lib.php';
pe_require_page();
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');
readfile(__DIR__ . '/app.html');
