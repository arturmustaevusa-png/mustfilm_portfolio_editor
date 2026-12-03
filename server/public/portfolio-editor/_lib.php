<?php
/**
 * Общее для редактора портфолио (03.12.2026).
 *
 * Вход — по паролю (одна учётка), сессия на 30 дней. Пароль хранится
 * хешем в /var/www/mustfilm/private/editor/auth.json, вне папки сайта.
 * Сменить пароль можно кнопкой в редакторе; при смене все другие
 * открытые входы разлогиниваются (поле ver).
 *
 * Защита от подделки запросов: cookie SameSite=Strict + заголовок
 * X-MF на всех изменяющих запросах (чужой сайт не может его прислать).
 */
declare(strict_types=1);

const PE_PRIVATE  = '/var/www/mustfilm/private/editor';
const PE_PUBLIC   = '/var/www/mustfilm/public';
const PE_PF_DIR   = PE_PUBLIC . '/assets/video/pf';
const PE_IMG_DIR  = PE_PUBLIC . '/portfolio/img';
const PE_VIDEOS   = PE_PUBLIC . '/portfolio/videos.json';
const PE_LOCAL    = PE_PUBLIC . '/portfolio/local-videos.json';
const PE_DEFAULT_PASSWORD = 'admin';
const PE_SESSION_DAYS = 30;

