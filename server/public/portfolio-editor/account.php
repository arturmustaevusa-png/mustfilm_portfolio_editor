<?php
/* Состояние учётки и смена пароля.
   GET  -> {"default": true|false}   (true = всё ещё стандартный пароль admin)
   POST {"current": "...", "new": "..."} -> смена пароля; другие входы разлогиниваются */
declare(strict_types=1);
require __DIR__ . '/_lib.php';
pe_require_api();
$auth = pe_auth();
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') pe_out(200, ['default' => !empty($auth['default'])]);

$b = pe_body();
$cur = (string)($b['current'] ?? ''); $new = (string)($b['new'] ?? '');
if (!password_verify($cur, $auth['hash'])) { usleep(600000); pe_out(400, ['message' => 'Текущий пароль указан неверно']); }
if (mb_strlen($new) < 6) pe_out(400, ['message' => 'Новый пароль — не короче 6 символов']);
if ($new === $cur) pe_out(400, ['message' => 'Новый пароль совпадает со старым']);
$auth = ['hash' => password_hash($new, PASSWORD_DEFAULT), 'default' => $new === PE_DEFAULT_PASSWORD,
         'ver' => ($auth['ver'] ?? 1) + 1, 'changed' => date('c')];
pe_write_json(PE_PRIVATE . '/auth.json', $auth, 0600);
pe_session();                      // сессия была закрыта в pe_require_api — открываем, чтобы остаться внутри
$_SESSION['ver'] = $auth['ver'];
session_regenerate_id(true);
pe_out(200, ['ok' => true]);
