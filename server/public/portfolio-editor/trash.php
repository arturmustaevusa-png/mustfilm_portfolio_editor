<?php
/**
 * Корзина портфолио.
 *   GET                         -> {items: [{tid, card, deleted}]}
 *   POST {a:"add", card}        -> положить карточку в корзину (до её удаления из каталога)
 *   POST {a:"forget", tid}      -> убрать из корзины без удаления файлов (после «Восстановить»)
 *   POST {a:"purge", tid}       -> удалить навсегда: запись + файлы ролика и превью,
 *   POST {a:"purge_all"}           если они больше нигде на сайте и в блоге не используются
 */
declare(strict_types=1);
require __DIR__ . '/_lib.php';
pe_require_api();
$TF = PE_PRIVATE . '/trash.json';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    pe_out(200, ['items' => array_values(pe_read_json($TF, []))]);
}

/** Удалить файлы карточки, если они больше нигде не нужны. Возвращает отчёт. */
function purge_files(array $card): array {
    $done = []; $kept = [];
    $url = (string)($card['rutube'] ?? '');
    $local = pe_read_json(PE_LOCAL, []);
    $key = null; $rid = null;
    if (strpos($url, '/assets/video/pf/') === 0) { $key = $url; }
    elseif (preg_match('~[0-9a-f]{32}~', $url, $m) && isset($local[$m[0]])) { $key = $rid = $m[0]; }
    if ($key !== null) {
        $src = (string)($local[$key]['src'] ?? $key);
        $slug = basename($src);
        if (!pe_valid_slug($slug)) {
            $kept[] = 'ролик: странное имя файла, не трогаю';
        } elseif (pe_used_elsewhere($src, $rid) || ($key !== $src && pe_used_elsewhere($key))) {
            $kept[] = 'ролик оставлен на сервере — он показывается ещё где-то на сайте или в блоге';
        } else {
            foreach (["$slug-1080.mp4", "$slug-720.mp4", "$slug-poster.webp"] as $f) {
                if (is_file(PE_PF_DIR . "/$f") && @unlink(PE_PF_DIR . "/$f")) $done[] = $f;
            }
            pe_locked('local', function () use ($key) {
                $l = pe_read_json(PE_LOCAL, []);
                if (isset($l[$key])) { unset($l[$key]); pe_write_json(PE_LOCAL, $l, 0664); }
            });
            @unlink(PE_PRIVATE . "/jobs/$slug.json");
        }
    }
    $img = (string)($card['image'] ?? '');
    if (preg_match('~^/portfolio/img/([A-Za-z0-9._-]+\.(jpe?g|png|webp))$~', $img, $m)) {
        if (pe_used_elsewhere($img)) $kept[] = 'превью оставлено — используется в другой карточке или на странице';
        elseif (is_file(PE_IMG_DIR . '/' . $m[1]) && @unlink(PE_IMG_DIR . '/' . $m[1])) $done[] = $m[1];
    }
    return ['deleted' => $done, 'kept' => $kept];
}

$b = pe_body();
$a = (string)($b['a'] ?? '');

if ($a === 'add') {
    $card = $b['card'] ?? null;
    if (!is_array($card) || empty($card['id'])) pe_out(400, ['message' => 'Нет карточки']);
    $tid = pe_locked('trash', function () use ($TF, $card) {
        $t = pe_read_json($TF, []);
        $t = array_values(array_filter($t, static fn($x) => ($x['card']['id'] ?? '') !== $card['id']));
        $tid = bin2hex(random_bytes(6));
        array_unshift($t, ['tid' => $tid, 'card' => $card, 'deleted' => date('c')]);
        pe_write_json($TF, $t, 0600);
        return $tid;
    });
    pe_out(200, ['tid' => $tid]);
}

if ($a === 'forget' || $a === 'purge' || $a === 'purge_all') {
    $tid = (string)($b['tid'] ?? '');
    $taken = pe_locked('trash', function () use ($TF, $tid, $a) {
        $t = pe_read_json($TF, []);
        $take = $a === 'purge_all' ? $t : array_values(array_filter($t, static fn($x) => $x['tid'] === $tid));
        $rest = $a === 'purge_all' ? [] : array_values(array_filter($t, static fn($x) => $x['tid'] !== $tid));
        pe_write_json($TF, $rest, 0600);
        return $take;
    });
    if (!$taken) pe_out(404, ['message' => 'В корзине такого нет']);
    if ($a === 'forget') pe_out(200, ['ok' => true]);
    $report = ['deleted' => [], 'kept' => []];
    foreach ($taken as $x) {
        $r = purge_files($x['card']);
        $report['deleted'] = array_merge($report['deleted'], $r['deleted']);
        foreach ($r['kept'] as $k) $report['kept'][] = '«' . ($x['card']['title'] ?? '') . '»: ' . $k;
    }
    pe_out(200, $report);
}

pe_out(400, ['message' => 'Неизвестное действие']);