function pe_session(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $dir = PE_PRIVATE . '/sessions';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    session_save_path($dir);
    ini_set('session.gc_maxlifetime', (string)(PE_SESSION_DAYS * 86400));
    ini_set('session.gc_probability', '1');
    ini_set('session.gc_divisor', '200');
    ini_set('session.use_strict_mode', '1');
    session_name('MFEDITOR');
    session_set_cookie_params([
        'lifetime' => PE_SESSION_DAYS * 86400,
        'path'     => '/portfolio-editor/',
        'secure'   => true,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    session_start();
}

function pe_auth(): array {
    $f = PE_PRIVATE . '/auth.json';
    $a = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
    if (!is_array($a) || empty($a['hash'])) {
        $a = ['hash' => password_hash(PE_DEFAULT_PASSWORD, PASSWORD_DEFAULT), 'default' => true, 'ver' => 1, 'changed' => date('c')];
        pe_write_json($f, $a, 0600);
    }
    return $a;
}

function pe_logged_in(): bool {
    pe_session();
    if (empty($_SESSION['ok'])) return false;
    return ($_SESSION['ver'] ?? 0) === (pe_auth()['ver'] ?? 1);
}

/** Для страниц: не вошёл — на форму входа. */
function pe_require_page(): void {
    if (!pe_logged_in()) {
        header('Location: /portfolio-editor/login.php', true, 302);
        exit;
    }
}

/** Для API: не вошёл — 401; изменяющий запрос без X-MF — 403. */
function pe_require_api(): void {
    header('Content-Type: application/json; charset=utf-8');
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: no-store');
    if (!pe_logged_in()) pe_out(401, ['message' => 'Сессия истекла — войдите заново', 'login' => true]);
    $m = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($m !== 'GET' && ($_SERVER['HTTP_X_MF'] ?? '') !== '1') pe_out(403, ['message' => 'Запрос отклонён']);
    set_exception_handler(static function (Throwable $e) { pe_out(500, ['message' => $e->getMessage()]); });
    session_write_close();   // не держать сессию заблокированной во время долгих загрузок
}

function pe_out(int $code, array $data): void {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function pe_body(): array {
    $b = json_decode((string)file_get_contents('php://input'), true);
    return is_array($b) ? $b : [];
}

/** Атомарная запись: во временный файл, затем переименование. */
function pe_write_json(string $file, $data, int $mode = 0644): void {
    $tmp = $file . '.tmp' . getmypid();
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    if ($json === false || file_put_contents($tmp, $json) === false || !rename($tmp, $file)) {
        @unlink($tmp);
        throw new RuntimeException('Не удалось записать ' . basename($file));
    }
    @chmod($file, $mode);
}

/** Выполнить $fn под общей блокировкой (один писатель за раз). */
function pe_locked(string $name, callable $fn) {
    $h = fopen(PE_PRIVATE . '/' . $name . '.lock', 'c');
    flock($h, LOCK_EX);
    try { return $fn(); } finally { flock($h, LOCK_UN); fclose($h); }
}

function pe_read_json(string $file, $default = []) {
    if (!is_file($file)) return $default;
    $d = json_decode((string)file_get_contents($file), true);
    return $d === null ? $default : $d;
}

/** Транслитерация заголовка в имя файла ролика. */
function pe_slugify(string $s): string {
    $map = ['а'=>'a','б'=>'b','в'=>'v','г'=>'g','д'=>'d','е'=>'e','ё'=>'e','ж'=>'zh','з'=>'z','и'=>'i','й'=>'y',
        'к'=>'k','л'=>'l','м'=>'m','н'=>'n','о'=>'o','п'=>'p','р'=>'r','с'=>'s','т'=>'t','у'=>'u','ф'=>'f',
        'х'=>'h','ц'=>'ts','ч'=>'ch','ш'=>'sh','щ'=>'sch','ъ'=>'','ы'=>'y','ь'=>'','э'=>'e','ю'=>'yu','я'=>'ya'];
    $s = strtr(mb_strtolower($s, 'UTF-8'), $map);
    $s = preg_replace('~[^a-z0-9]+~', '-', $s);
    $s = trim(substr(trim($s, '-'), 0, 50), '-');
    return $s !== '' ? $s : 'rolik';
}

/** Свободное имя: такого ролика ещё нет ни на диске, ни в очереди. */
function pe_unique_slug(string $base): string {
    $slug = $base; $n = 2;
    while (is_file(PE_PF_DIR . "/$slug-1080.mp4") || is_file(PE_PRIVATE . "/jobs/$slug.json")) {
        $slug = $base . '-' . $n++;
    }
    return $slug;
}

function pe_valid_slug(string $s): bool {
    return (bool)preg_match('~^[a-z0-9][a-z0-9-]{0,70}$~', $s);
}

/**
 * Используется ли ролик (или картинка) где-то ещё на сайте.
 * Проверяет карточки портфолио, всплывающие окна, страницы и шаблоны
 * сайта и статьи блога (через его открытый поиск). Нужно, чтобы при
 * «удалить навсегда» не снести файл, который показывается в другом месте.
 */
function pe_used_elsewhere(string $needle, ?string $rutubeId = null): bool {
    $cards = pe_read_json(PE_VIDEOS, []);
    foreach ($cards as $c) {
        if (strpos(json_encode($c, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $needle) !== false) return true;
        if ($rutubeId && strpos((string)($c['rutube'] ?? ''), $rutubeId) !== false) return true;
    }
    $files = array_merge(
        glob(PE_PUBLIC . '/*.php') ?: [], glob(PE_PUBLIC . '/*.html') ?: [],
        glob(PE_PUBLIC . '/inc/*.php') ?: [], glob(PE_PUBLIC . '/*/index.php') ?: [],
        [PE_PUBLIC . '/portfolio/popups.json']
    );
    foreach ($files as $f) {
        $t = (string)@file_get_contents($f);
        if (strpos($t, $needle) !== false) return true;
        if ($rutubeId && strpos($t, $rutubeId) !== false) return true;
    }
    // статьи блога: ищем id ролика RuTube и имя файла через открытый поиск WordPress
    $terms = array_filter([$rutubeId, preg_match('~/assets/video/pf/([a-z0-9-]+)~', $needle, $mm) ? $mm[1] : null]);
    foreach ($terms as $term) {
        foreach (['posts', 'pages'] as $type) {
            $ctx = stream_context_create(['http' => ['timeout' => 8]]);
            $r = @file_get_contents("https://mustfilm.ru/blog/wp-json/wp/v2/$type?search=" . rawurlencode($term) . "&_fields=id", false, $ctx);
            if ($r === false) return true;               // блог не ответил — на всякий случай считаем «используется»
            $d = json_decode($r, true);
            if (is_array($d) && count($d) > 0) return true;
        }
    }
    return false;
}
