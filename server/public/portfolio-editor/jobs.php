<?php
/* Состояние сжатия роликов — редактор опрашивает, пока что-то обрабатывается.
   GET              -> {"jobs": {slug: {state, progress, error, key, title}}}
   POST {retry: slug} -> поставить упавший ролик в очередь ещё раз */
declare(strict_types=1);
require __DIR__ . '/_lib.php';
pe_require_api();
$J = PE_PRIVATE . '/jobs';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $slug = (string)(pe_body()['retry'] ?? '');
    if (!pe_valid_slug($slug) || !is_file("$J/$slug.json")) pe_out(404, ['message' => 'Задание не найдено']);
    $res = pe_locked('job-' . $slug, function () use ($J, $slug) {
        $j = pe_read_json("$J/$slug.json");
        if (($j['state'] ?? '') !== 'error') return 'Ролик не в состоянии ошибки';
        if (!is_file($j['src'] ?? '')) return 'Исходник уже удалён — загрузите ролик заново';
        $j['state'] = 'queued'; $j['progress'] = 0; unset($j['error']);
        pe_write_json("$J/$slug.json", $j, 0600);
        touch(PE_PRIVATE . "/queue/$slug");
        return '';
    });
    if ($res !== '') pe_out(400, ['message' => $res]);
    pe_out(200, ['ok' => true]);
}

$out = [];
foreach (glob("$J/*.json") ?: [] as $f) {
    $j = pe_read_json($f, null);
    if (!is_array($j)) continue;
    if (($j['state'] ?? '') === 'done' && filemtime($f) < time() - 7 * 86400) continue;
    $out[$j['slug']] = array_intersect_key($j, array_flip(['state', 'progress', 'error', 'key', 'replace', 'title', 'created', 'finished', 'duration']));
}
pe_out(200, ['jobs' => $out]);
