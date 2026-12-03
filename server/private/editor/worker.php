<?php
/**
 * Фоновое сжатие роликов, загруженных через редактор портфолио (03.12.2026).
 *
 * Запускает systemd (mf-editor-encode.path), как только в
 * /var/www/mustfilm/private/editor/queue/ появляется задание. Работает от
 * www-data с низким приоритетом (Nice=19, idle-диск), чтобы сайт, блог и
 * n8n не тормозили. Обрабатывает задания по одному, пока очередь не опустеет.
 *
 * Что делает с роликом — то же, что tools/web_encode.py на компьютере:
 *   <slug>-1080.mp4, <slug>-720.mp4 (H.264, faststart), <slug>-poster.webp
 * Обложка — загруженная владельцем картинка, иначе кадр на 15% (не позже 20 с).
 * В конце добавляет ролик в portfolio/local-videos.json — с этого момента
 * карточка появляется на сайте и играет со своего сервера.
 */
declare(strict_types=1);
require '/var/www/mustfilm/public/portfolio-editor/_lib.php';

$Q = PE_PRIVATE . '/queue';
$J = PE_PRIVATE . '/jobs';

function logline(string $s): void {
    file_put_contents(PE_PRIVATE . '/worker.log', date('Y-m-d H:i:s') . " $s\n", FILE_APPEND);
}
function job_update(string $slug, array $patch): array {
    return pe_locked('job-' . $slug, function () use ($slug, $patch) {
        $f = PE_PRIVATE . "/jobs/$slug.json";
        $j = array_merge(pe_read_json($f, []), $patch);
        pe_write_json($f, $j, 0600);
        return $j;
    });
}
function sh(array $args): string { return implode(' ', array_map('escapeshellarg', $args)); }

// исходники упавших заданий храним 2 дня (для «Повторить»), потом удаляем
foreach (glob("$J/*.json") ?: [] as $f) {
    $j = pe_read_json($f, []);
    if (($j['state'] ?? '') === 'error' && filemtime($f) < time() - 2 * 86400 && is_file($j['src'] ?? '')) @unlink($j['src']);
}

