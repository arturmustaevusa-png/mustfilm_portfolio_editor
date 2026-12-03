<?php
/**
 * Чтение и запись каталога портфолио и картинок-превью.
 * Интерфейс повторяет GitHub API (с ним редактор работал раньше):
 *
 *   GET ?path=videos.json        -> {"content": base64, "sha": "..."} или 404
 *   PUT ?path=...  {content,sha} -> {"content": {"sha": "..."}}
 *
 * Писать можно ТОЛЬКО в videos.json и в img/ — иначе через редактор
 * можно было бы записать файл куда угодно на сервере. Удаление картинок
 * отсюда убрано: удаляет только «Корзина» после проверки, что картинка
 * больше нигде не используется (trash.php).
 */
declare(strict_types=1);
require __DIR__ . '/_lib.php';
pe_require_api();

const ROOT      = PE_PUBLIC . '/portfolio';
const MAX_BYTES = 8 * 1024 * 1024;

function safe_path(string $p): ?string {
    $p = ltrim($p, '/');
    if ($p === 'videos.json') return ROOT . '/videos.json';
    if (preg_match('~^img/[A-Za-z0-9._-]{1,80}\.(jpe?g|png|webp)$~', $p)) return ROOT . '/' . $p;
    return null;
}

$path = (string)($_GET['path'] ?? '');
$file = safe_path($path);
if ($file === null) pe_out(400, ['message' => 'Недопустимый путь: ' . $path]);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET') {
    if (!is_file($file)) pe_out(404, ['message' => 'Файл не найден']);
    $raw = (string)file_get_contents($file);
    pe_out(200, ['content' => base64_encode($raw), 'sha' => sha1($raw), 'path' => $path]);
}

if ($method === 'PUT' || $method === 'POST') {
    $body = pe_body();
    if (!isset($body['content'])) pe_out(400, ['message' => 'Нет содержимого']);
    $data = base64_decode((string)$body['content'], true);
    if ($data === false) pe_out(400, ['message' => 'Содержимое не является base64']);
    if (strlen($data) > MAX_BYTES) pe_out(413, ['message' => 'Файл больше 8 МБ']);

    $res = pe_locked('catalog', function () use ($file, $path, $data, $body) {
        // Защита от затирания чужой правки: sha должен совпасть с тем, что на диске.
        if (is_file($file) && !empty($body['sha']) && sha1((string)file_get_contents($file)) !== $body['sha']) {
            return [409, ['message' => 'Файл изменился с момента загрузки, обновите страницу']];
        }
        if ($path === 'videos.json') {
            $d = json_decode($data, true);
            if (!is_array($d)) return [400, ['message' => 'videos.json не является корректным JSON']];
            if (is_file($file)) {
                @copy($file, ROOT . '/videos.prev.json');
                // ежедневная копия на 14 дней — на случай, если ошибку заметят не сразу
                $bk = PE_PRIVATE . '/backups'; @mkdir($bk, 0700, true);
                @copy($file, $bk . '/videos-' . date('Y-m-d') . '.json');
                foreach (glob($bk . '/videos-*.json') ?: [] as $old) if (filemtime($old) < time() - 14 * 86400) @unlink($old);
            }
        } elseif (@getimagesizefromstring($data) === false) {
            return [400, ['message' => 'Это не картинка']];
        }
        $tmp = $file . '.tmp' . getmypid();
        if (file_put_contents($tmp, $data) === false || !rename($tmp, $file)) {
            @unlink($tmp);
            return [500, ['message' => 'Не удалось записать файл']];
        }
        @chmod($file, 0664);
        return [200, ['content' => ['sha' => sha1($data), 'path' => $path]]];
    });
    pe_out($res[0], $res[1]);
}

pe_out(405, ['message' => 'Метод не поддерживается']);
