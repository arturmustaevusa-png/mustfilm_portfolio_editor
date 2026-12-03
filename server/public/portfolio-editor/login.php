<?php
/* Вход в редактор портфолио. После 8 неверных попыток с одного адреса —
   пауза 15 минут, чтобы пароль нельзя было подобрать перебором. */
declare(strict_types=1);
require __DIR__ . '/_lib.php';
pe_session();
header('X-Robots-Tag: noindex, nofollow');

$ip = preg_replace('~[^0-9a-f.:]~i', '', $_SERVER['REMOTE_ADDR'] ?? 'x');
$af = PE_PRIVATE . '/attempts/' . md5($ip) . '.json';
@mkdir(dirname($af), 0700, true);
$att = pe_read_json($af, ['n' => 0, 't' => 0]);
if (time() - ($att['t'] ?? 0) > 900) $att = ['n' => 0, 't' => time()];
$blocked = $att['n'] >= 8;
$error = '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if ($blocked) {
        $error = 'Слишком много попыток. Подождите 15 минут.';
    } else {
        $auth = pe_auth();
        if (password_verify((string)($_POST['password'] ?? ''), $auth['hash'])) {
            @unlink($af);
            session_regenerate_id(true);
            $_SESSION['ok'] = true;
            $_SESSION['ver'] = $auth['ver'] ?? 1;
            header('Location: /portfolio-editor/', true, 302);
            exit;
        }
        $att['n']++; $att['t'] = $att['t'] ?: time();
        pe_write_json($af, $att, 0600);
        usleep(600000);
        $error = $att['n'] >= 8 ? 'Слишком много попыток. Подождите 15 минут.' : 'Неверный пароль';
    }
}
if (pe_logged_in()) { header('Location: /portfolio-editor/', true, 302); exit; }
?><!DOCTYPE html>
<html lang="ru"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow"><title>Вход · Редактор портфолио MustFilm</title>
<style>
body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#EEF0F2;font-family:Manrope,system-ui,-apple-system,sans-serif;color:#111314}
form{background:#fff;border:1px solid rgba(0,0,0,.1);border-radius:16px;box-shadow:0 8px 28px rgba(0,0,0,.07);padding:32px;width:min(360px,90vw)}
h1{font-size:20px;margin:0 0 6px}p{color:#6B7280;font-size:14px;margin:0 0 20px}
input{width:100%;box-sizing:border-box;padding:12px 14px;border:1px solid rgba(0,0,0,.12);border-radius:10px;font:inherit;font-size:16px}
input:focus{outline:none;border-color:#96C400;box-shadow:0 0 0 3px rgba(173,226,6,.25)}
button{margin-top:14px;width:100%;padding:12px;border:0;border-radius:10px;background:#ADE206;font:inherit;font-weight:700;font-size:15px;cursor:pointer}
button:hover{background:#96C400}.err{background:#FBEDEB;color:#9c3d2f;border-radius:10px;padding:10px 12px;font-size:14px;margin-bottom:14px}
</style></head><body>
<form method="post" autocomplete="on">
  <h1>Редактор портфолио</h1>
  <p>MustFilm · вход для владельца</p>
  <?php if ($error): ?><div class="err"><?= htmlspecialchars($error) ?></div><?php endif; ?>
  <input type="text" name="username" value="admin" autocomplete="username" hidden>
  <input type="password" name="password" placeholder="Пароль" autocomplete="current-password" autofocus required>
  <button type="submit">Войти</button>
</form>
</body></html>
