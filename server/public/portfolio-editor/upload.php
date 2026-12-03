<?php
/**
 * Загрузка ролика частями (по 8 МБ) с докачкой после обрыва.
 *
 *   POST ?a=init    {name, size}            -> {id, received, chunk}
 *   GET  ?a=status&id=...                   -> {received}
 *   PUT  ?a=chunk&id=...&offset=N  (байты)  -> {received}
 *   POST ?a=finish  {id, title, key?, poster?, autoImage?}
 *        -> ставит ролик в очередь на сжатие, отдаёт {slug, path, image}
 *   POST ?a=cancel  {id}
 *
 * Сжатие делает фоновая служба mf-editor-encode (worker.php),
 * её запускает systemd, как только в очереди появляется задание.
 */
declare(strict_types=1);
require __DIR__ . '/_lib.php';
pe_require_api();

const CHUNK   = 8 * 1024 * 1024;
const MAX_SIZE = 20 * 1024 * 1024 * 1024;           // 20 ГБ
const EXTS    = ['mp4', 'mov', 'm4v', 'mkv', 'avi', 'webm', 'mxf', 'mts', 'm2ts', 'wmv', 'mpg', 'mpeg'];

$UP = PE_PRIVATE . '/uploads';
foreach (['uploads', 'src', 'jobs', 'queue'] as $d) @mkdir(PE_PRIVATE . "/$d", 0700, true);

$a = (string)($_GET['a'] ?? '');
$id = (string)($_GET['id'] ?? '');
$meta = static function (string $id) use ($UP): ?array {
    if (!preg_match('~^[a-f0-9]{24}$~', $id)) return null;
    $m = pe_read_json("$UP/$id.json", null);
    return is_array($m) ? $m : null;
};
$received = static fn(string $id): int => is_file("$UP/$id.part") ? (int)filesize("$UP/$id.part") : 0;

if ($a === 'init') {
    // заодно убрать брошенные загрузки старше 3 дней
    foreach (glob("$UP/*.json") ?: [] as $f) if (filemtime($f) < time() - 3 * 86400) { @unlink($f); @unlink(substr($f, 0, -5) . '.part'); }
    $b = pe_body();
    $name = (string)($b['name'] ?? ''); $size = (int)($b['size'] ?? 0);
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if (!in_array($ext, EXTS, true)) pe_out(400, ['message' => 'Это не видеофайл (.' . $ext . '). Подойдут mp4, mov, mkv, avi, webm и т. п.']);
    if ($size <= 0 || $size > MAX_SIZE) pe_out(400, ['message' => 'Файл пустой или больше 20 ГБ']);
    $free = (int)disk_free_space(PE_PRIVATE);
    if ($free < $size * 1.3 + 3 * 1024 ** 3) pe_out(507, ['message' => 'На сервере мало места: свободно ' . round($free / 1024 ** 3, 1) . ' ГБ']);
    // докачка: тот же файл (имя+размер+дата) уже начинали загружать — продолжаем
    $resume = (string)($b['resume'] ?? '');
    if ($resume && ($m = $meta($resume)) && $m['size'] === $size && $m['name'] === $name) {
        pe_out(200, ['id' => $resume, 'received' => $received($resume), 'chunk' => CHUNK]);
    }
    $id = bin2hex(random_bytes(12));
    pe_write_json("$UP/$id.json", ['name' => $name, 'size' => $size, 'ext' => $ext, 'created' => date('c')], 0600);
    touch("$UP/$id.part");
    pe_out(200, ['id' => $id, 'received' => 0, 'chunk' => CHUNK]);
}

if ($a === 'status') {
    if (!$meta($id)) pe_out(404, ['message' => 'Загрузка не найдена']);
    pe_out(200, ['received' => $received($id)]);
}

if ($a === 'chunk') {
    $m = $meta($id);
    if (!$m) pe_out(404, ['message' => 'Загрузка не найдена — начните заново']);
    $offset = (int)($_GET['offset'] ?? -1);
    $have = $received($id);
    if ($offset !== $have) pe_out(409, ['message' => 'Сбилась позиция', 'received' => $have]);
    $in = fopen('php://input', 'rb');
    $out = fopen("$UP/$id.part", 'ab');
    $n = stream_copy_to_stream($in, $out, CHUNK + 1);
    fclose($in); fclose($out);
    if ($n === false || $n > CHUNK || $have + $n > $m['size']) {
        // испорченный кусок — откатываем файл к прежней длине
        $h = fopen("$UP/$id.part", 'r+'); ftruncate($h, $have); fclose($h);
        pe_out(400, ['message' => 'Неверный кусок файла', 'received' => $have]);
    }
    touch("$UP/$id.json");
    pe_out(200, ['received' => $have + $n]);
}

if ($a === 'finish') {
    $b = pe_body();
    $id = (string)($b['id'] ?? '');
    $m = $meta($id);
    if (!$m) pe_out(404, ['message' => 'Загрузка не найдена']);
    if ($received($id) !== $m['size']) pe_out(409, ['message' => 'Файл загружен не полностью', 'received' => $received($id)]);

    // key — под каким ключом ролик попадёт в local-videos.json:
    // id ролика RuTube (замена RuTube своим файлом) или путь нового ролика.
    $key = (string)($b['key'] ?? '');
    // свой ролик заменяется новым файлом: ключ — его путь, он должен уже быть в local-videos.json
    $okKey = $key === '' || preg_match('~^[0-9a-f]{32}$~', $key)
        || (preg_match('~^/assets/video/pf/[a-z0-9][a-z0-9-]{0,70}$~', $key) && isset(pe_read_json(PE_LOCAL, [])[$key]));
    if (!$okKey) pe_out(400, ['message' => 'Неверный ключ ролика']);
    $poster = (string)($b['poster'] ?? '');
    if ($poster !== '' && (!preg_match('~^img/[A-Za-z0-9._-]{1,80}\.(jpe?g|png|webp)$~', $poster) || !is_file(PE_PUBLIC . '/portfolio/' . $poster))) $poster = '';

    $slug = pe_locked('slug', function () use ($b, $id, $m, $UP, $key, $poster) {
        $slug = pe_unique_slug(pe_slugify((string)($b['title'] ?? '') ?: pathinfo($m['name'], PATHINFO_FILENAME)));
        $src = PE_PRIVATE . "/src/$slug." . $m['ext'];
        if (!rename("$UP/$id.part", $src)) throw new RuntimeException('Не удалось сохранить файл');
        @unlink("$UP/$id.json");
        pe_write_json(PE_PRIVATE . "/jobs/$slug.json", [
            'slug' => $slug, 'key' => $key !== '' ? $key : "/assets/video/pf/$slug",
            'src' => $src, 'name' => $m['name'], 'size' => $m['size'],
            'poster' => $poster, 'autoImage' => !empty($b['autoImage']),
            'title' => mb_substr((string)($b['title'] ?? ''), 0, 200),
            'replace' => $key !== '', 'state' => 'queued', 'progress' => 0, 'created' => date('c'),
        ], 0600);
        touch(PE_PRIVATE . "/queue/$slug");
        return $slug;
    });
    pe_out(200, [
        'slug'  => $slug,
        'path'  => "/assets/video/pf/$slug",
        'image' => !empty($b['autoImage']) ? "/portfolio/img/$slug.webp" : null,
    ]);
}

if ($a === 'cancel') {
    $id = (string)(pe_body()['id'] ?? '');
    if ($meta($id)) { @unlink("$UP/$id.part"); @unlink("$UP/$id.json"); }
    pe_out(200, ['ok' => true]);
}

pe_out(400, ['message' => 'Неизвестное действие']);