while (true) {
    $items = glob("$Q/*") ?: [];
    if (!$items) break;
    usort($items, static fn($a, $b) => filemtime($a) <=> filemtime($b));
    $marker = $items[0];
    $slug = basename($marker);
    $job = pe_read_json("$J/$slug.json", null);
    if (!pe_valid_slug($slug) || !is_array($job) || !is_file($job['src'] ?? '')) {
        logline("SKIP $slug: нет задания или исходника");
        if (is_array($job)) job_update($slug, ['state' => 'error', 'error' => 'Исходный файл не найден']);
        @unlink($marker);
        continue;
    }
    $t0 = time();
    job_update($slug, ['state' => 'processing', 'progress' => 0, 'started' => date('c')]);
    try {
        $src = $job['src'];
        $info = json_decode((string)shell_exec(sh(['ffprobe', '-v', 'error', '-print_format', 'json', '-show_streams', '-show_format', $src]) . ' 2>/dev/null'), true);
        $v = null; $hasAudio = false;
        foreach ($info['streams'] ?? [] as $st) {
            if (($st['codec_type'] ?? '') === 'video' && !$v && empty($st['disposition']['attached_pic'])) $v = $st;
            if (($st['codec_type'] ?? '') === 'audio') $hasAudio = true;
        }
        if (!$v) throw new RuntimeException('В файле не найдено видео — возможно, он повреждён или это не ролик');
        $dur = (float)($info['format']['duration'] ?? 0);
        [$n, $d] = array_pad(explode('/', (string)($v['avg_frame_rate'] ?? '25/1')), 2, '1');
        $fps = ((float)$d) > 0 ? (float)$n / (float)$d : 25.0;
        if ($fps <= 0 || $fps > 240) $fps = 25.0;
        $outFps = $fps > 31 ? 30 : null;                          // 60p -> 30p для сайта
        $gop = (int)round(2 * ($outFps ?: $fps));
        $fpsF = $outFps ? ",fps=$outFps" : '';
        $vf = "[0:v:0]setsar=1$fpsF,split=2[a][b];"
            . "[a]scale=-2:'min(1080,ih)':flags=lanczos,format=yuv420p[v1];"
            . "[b]scale=-2:'min(720,ih)':flags=lanczos,format=yuv420p[v2]";
        $common = ['-c:v', 'libx264', '-preset', 'medium', '-profile:v', 'high', '-threads', '2',
                   '-g', (string)$gop, '-keyint_min', (string)$gop, '-sc_threshold', '0', '-movflags', '+faststart'];
        $aud = static fn(string $br) => $hasAudio ? ['-map', '0:a:0', '-c:a', 'aac', '-b:a', $br, '-ac', '2'] : [];
        $o1080 = PE_PF_DIR . "/$slug-1080.mp4"; $o720 = PE_PF_DIR . "/$slug-720.mp4";
        $poster = PE_PF_DIR . "/$slug-poster.webp";
        $cmd = array_merge(['ffmpeg', '-hide_banner', '-loglevel', 'error', '-nostats', '-y', '-i', $src,
            '-filter_complex', $vf, '-progress', 'pipe:1'],
            ['-map', '[v1]'], $common, ['-crf', '22', '-maxrate', '4000k', '-bufsize', '8000k'], $aud('128k'), ["$o1080.part.mp4"],
            ['-map', '[v2]'], $common, ['-crf', '23', '-maxrate', '2000k', '-bufsize', '4000k'], $aud('96k'), ["$o720.part.mp4"]);
        logline("START $slug (" . round($dur) . " с, {$v['width']}x{$v['height']} @" . round($fps, 2) . ")");

        $p = proc_open(sh($cmd), [1 => ['pipe', 'r'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($p)) throw new RuntimeException('Не удалось запустить ffmpeg');
        stream_set_blocking($pipes[2], false);
        $err = ''; $last = 0;
        while (($line = fgets($pipes[1])) !== false) {
            $err .= (string)stream_get_contents($pipes[2]);
            if ($dur > 0 && preg_match('~^out_time_us=(\d+)~', $line, $m) && time() - $last >= 3) {
                $last = time();
                job_update($slug, ['progress' => min(99, (int)floor($m[1] / 1e6 / $dur * 100))]);
            }
        }
        $err .= (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        $rc = proc_close($p);
        if ($rc !== 0) {
            @unlink("$o1080.part.mp4"); @unlink("$o720.part.mp4");
            throw new RuntimeException('Сжатие не удалось: ' . trim(mb_substr($err, -400)));
        }
        rename("$o1080.part.mp4", $o1080);
        rename("$o720.part.mp4", $o720);

        // обложка: своя картинка владельца или кадр из ролика
        $own = $job['poster'] ? PE_PUBLIC . '/portfolio/' . $job['poster'] : '';
        if ($own && is_file($own)) {
            shell_exec(sh(['ffmpeg', '-hide_banner', '-loglevel', 'error', '-y', '-i', $own, '-frames:v', '1',
                '-vf', "scale='min(1280,iw)':-2", '-c:v', 'libwebp', '-quality', '85', $poster]) . ' 2>&1');
        }
        if (!is_file($poster) || ($own && filemtime($poster) < $t0)) {
            $t = min(max($dur * 0.15, 1.0), 20.0);
            if ($t >= $dur) $t = max(0.0, $dur / 2);
            shell_exec(sh(['ffmpeg', '-hide_banner', '-loglevel', 'error', '-y', '-ss', sprintf('%.2f', $t), '-i', $o1080,
                '-frames:v', '1', '-vf', 'scale=1280:-2', '-c:v', 'libwebp', '-quality', '82', $poster]) . ' 2>&1');
        }
        // превью карточки, если владелец его не загружал
        if (!empty($job['autoImage']) && is_file($poster)) @copy($poster, PE_IMG_DIR . "/$slug.webp");
        foreach ([$o1080, $o720, $poster, PE_IMG_DIR . "/$slug.webp"] as $f) if (is_file($f)) @chmod($f, 0664);

        // ролик готов — подключаем его к сайту
        $key = (string)$job['key'];
        pe_locked('local', function () use ($key, $slug, $dur, $job) {
            $l = pe_read_json(PE_LOCAL, []);
            $e = ['src' => "/assets/video/pf/$slug", 'duration' => (int)round($dur)];
            if (strpos($key, '/assets/') === 0) $e['uploadDate'] = date('Y-m-d\TH:i:s');
            $e['note'] = 'Загружено через редактор: ' . ($job['title'] ?: $job['name']);
            $l[$key] = $e;
            pe_write_json(PE_LOCAL, $l, 0664);
        });
        @unlink($src);
        job_update($slug, ['state' => 'done', 'progress' => 100, 'finished' => date('c'), 'duration' => (int)round($dur)]);
        $mb = round((filesize($o1080) + filesize($o720)) / 1e6);
        logline("DONE $slug: {$mb} МБ, " . round((time() - $t0) / 60, 1) . " мин");
    } catch (Throwable $e) {
        logline("FAIL $slug: " . $e->getMessage());
        job_update($slug, ['state' => 'error', 'error' => $e->getMessage()]);
    }
    @unlink($marker);
}
