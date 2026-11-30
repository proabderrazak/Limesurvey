<?php
/**
 * LimeSurvey Updater — interface web
 *
 * Met à jour une installation LimeSurvey depuis le navigateur, sans SSH :
 * sauvegarde de la base, téléchargement, extraction, conservation de la
 * configuration et des fichiers personnels, bascule, migration de la base,
 * retour arrière. Le travail est découpé en étapes courtes (compatibles avec
 * les limites de temps d'exécution des hébergements mutualisés) que la page
 * enchaîne automatiquement.
 *
 * Licence : MIT
 */

error_reporting(E_ALL);
ini_set('display_errors', '0');
umask(022);
if (function_exists('ignore_user_abort')) {
    @ignore_user_abort(true);
}

const LSU_VERSION = '1.0.0';
const LSU_REPO    = 'https://github.com/LimeSurvey/LimeSurvey';
const LSU_DEV_FILES = [   // fichiers de développement LimeSurvey (absents des archives officielles)
    'tests', 'gulpfile.js', 'composer.json', 'composer.lock', 'package.json', 'yarn.lock',
    'manifest.yml', 'phpci.yml', 'phpcs.ruleset.xml', 'phpunit.xml', 'psalm*.xml',
    'CONTRIBUTING.md', '.bowerrc', '.editorconfig', '.eslint*', '.flowconfig',
    '.gitattributes', '.github', '.gitignore', '.jshintrc',
];
const JOBS = [
    'update'   => ['check', 'download', 'extract', 'dbbackup', 'stage', 'swap', 'migrate', 'cache', 'finish'],
    'backup'   => ['dbbackup', 'finish'],
    'rollback' => ['rb_check', 'rb_files', 'rb_db', 'cache', 'finish'],
    'cleanup'  => ['cleanup', 'finish'],
];
const STEP_LABELS = [
    'check' => 'Vérifications', 'download' => 'Téléchargement', 'extract' => 'Extraction',
    'dbbackup' => 'Sauvegarde de la base', 'stage' => 'Préparation de la nouvelle version',
    'swap' => 'Bascule', 'migrate' => 'Migration de la base', 'cache' => 'Vidage des caches',
    'finish' => 'Terminé', 'rb_check' => 'Vérification de la sauvegarde',
    'rb_files' => 'Restauration des fichiers', 'rb_db' => 'Restauration de la base',
    'cleanup' => 'Suppression des anciennes versions',
];
if (!defined('BASEPATH')) {
    define('BASEPATH', __DIR__);   // requis pour inclure application/config/config.php
}

// =============================================================== configuration ===
$CFG_FILE = __DIR__ . '/config.php';
if (!is_file($CFG_FILE)) {
    page_message('Configuration manquante',
        'Copiez <code>config.sample.php</code> en <code>config.php</code> dans le dossier de cet outil, '
        . 'puis renseignez le mot de passe et le chemin de LimeSurvey.');
}
$CFG = array_merge([
    'password' => '', 'limesurvey_dir' => '', 'limesurvey_url' => '', 'backup_dir' => '',
    'keep_htaccess' => true, 'php_cli' => '', 'allowed_ips' => [], 'archive_url' => '',
], (array) include $CFG_FILE);

if ($CFG['allowed_ips'] && !in_array($_SERVER['REMOTE_ADDR'] ?? '', (array) $CFG['allowed_ips'], true)) {
    http_response_code(403);
    exit('Accès refusé.');
}
if (strlen((string) $CFG['password']) < 12) {
    page_message('Mot de passe à définir',
        'Indiquez dans <code>config.php</code> un mot de passe d\'au moins 12 caractères (clé <code>password</code>).');
}

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; script-src 'self' 'unsafe-inline'; img-src 'self' data:");

// ================================================================== session ===
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
      || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
session_name('LSUPDATER');
session_set_cookie_params(['lifetime' => 0, 'path' => rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\') . '/',
    'secure' => $https, 'httponly' => true, 'samesite' => 'Strict']);
session_start();
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

if (isset($_GET['logout'])) {
    $_SESSION = [];
    session_destroy();
    header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
    exit;
}

if (empty($_SESSION['auth'])) {
    handle_login();   // affiche le formulaire ou authentifie, puis exit
}
// expiration après 2 h d'inactivité
if (time() - ($_SESSION['seen'] ?? 0) > 7200) {
    $_SESSION = [];
    session_destroy();
    header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
    exit;
}
$_SESSION['seen'] = time();

// =================================================================== routage ===
if (($_GET['api'] ?? '') !== '') {
    api();
}
if (($_GET['download'] ?? '') !== '') {
    download_backup((string) $_GET['download']);
}
render_app();

// ============================================================================
//  Authentification
// ============================================================================
function handle_login(): void
{
    global $CFG;
    $error = '';
    $failFile = data_dir() . '/login.json';
    $fail = is_file($failFile) ? (json_decode((string) file_get_contents($failFile), true) ?: []) : [];
    $locked = ($fail['until'] ?? 0) > time();

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['password'])) {
        if ($locked) {
            $error = 'Trop de tentatives. Réessayez dans ' . ceil(($fail['until'] - time()) / 60) . ' min.';
        } elseif (hash_equals($_SESSION['csrf'], (string) ($_POST['csrf'] ?? '')) && check_password((string) $_POST['password'])) {
            @unlink($failFile);
            session_regenerate_id(true);
            $_SESSION['auth'] = true;
            $_SESSION['seen'] = time();
            header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
            exit;
        } else {
            sleep(2);
            $fail['count'] = ($fail['count'] ?? 0) + 1;
            if ($fail['count'] >= 5) {
                $fail = ['count' => 0, 'until' => time() + 900];
            }
            file_put_contents($failFile, json_encode($fail));
            $error = 'Mot de passe incorrect.';
        }
    }
    page_header('Connexion');
    echo '<main class="narrow"><div class="card"><h1>Mise à jour LimeSurvey</h1>';
    if ($error) {
        echo '<p class="alert err">' . h($error) . '</p>';
    }
    echo '<form method="post"><label for="pw">Mot de passe</label>'
       . '<input type="password" id="pw" name="password" autofocus required autocomplete="current-password">'
       . '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">'
       . '<button class="btn primary" type="submit">Se connecter</button></form></div></main>';
    page_footer();
    exit;
}

function check_password(string $given): bool
{
    global $CFG;
    $p = (string) $CFG['password'];
    if (preg_match('/^\$(2y|2a|argon2i|argon2id)\$/', $p)) {
        return password_verify($given, $p);
    }
    return hash_equals($p, $given);
}

// ============================================================================
//  Utilitaires
// ============================================================================
function h($s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

function protect_dir(string $dir): void
{
    if (!is_file("$dir/.htaccess")) {
        @file_put_contents("$dir/.htaccess",
            "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n"
            . "<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n");
    }
    if (!is_file("$dir/index.html")) {
        @file_put_contents("$dir/index.html", '');
    }
}

function data_dir(): string
{
    $d = __DIR__ . '/data';
    if (!is_dir($d)) {
        @mkdir($d, 0700, true);
    }
    protect_dir($d);
    return $d;
}

function backup_dir(): string
{
    global $CFG;
    $d = (string) $CFG['backup_dir'];
    if ($d !== '' && (is_dir($d) || @mkdir($d, 0700, true)) && is_writable($d)) {
        protect_dir($d);
        return rtrim($d, '/');
    }
    $d = data_dir() . '/backups';
    if (!is_dir($d)) {
        @mkdir($d, 0700, true);
    }
    protect_dir($d);
    return $d;
}

function ls_dir(): string
{
    global $CFG;
    $d = realpath((string) $CFG['limesurvey_dir']);
    return $d === false ? (string) $CFG['limesurvey_dir'] : $d;
}

function deadline(): float
{
    static $deadline = null;
    if ($deadline === null) {
        $max = (int) ini_get('max_execution_time');
        // moitié de la limite PHP (au plus 15 s) : marge pour enregistrer l'état
        $budget = $max > 0 ? max(2, min(15, intdiv($max, 2))) : 15;
        extend_time(max(60, $max));
        $deadline = microtime(true) + $budget;
    }
    return $deadline;
}

function time_left(): bool
{
    return microtime(true) < deadline();
}

function fn_enabled(string $fn): bool
{
    if (!function_exists($fn)) {
        return false;
    }
    $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
    return !in_array($fn, $disabled, true);
}

/** set_time_limit peut être désactivée : en PHP 8, l'appeler provoquerait une erreur fatale. */
function extend_time(int $seconds): void
{
    if (fn_enabled('set_time_limit')) {
        @set_time_limit($seconds);
    }
}

function human_size(float $b): string
{
    $u = ['o', 'Ko', 'Mo', 'Go', 'To'];
    $i = 0;
    while ($b >= 1024 && $i < 4) {
        $b /= 1024;
        $i++;
    }
    return $i ? sprintf('%.1f %s', $b, $u[$i]) : sprintf('%d %s', $b, $u[$i]);
}

/** Version installée (lecture du texte : évite le cache opcode). */
function read_version(string $dir): array
{
    $f = "$dir/application/config/version.php";
    $t = is_file($f) ? (string) file_get_contents($f) : '';
    preg_match("/\\\$config\\['versionnumber'\\]\\s*=\\s*'([^']+)'/", $t, $v);
    preg_match("/\\\$config\\['dbversionnumber'\\]\\s*=\\s*(\\d+)/", $t, $d);
    return ['version' => $v[1] ?? '', 'db' => isset($d[1]) ? (int) $d[1] : 0];
}

function ls_config(): array
{
    $f = ls_dir() . '/application/config/config.php';
    if (!is_file($f)) {
        throw new RuntimeException("config.php introuvable : $f");
    }
    if (fn_enabled('opcache_invalidate')) {
        @opcache_invalidate($f, true);
    }
    $c = (static function ($f) { return include $f; })($f);
    if (!is_array($c) || empty($c['components']['db']['connectionString'])) {
        throw new RuntimeException('Configuration de base de données illisible dans config.php');
    }
    return $c['components']['db'];
}

function db_driver(): string
{
    return strtolower((string) strstr(ls_config()['connectionString'], ':', true));
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $c = ls_config();
        $pdo = new PDO($c['connectionString'], $c['username'] ?? '', $c['password'] ?? '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_NUM,
        ]);
        if (db_driver() === 'mysql') {
            $pdo->exec('SET NAMES utf8mb4');
            $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
            $pdo->exec("SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO'");
        }
    }
    return $pdo;
}

function db_prefix(): string
{
    return (string) (ls_config()['tablePrefix'] ?? '');
}

function qi(string $name): string
{
    return '`' . str_replace('`', '``', $name) . '`';
}

function db_tables(): array
{
    $st = db()->prepare("SELECT table_name FROM information_schema.tables
        WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' AND table_name LIKE ? ORDER BY table_name");
    $st->execute([addcslashes(db_prefix(), '\\%_') . '%']);
    return $st->fetchAll(PDO::FETCH_COLUMN);
}

function db_schema_version(): int
{
    $st = db()->query('SELECT stg_value FROM ' . qi(db_prefix() . 'settings_global') . " WHERE stg_name = 'DBVersion'");
    return (int) $st->fetchColumn();
}

/** Copie récursive (liens physiques si possible), en conservant les droits. */
function copy_tree(string $src, string $dst, bool $link = false): void
{
    if (is_link($src)) {
        if (fn_enabled('symlink')) {
            @symlink((string) readlink($src), $dst);
        }
        return;
    }
    if (is_file($src)) {
        if (!($link && fn_enabled('link') && @link($src, $dst))) {
            if (!@copy($src, $dst)) {
                throw new RuntimeException("Copie impossible : $src");
            }
            @chmod($dst, fileperms($src) & 07777);
            @touch($dst, (int) filemtime($src));
        }
        return;
    }
    if (!is_dir($dst) && !@mkdir($dst, fileperms($src) & 07777, true)) {
        throw new RuntimeException("Création impossible : $dst");
    }
    @chmod($dst, fileperms($src) & 07777);
    foreach (scandir($src) ?: [] as $e) {
        if ($e !== '.' && $e !== '..') {
            copy_tree("$src/$e", "$dst/$e", $link);
        }
    }
}

/** Suppression récursive par tranches de temps. Renvoie true si terminé. */
function rm_tree(string $dir, bool $keepTop = false, array $keepNames = []): bool
{
    if (is_link($dir) || is_file($dir)) {
        return @unlink($dir) || !file_exists($dir);
    }
    if (!is_dir($dir)) {
        return true;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    $n = 0;
    foreach ($it as $f) {
        $path = $f->getPathname();
        if ($keepNames && dirname($path) === $dir && in_array($f->getFilename(), $keepNames, true)) {
            continue;
        }
        ($f->isDir() && !$f->isLink()) ? @rmdir($path) : @unlink($path);
        if (++$n % 200 === 0 && !time_left()) {
            return false;
        }
    }
    if (!$keepTop) {
        @rmdir($dir);
        return !is_dir($dir);
    }
    return true;
}

function is_dev_file(string $name): bool
{
    foreach (LSU_DEV_FILES as $p) {
        if (fnmatch($p, $name)) {
            return true;
        }
    }
    return false;
}

/** Liste des versions publiées (tags Git), sans la commande git. Cache 1 h. */
function remote_versions(bool $refresh = false): array
{
    $cache = data_dir() . '/versions.json';
    if (!$refresh && is_file($cache) && filemtime($cache) > time() - 3600) {
        return json_decode((string) file_get_contents($cache), true) ?: [];
    }
    $raw = http_get(LSU_REPO . '.git/info/refs?service=git-upload-pack');
    preg_match_all('#refs/tags/(\d+\.\d+\.\d+\+\d+)(?![^\s\x00]*\^\{\})#', $raw, $m);
    $tags = array_values(array_unique($m[1]));
    usort($tags, 'cmp_version');
    if ($tags) {
        file_put_contents($cache, json_encode($tags));
    }
    return $tags;
}

function ver_base(string $v): string
{
    return explode('+', $v)[0];
}

function ver_major(string $v): int
{
    return (int) explode('.', $v)[0];
}

function cmp_version(string $a, string $b): int
{
    return version_compare(ver_base($a), ver_base($b)) ?: strcmp($a, $b);
}

function http_get(string $url): string
{
    if (fn_enabled('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_FAILONERROR => true, CURLOPT_TIMEOUT => 60, CURLOPT_USERAGENT => 'limesurvey-updater']);
        $r = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);
        if ($r === false) {
            throw new RuntimeException("Téléchargement impossible ($url) : $err");
        }
        return (string) $r;
    }
    $r = @file_get_contents($url, false, stream_context_create(['http' => ['user_agent' => 'limesurvey-updater', 'timeout' => 60]]));
    if ($r === false) {
        throw new RuntimeException("Téléchargement impossible ($url) : ni cURL ni allow_url_fopen disponibles ?");
    }
    return $r;
}

function http_download(string $url, string $dest): void
{
    extend_time(900);
    if (is_file($url)) {                 // archive locale (option archive_url)
        if (!@copy($url, $dest)) {
            throw new RuntimeException("Copie de l'archive impossible : $url");
        }
        return;
    }
    $fh = fopen($dest, 'wb');
    if (fn_enabled('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_FILE => $fh, CURLOPT_FOLLOWLOCATION => true, CURLOPT_FAILONERROR => true,
            CURLOPT_TIMEOUT => 900, CURLOPT_CONNECTTIMEOUT => 30, CURLOPT_USERAGENT => 'limesurvey-updater']);
        $ok = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);
        fclose($fh);
        if (!$ok) {
            throw new RuntimeException("Téléchargement impossible : $err");
        }
        return;
    }
    $in = @fopen($url, 'rb', false, stream_context_create(['http' => ['user_agent' => 'limesurvey-updater', 'timeout' => 900]]));
    if (!$in) {
        fclose($fh);
        throw new RuntimeException('Téléchargement impossible : ni cURL ni allow_url_fopen disponibles.');
    }
    stream_copy_to_stream($in, $fh);
    fclose($in);
    fclose($fh);
}

// ============================================================================
//  État persistant (une seule tâche à la fois)
// ============================================================================
function state_file(): string
{
    return data_dir() . '/state.json';
}

function load_state(): array
{
    $f = state_file();
    $s = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
    return is_array($s) ? $s : ['status' => 'idle', 'log' => []];
}

function save_state(array $s): void
{
    $s['log'] = array_slice($s['log'] ?? [], -300);
    file_put_contents(state_file() . '.tmp', json_encode($s, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    rename(state_file() . '.tmp', state_file());
}

function slog(array &$s, string $level, string $msg): void
{
    $s['log'][] = [date('H:i:s'), $level, $msg];
    @file_put_contents(data_dir() . '/updater.log', date('[Y-m-d H:i:s] ') . strtoupper($level) . " $msg\n", FILE_APPEND);
}


function next_step(array $s): string
{
    $steps = JOBS[$s['job']];
    $i = array_search($s['step'], $steps, true);
    return $steps[$i + 1] ?? 'finish';
}

// ============================================================================
//  Étapes. Chacune renvoie true quand elle est terminée, false s'il faut
//  la reprendre à la requête suivante (temps écoulé).
// ============================================================================
function step_check(array &$s): bool
{
    $p = preflight();
    foreach ($p['checks'] as $c) {
        if ($c['level'] === 'err') {
            throw new RuntimeException($c['label'] . ' : ' . $c['detail']);
        }
    }
    $cur = read_version(ls_dir());
    $tag = $s['to_tag'];
    if (!in_array($tag, remote_versions(), true)) {
        throw new RuntimeException("Version inconnue : $tag");
    }
    if (version_compare(ver_base($tag), $cur['version'], '<=') && empty($s['force'])) {
        throw new RuntimeException("La version $tag n'est pas plus récente que la version installée ({$cur['version']}).");
    }
    if (ver_major($tag) !== ver_major($cur['version']) && empty($s['allow_major'])) {
        throw new RuntimeException("Changement de version majeure ({$cur['version']} → $tag) : cochez l'option correspondante après avoir lu les notes de version.");
    }
    $s['from_version'] = $cur['version'];
    $s['from_db'] = $cur['db'];
    $ls = ls_dir();
    $s['ls_dir'] = $ls;
    $s['work_dir'] = dirname($ls) . '/.' . basename($ls) . '.update-' . $s['ts'];
    if (!is_dir($s['work_dir']) && !@mkdir($s['work_dir'], 0755)) {
        throw new RuntimeException("Impossible de créer {$s['work_dir']}");
    }
    protect_dir($s['work_dir']);
    slog($s, 'info', "Mise à jour {$cur['version']} → $tag");
    return true;
}

function step_download(array &$s): bool
{
    global $CFG;
    $url = $CFG['archive_url'] !== ''
        ? str_replace('{tag}', $s['to_tag'], (string) $CFG['archive_url'])
        : LSU_REPO . '/archive/refs/tags/' . rawurlencode($s['to_tag']) . '.zip';
    $s['zip'] = $s['work_dir'] . '/release.zip';
    slog($s, 'info', "Téléchargement de $url");
    http_download($url, $s['zip']);
    $zip = new ZipArchive();
    if ($zip->open($s['zip']) !== true) {
        throw new RuntimeException("L'archive téléchargée est invalide.");
    }
    $s['extract'] = ['i' => 0, 'n' => $zip->numFiles];
    $zip->close();
    slog($s, 'ok', 'Archive téléchargée (' . human_size((float) filesize($s['zip'])) . ", {$s['extract']['n']} fichiers)");
    return true;
}

function step_extract(array &$s): bool
{
    $zip = new ZipArchive();
    if ($zip->open($s['zip']) !== true) {
        throw new RuntimeException("Impossible d'ouvrir l'archive.");
    }
    $dest = $s['work_dir'] . '/src';
    @mkdir($dest, 0755, true);
    $n = $s['extract']['n'];
    while ($s['extract']['i'] < $n && time_left()) {
        $batch = [];
        for ($i = $s['extract']['i']; $i < min($n, $s['extract']['i'] + 500); $i++) {
            $batch[] = $zip->getNameIndex($i);
        }
        if (!$zip->extractTo($dest, $batch)) {
            throw new RuntimeException("Erreur d'extraction : " . $zip->getStatusString());
        }
        $s['extract']['i'] += count($batch);
    }
    $zip->close();
    if ($s['extract']['i'] < $n) {
        return false;
    }
    // racine de la version : dossier contenant application/config/version.php
    $root = '';
    foreach (scandir($dest) ?: [] as $e) {
        if ($e[0] !== '.' && is_file("$dest/$e/application/config/version.php")) {
            $root = "$dest/$e";
        }
    }
    if ($root === '' && is_file("$dest/application/config/version.php")) {
        $root = $dest;
    }
    if ($root === '' || !is_file("$root/application/commands/console.php")) {
        throw new RuntimeException("L'archive ne contient pas LimeSurvey.");
    }
    $new = read_version($root);
    $s['new_root'] = $root;
    $s['to_version'] = $new['version'];
    $s['to_db'] = $new['db'];
    if ($new['db'] < $s['from_db']) {
        throw new RuntimeException("Rétrogradation de schéma interdite ({$s['from_db']} → {$new['db']}).");
    }
    @unlink($s['zip']);
    slog($s, 'ok', "Extraction terminée : LimeSurvey {$new['version']} (schéma {$new['db']})");
    return true;
}

function step_dbbackup(array &$s): bool
{
    if (db_driver() !== 'mysql') {
        throw new RuntimeException('Sauvegarde intégrée disponible uniquement pour MySQL/MariaDB.');
    }
    if (empty($s['db'])) {
        $tables = db_tables();
        if (!$tables) {
            throw new RuntimeException("Aucune table avec le préfixe « " . db_prefix() . " » trouvée.");
        }
        $ver = read_version(ls_dir())['version'];
        $file = backup_dir() . '/db-' . basename(ls_dir()) . "-$ver-{$s['ts']}-" . bin2hex(random_bytes(4)) . '.sql';
        file_put_contents($file, "-- Sauvegarde LimeSurvey $ver — " . date('c') . "\n"
            . "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n");
        $s['db'] = ['file' => $file, 'tables' => $tables, 'ti' => 0, 'offset' => 0, 'size' => filesize($file)];
        slog($s, 'info', 'Sauvegarde de ' . count($tables) . ' tables…');
    }
    $d = &$s['db'];
    $pdo = db();
    // si une requête précédente a été interrompue, on repart du dernier état enregistré
    $fh = fopen($d['file'], 'c+b');
    ftruncate($fh, $d['size']);
    fseek($fh, 0, SEEK_END);
    while ($d['ti'] < count($d['tables']) && time_left()) {
        $t = $d['tables'][$d['ti']];
        if ($d['offset'] === 0) {
            $create = $pdo->query('SHOW CREATE TABLE ' . qi($t))->fetch()[1];
            fwrite($fh, "\nDROP TABLE IF EXISTS " . qi($t) . ";\n" . str_replace(["\r", "\n"], ' ', $create) . ";\n");
            $d['pk'] = $pdo->query('SHOW KEYS FROM ' . qi($t) . " WHERE Key_name = 'PRIMARY'")->fetchAll(PDO::FETCH_ASSOC);
        }
        $order = $d['pk'] ? ' ORDER BY ' . implode(',', array_map(fn($k) => qi($k['Column_name']), $d['pk'])) : '';
        $rows = $pdo->query('SELECT * FROM ' . qi($t) . $order . " LIMIT 2000 OFFSET {$d['offset']}")->fetchAll();
        $buf = '';
        foreach ($rows as $row) {
            $vals = [];
            foreach ($row as $v) {
                if ($v === null) {
                    $vals[] = 'NULL';
                } elseif (!mb_check_encoding((string) $v, 'UTF-8')) {
                    $vals[] = '0x' . bin2hex((string) $v);   // binaire
                } else {
                    $vals[] = $pdo->quote((string) $v);
                }
            }
            $buf .= ($buf === '' ? 'INSERT INTO ' . qi($t) . ' VALUES ' : ',') . '(' . implode(',', $vals) . ')';
            if (strlen($buf) > 500000) {
                fwrite($fh, $buf . ";\n");
                $buf = '';
            }
        }
        if ($buf !== '') {
            fwrite($fh, $buf . ";\n");
        }
        if (count($rows) < 2000) {
            $d['ti']++;
            $d['offset'] = 0;
        } else {
            $d['offset'] += 2000;
        }
    }
    fflush($fh);
    $d['size'] = ftell($fh);
    fclose($fh);
    $s['progress'] = ['label' => 'Tables sauvegardées', 'done' => $d['ti'], 'total' => count($d['tables'])];
    if ($d['ti'] < count($d['tables'])) {
        return false;
    }
    $n = dump_table_count($d['file']);
    if ($n !== count($d['tables'])) {
        @rename($d['file'], $d['file'] . '.INVALIDE');
        throw new RuntimeException("Sauvegarde invalide ($n tables sur " . count($d['tables']) . '). Rien n\'a été modifié.');
    }
    $s['db_file'] = $d['file'];
    $s['last_backup'] = $d['file'];
    slog($s, 'ok', "Base sauvegardée : " . basename($d['file']) . ' (' . human_size((float) filesize($d['file'])) . ", $n tables)");
    unset($s['db'], $s['progress']);
    return true;
}

function dump_table_count(string $file): int
{
    $n = 0;
    $fh = fopen($file, 'rb');
    while (($l = fgets($fh)) !== false) {
        if (strncmp($l, 'CREATE TABLE', 12) === 0) {
            $n++;
        }
    }
    fclose($fh);
    return $n;
}

function step_stage(array &$s): bool
{
    global $CFG;
    $ls = $s['ls_dir'];
    $new = $s['work_dir'] . '/new';
    if (!is_dir($new)) {
        if (!@rename($s['new_root'], $new)) {
            throw new RuntimeException('Impossible de préparer la nouvelle arborescence.');
        }
    }
    $kept = [];
    // 1) fichiers de configuration propres à l'installation
    foreach (scandir("$ls/application/config") ?: [] as $e) {
        $f = "$ls/application/config/$e";
        if (is_file($f) && !file_exists("$new/application/config/$e")) {
            copy_tree($f, "$new/application/config/$e");
            $kept[] = "application/config/$e";
        }
    }
    // 2) upload/
    if (is_dir("$ls/upload")) {
        rm_tree("$new/upload");
        copy_tree("$ls/upload", "$new/upload", true);
        $kept[] = 'upload/';
    }
    // 3) plugins et thèmes ajoutés hors upload/
    foreach (['plugins', 'themes/survey', 'themes/admin', 'themes/question'] as $d) {
        foreach (is_dir("$ls/$d") ? (scandir("$ls/$d") ?: []) : [] as $e) {
            if ($e[0] !== '.' && is_dir("$ls/$d/$e") && !file_exists("$new/$d/$e")) {
                @mkdir("$new/$d", 0755, true);
                copy_tree("$ls/$d/$e", "$new/$d/$e");
                $kept[] = "$d/$e";
            }
        }
    }
    // 4) éléments de la racine étrangers à LimeSurvey
    foreach (scandir($ls) ?: [] as $e) {
        if ($e === '.' || $e === '..' || is_dev_file($e)) {
            continue;
        }
        if (!file_exists("$new/$e") && !is_link("$new/$e")) {
            copy_tree("$ls/$e", "$new/$e");
            $kept[] = "$e (hors LimeSurvey)";
        }
    }
    // 5) .htaccess
    if (!empty($s['keep_htaccess']) && is_file("$ls/.htaccess")) {
        copy_tree("$ls/.htaccess", "$new/.htaccess.tmp");
        rename("$new/.htaccess.tmp", "$new/.htaccess");
        $kept[] = '.htaccess';
    }
    foreach (['tmp/assets', 'tmp/runtime', 'tmp/upload', 'upload'] as $d) {
        @mkdir("$new/$d", 0755, true);
    }
    @chmod($new, fileperms($ls) & 07777);
    slog($s, 'ok', 'Conservés : ' . implode(', ', $kept));
    return true;
}

function step_swap(array &$s): bool
{
    $ls = $s['ls_dir'];
    $old = dirname($ls) . '/.' . basename($ls) . ".old-{$s['from_version']}-{$s['ts']}";
    if (!@rename($ls, $old)) {
        throw new RuntimeException("Impossible de renommer $ls (droits ?)");
    }
    if (!@rename($s['work_dir'] . '/new', $ls)) {
        @rename($old, $ls);
        throw new RuntimeException('Bascule impossible : installation d\'origine remise en place.');
    }
    if (fn_enabled('opcache_reset')) {
        @opcache_reset();
    }
    $s['old_dir'] = $old;
    $s['last_update'] = [
        'ls_dir' => $ls, 'old_dir' => $old, 'db_file' => $s['db_file'] ?? '',
        'from_version' => $s['from_version'], 'to_version' => $s['to_version'] ?? '', 'ts' => $s['ts'],
    ];
    slog($s, 'ok', 'Nouvelle version en place. Ancienne conservée : ' . basename($old));
    return true;
}

function find_php_cli(): string
{
    global $CFG;
    static $found = null;
    if ($found !== null) {
        return $found;
    }
    $found = '';
    if (!fn_enabled('proc_open')) {
        return '';
    }
    $cands = array_filter([(string) $CFG['php_cli'], PHP_BINDIR . '/php',
        '/usr/bin/php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, '/usr/local/bin/php', '/usr/bin/php', 'php']);
    foreach ($cands as $bin) {
        [$code, $out] = run_cmd([$bin, '-r', 'echo PHP_SAPI, " ", PHP_VERSION;'], __DIR__, 20);
        if ($code === 0 && strncmp($out, 'cli ', 4) === 0) {
            return $found = $bin;
        }
    }
    return '';
}

function run_cmd(array $cmd, string $cwd, int $timeout): array
{
    $p = @proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $cwd);
    if (!is_resource($p)) {
        return [-1, 'proc_open a échoué'];
    }
    stream_set_blocking($pipes[1], false);
    $out = '';
    $end = time() + $timeout;
    while (true) {
        $out .= (string) stream_get_contents($pipes[1]);
        $st = proc_get_status($p);
        if (!$st['running']) {
            $out .= (string) stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            proc_close($p);
            return [$st['exitcode'], trim($out)];
        }
        if (time() > $end) {
            proc_terminate($p);
            return [-1, trim($out) . "\n(délai dépassé)"];
        }
        usleep(100000);
    }
}

function step_migrate(array &$s): bool
{
    if (db_schema_version() === (int) $s['to_db']) {
        slog($s, 'ok', "Schéma de la base déjà à jour ({$s['to_db']}).");
        return true;
    }
    $php = find_php_cli();
    if ($php !== '') {
        extend_time(900);
        slog($s, 'info', "Migration de la base avec {$php}…");
        $before = db_schema_version();
        [$code, $out] = run_cmd([$php, 'application/commands/console.php', 'updatedb'], $s['ls_dir'], 840);
        foreach (array_filter(explode("\n", $out)) as $l) {
            slog($s, 'info', '  ' . $l);
        }
        $after = db_schema_version();
        if ($code === 0 && $after === (int) $s['to_db']) {
            slog($s, 'ok', "Base migrée (schéma $after).");
            return true;
        }
        if ($after !== $before) {
            // migration partielle : on revient en arrière automatiquement
            slog($s, 'err', "Migration interrompue (schéma $before → $after) : retour arrière automatique.");
            start_job($s, 'rollback', false);
            return false;
        }
        slog($s, 'warn', 'La migration en ligne de commande a échoué ; elle peut être faite depuis l\'administration.');
    } else {
        slog($s, 'warn', 'PHP en ligne de commande indisponible sur cet hébergement.');
    }
    $s['status'] = 'manual';
    return false;
}

function step_cache(array &$s): bool
{
    $ls = $s['ls_dir'] ?? ls_dir();
    foreach (['tmp/assets', 'tmp/runtime'] as $d) {
        if (!rm_tree("$ls/$d", true, ['index.html', '.htaccess'])) {
            return false;
        }
    }
    slog($s, 'ok', 'Caches vidés.');
    return true;
}

function step_finish(array &$s): bool
{
    if (!empty($s['work_dir']) && is_dir($s['work_dir']) && !rm_tree($s['work_dir'])) {
        return false;
    }
    $msg = [
        'update'   => 'LimeSurvey est à jour : ' . ($s['from_version'] ?? '') . ' → ' . read_version(ls_dir())['version'] . '.',
        'backup'   => 'Sauvegarde terminée.',
        'rollback' => 'Retour arrière terminé : LimeSurvey ' . read_version(ls_dir())['version'] . '.',
        'cleanup'  => 'Anciennes versions supprimées.',
    ][$s['job']];
    slog($s, 'ok', $msg);
    $s['status'] = 'done';
    return true;
}

// ----------------------------------------------------------- retour arrière ---
function step_rb_check(array &$s): bool
{
    $m = $s['last_update'] ?? null;
    if (!$m) {
        throw new RuntimeException('Aucune mise à jour à annuler.');
    }
    if ($m['db_file'] === '' || !is_file($m['db_file']) || dump_table_count($m['db_file']) === 0) {
        throw new RuntimeException('Sauvegarde de la base absente ou vide : retour arrière refusé, rien n\'a été modifié.');
    }
    if (!is_dir($m['old_dir']) && read_version($m['ls_dir'])['version'] !== $m['from_version']) {
        throw new RuntimeException('L\'ancienne version a été supprimée : impossible de restaurer les fichiers.');
    }
    $s['ls_dir'] = $m['ls_dir'];
    slog($s, 'info', "Retour à la version {$m['from_version']}…");
    return true;
}

function step_rb_files(array &$s): bool
{
    $m = $s['last_update'];
    if (!is_dir($m['old_dir'])) {
        return true;   // fichiers déjà restaurés
    }
    $ls = $m['ls_dir'];
    $failed = dirname($ls) . '/.' . basename($ls) . '.failed-' . date('Ymd-His');
    if (is_dir($ls) && !@rename($ls, $failed)) {
        throw new RuntimeException("Impossible de déplacer $ls");
    }
    if (!@rename($m['old_dir'], $ls)) {
        @rename($failed, $ls);
        throw new RuntimeException('Restauration des fichiers impossible.');
    }
    if (fn_enabled('opcache_reset')) {
        @opcache_reset();
    }
    // fichiers téléversés depuis la mise à jour
    if (is_dir("$failed/upload")) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$failed/upload", FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST);
        foreach ($it as $f) {
            $rel = substr($f->getPathname(), strlen("$failed/upload"));
            $dst = "$ls/upload$rel";
            if (!file_exists($dst)) {
                $f->isDir() ? @mkdir($dst, 0755, true) : @copy($f->getPathname(), $dst);
            }
        }
    }
    $s['failed_dir'] = $failed;
    slog($s, 'ok', "Fichiers {$m['from_version']} restaurés (version abandonnée : " . basename($failed) . ').');
    return true;
}

function step_rb_db(array &$s): bool
{
    $m = $s['last_update'];
    $pdo = db();
    if (empty($s['restore'])) {
        foreach (db_tables() as $t) {
            $pdo->exec('DROP TABLE IF EXISTS ' . qi($t));
        }
        $s['restore'] = ['pos' => 0, 'size' => filesize($m['db_file'])];
        slog($s, 'info', 'Restauration de la base…');
    }
    $fh = fopen($m['db_file'], 'rb');
    fseek($fh, $s['restore']['pos']);
    while (time_left() && ($l = fgets($fh)) !== false) {
        $l = rtrim($l, "\n");
        if ($l !== '' && strncmp($l, '--', 2) !== 0) {
            $pdo->exec($l);
        }
        $s['restore']['pos'] = ftell($fh);
    }
    $eof = feof($fh);
    fclose($fh);
    $s['progress'] = ['label' => 'Restauration', 'done' => $s['restore']['pos'], 'total' => $s['restore']['size'], 'bytes' => true];
    if (!$eof) {
        return false;
    }
    unset($s['restore'], $s['progress']);
    slog($s, 'ok', 'Base restaurée (schéma ' . db_schema_version() . ').');
    unset($s['last_update']);
    return true;
}

// ----------------------------------------------------------------- ménage ---
function leftover_dirs(): array
{
    $ls = ls_dir();
    $out = [];
    foreach (scandir(dirname($ls)) ?: [] as $e) {
        if (strpos($e, '.' . basename($ls) . '.') === 0 && preg_match('/\.(old|failed|update)-/', $e)) {
            $out[] = dirname($ls) . "/$e";
        }
    }
    return $out;
}

function step_cleanup(array &$s): bool
{
    foreach (leftover_dirs() as $d) {
        if (!rm_tree($d)) {
            return false;
        }
        slog($s, 'ok', 'Supprimé : ' . basename($d));
    }
    unset($s['last_update']);
    return true;
}

// ============================================================================
//  Moteur
// ============================================================================
function start_job(array &$s, string $job, bool $resetLog = true): void
{
    $s['job'] = $job;
    $s['step'] = JOBS[$job][0];
    $s['status'] = 'running';
    $s['error'] = '';
    if ($resetLog) {
        $s['log'] = [];
    }
    unset($s['db'], $s['restore'], $s['progress']);
}

function run_steps(): array
{
    $lock = fopen(data_dir() . '/lock', 'c');
    if (!flock($lock, LOCK_EX | LOCK_NB)) {
        return load_state();   // une autre requête travaille déjà
    }
    $s = load_state();
    deadline();
    try {
        while (($s['status'] ?? '') === 'running' && time_left()) {
            $step = $s['step'];
            $fn = 'step_' . $step;
            $job = $s['job'];
            $done = $fn($s);
            if ($s['job'] !== $job) {           // une étape a démarré une autre tâche
                save_state($s);
                continue;
            }
            if ($done && $s['status'] === 'running') {
                $s['step'] = next_step($s);
            }
            save_state($s);
        }
    } catch (Throwable $e) {
        $s['status'] = 'error';
        $s['error'] = $e->getMessage();
        slog($s, 'err', $e->getMessage());
        if (($s['job'] ?? '') === 'update' && in_array($s['step'], ['check', 'download', 'extract', 'dbbackup', 'stage'], true)
            && !empty($s['work_dir']) && is_dir($s['work_dir'])) {
            slog($s, 'info', 'Le site n\'a pas été modifié.');
        }
        save_state($s);
    }
    flock($lock, LOCK_UN);
    return $s;
}

function public_state(array $s): array
{
    $job = $s['job'] ?? '';
    $steps = [];
    if ($job) {
        $cur = array_search($s['step'], JOBS[$job], true);
        foreach (JOBS[$job] as $i => $st) {
            $steps[] = ['label' => STEP_LABELS[$st],
                'state' => $i < $cur || ($i === $cur && $s['status'] === 'done') ? 'done'
                    : ($i === $cur ? ($s['status'] === 'error' ? 'error' : ($s['status'] === 'manual' ? 'manual' : 'current')) : 'todo')];
        }
    }
    $p = $s['progress'] ?? null;
    if (($s['step'] ?? '') === 'extract' && !empty($s['extract'])) {
        $p = ['label' => 'Fichiers extraits', 'done' => $s['extract']['i'], 'total' => $s['extract']['n']];
    }
    return [
        'job' => $job, 'status' => $s['status'] ?? 'idle', 'error' => $s['error'] ?? '',
        'steps' => $steps, 'progress' => $p, 'log' => array_slice($s['log'] ?? [], -150),
        'can_rollback' => !empty($s['last_update']) && ($s['status'] ?? '') !== 'running',
        'last_update' => $s['last_update'] ?? null,
        'leftovers' => array_map('basename', leftover_dirs()),
    ];
}

// ============================================================================
//  Sauvegardes
// ============================================================================
/** Sauvegarde nécessaire au retour arrière (à ne pas supprimer). */
function protected_backup(): string
{
    $s = load_state();
    return !empty($s['last_update']['db_file']) ? basename((string) $s['last_update']['db_file']) : '';
}

function list_backups(): array
{
    $dir = backup_dir();
    $out = [];
    foreach (scandir($dir) ?: [] as $e) {
        if (preg_match('/^db-.+\.sql(\.INVALIDE)?$/', $e) && is_file("$dir/$e")) {
            $out[] = ['name' => $e, 'size' => human_size((float) filesize("$dir/$e")), 'mtime' => filemtime("$dir/$e"),
                'date' => date('d/m/Y H:i', (int) filemtime("$dir/$e")), 'invalid' => substr($e, -9) === '.INVALIDE',
                'protected' => $e === protected_backup()];
        }
    }
    usort($out, fn($a, $b) => $b['mtime'] <=> $a['mtime']);   // plus récentes d'abord
    return $out;
}

/** Chemin d'une sauvegarde, après validation stricte du nom (aucun autre fichier accessible). */
function backup_path(string $name): string
{
    if (!preg_match('/^db-[A-Za-z0-9._+-]+\.sql(\.INVALIDE)?$/', $name) || strpos($name, '..') !== false) {
        throw new RuntimeException('Nom de fichier invalide.');
    }
    return backup_dir() . '/' . $name;
}

/** Envoie une sauvegarde au navigateur (session authentifiée requise, vérifiée plus haut). */
function download_backup(string $name): void
{
    try {
        $f = backup_path($name);
        if (!is_file($f)) {
            throw new RuntimeException('Sauvegarde introuvable.');
        }
    } catch (Throwable $e) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        exit($e->getMessage());
    }
    session_write_close();
    extend_time(3600);
    while (ob_get_level()) {
        ob_end_clean();
    }
    header('Content-Type: application/sql');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . filesize($f));
    readfile($f);
    $s = load_state();
    slog($s, 'info', "Sauvegarde téléchargée : $name");
    save_state($s);
    exit;
}

function delete_backup(string $name): void
{
    $f = backup_path($name);
    if (!is_file($f)) {
        throw new RuntimeException("Sauvegarde introuvable : $name");
    }
    if ($name === protected_backup()) {
        throw new RuntimeException('Cette sauvegarde sert au retour arrière de la dernière mise à jour : '
            . 'supprimez d\'abord les anciennes versions si vous n\'en avez plus besoin.');
    }
    if (!@unlink($f)) {
        throw new RuntimeException("Suppression impossible : $name");
    }
}

function assert_idle(): void
{
    $st = load_state()['status'] ?? 'idle';
    if ($st === 'running' || $st === 'manual') {
        throw new RuntimeException('Une opération est en cours : réessayez quand elle sera terminée.');
    }
}

// ============================================================================
//  Vérifications préalables
// ============================================================================
function preflight(): array
{
    global $CFG;
    $c = [];
    $add = function ($level, $label, $detail = '') use (&$c) {
        $c[] = ['level' => $level, 'label' => $label, 'detail' => $detail];
    };
    $ls = ls_dir();
    $info = ['ls_dir' => $ls];
    if (!is_file("$ls/application/config/version.php")) {
        $add('err', 'Dossier LimeSurvey', "introuvable : $ls (paramètre limesurvey_dir)");
        return ['checks' => $c, 'info' => $info];
    }
    $v = read_version($ls);
    $info += ['version' => $v['version'], 'db' => $v['db']];
    $add('ok', 'LimeSurvey', "{$v['version']} (schéma {$v['db']})");

    is_writable($ls) && is_writable(dirname($ls))
        ? $add('ok', 'Droits d\'écriture', 'dossier et dossier parent')
        : $add('err', 'Droits d\'écriture', 'PHP ne peut pas écrire dans ' . $ls . ' ou ' . dirname($ls));

    try {
        $drv = db_driver();
        $info['driver'] = $drv;
        if ($drv !== 'mysql') {
            $add('err', 'Base de données', "pilote « $drv » non pris en charge (MySQL/MariaDB uniquement)");
        } else {
            $info['schema'] = db_schema_version();
            $add('ok', 'Base de données', 'MySQL/MariaDB, ' . count(db_tables()) . ' tables, préfixe « ' . db_prefix() . ' »');
        }
    } catch (Throwable $e) {
        $add('err', 'Base de données', $e->getMessage());
    }
    class_exists('ZipArchive') ? $add('ok', 'Extension zip', 'disponible')
        : $add('err', 'Extension zip', 'absente : activez « zip » dans la configuration PHP de l\'hébergement');
    (fn_enabled('curl_init') || ini_get('allow_url_fopen'))
        ? $add('ok', 'Accès Internet', fn_enabled('curl_init') ? 'cURL' : 'allow_url_fopen')
        : $add('err', 'Accès Internet', 'ni cURL ni allow_url_fopen');
    $bd = backup_dir();
    $add(strpos($bd, __DIR__) === 0 ? 'warn' : 'ok', 'Sauvegardes', $bd
        . (strpos($bd, __DIR__) === 0 ? ' (dans le dossier web, protégé par .htaccess)' : ''));
    $free = fn_enabled('disk_free_space') ? @disk_free_space(dirname($ls)) : false;
    if ($free !== false) {
        $add($free < 1.5e9 ? 'warn' : 'ok', 'Espace disque libre', human_size((float) $free) . ($free < 1.5e9 ? ' (1,5 Go recommandés)' : ''));
    }
    $php = find_php_cli();
    $php !== '' ? $add('ok', 'Migration automatique', "PHP CLI : $php")
        : $add('warn', 'Migration automatique', 'indisponible : elle se fera depuis l\'administration LimeSurvey');
    $max = (int) ini_get('max_execution_time');
    $add('ok', 'Limite de temps PHP', $max ? "$max s (travail découpé en étapes)" : 'aucune');
    return ['checks' => $c, 'info' => $info];
}

// ============================================================================
//  API JSON
// ============================================================================
function api(): void
{
    header('Content-Type: application/json; charset=utf-8');
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !hash_equals($_SESSION['csrf'], (string) ($_SERVER['HTTP_X_CSRF'] ?? ''))) {
        http_response_code(403);
        echo json_encode(['error' => 'Requête refusée (jeton de sécurité invalide).']);
        exit;
    }
    session_write_close();   // ne bloque pas les autres requêtes
    $action = (string) $_GET['api'];
    try {
        switch ($action) {
            case 'status':
                $out = ['state' => public_state(load_state())];
                break;
            case 'overview':
                $p = preflight();
                $versions = [];
                try {
                    $versions = remote_versions(!empty($_POST['refresh']));
                } catch (Throwable $e) {
                    $p['checks'][] = ['level' => 'err', 'label' => 'Versions disponibles', 'detail' => $e->getMessage()];
                }
                $out = ['preflight' => $p, 'versions' => $versions, 'state' => public_state(load_state()),
                    'backups' => list_backups()];
                break;
            case 'delete_backups':   // suppression d'une sélection
                assert_idle();
                $names = array_filter(explode("\n", (string) ($_POST['names'] ?? '')));
                foreach ($names as $n) {
                    delete_backup($n);
                }
                $s = load_state();
                slog($s, 'ok', count($names) . ' sauvegarde(s) supprimée(s).');
                save_state($s);
                $out = ['backups' => list_backups(), 'deleted' => count($names)];
                break;
            case 'prune_backups':    // ne garder que les N plus récentes
                assert_idle();
                $keep = max(1, (int) ($_POST['keep'] ?? 3));
                $n = 0;
                foreach (array_slice(list_backups(), $keep) as $b) {
                    if (!$b['protected']) {
                        delete_backup($b['name']);
                        $n++;
                    }
                }
                $s = load_state();
                slog($s, 'ok', "$n ancienne(s) sauvegarde(s) supprimée(s), $keep conservée(s).");
                save_state($s);
                $out = ['backups' => list_backups(), 'deleted' => $n];
                break;
            case 'start':
                $s = load_state();
                $job = (string) ($_POST['job'] ?? '');
                if (($s['status'] ?? '') === 'running'
                    || (($s['status'] ?? '') === 'manual' && $job !== 'rollback')) {
                    throw new RuntimeException('Une opération est déjà en cours.');
                }
                if (!isset(JOBS[$job])) {
                    throw new RuntimeException('Opération inconnue.');
                }
                start_job($s, $job);
                $s['ts'] = date('Ymd-His');
                unset($s['work_dir'], $s['db_file'], $s['old_dir'], $s['failed_dir']);
                if ($job === 'update') {
                    global $CFG;
                    $s['to_tag'] = (string) ($_POST['tag'] ?? '');
                    $s['allow_major'] = !empty($_POST['allow_major']);
                    $s['keep_htaccess'] = isset($_POST['keep_htaccess']) ? !empty($_POST['keep_htaccess']) : (bool) $CFG['keep_htaccess'];
                }
                save_state($s);
                $out = ['state' => public_state(run_steps())];
                break;
            case 'step':
                $out = ['state' => public_state(run_steps())];
                break;
            case 'verify':   // après une migration faite depuis l'administration
                $s = load_state();
                if (($s['status'] ?? '') !== 'manual') {
                    throw new RuntimeException('Aucune migration en attente.');
                }
                if (db_schema_version() !== (int) $s['to_db']) {
                    throw new RuntimeException('La base n\'est pas encore migrée (schéma ' . db_schema_version() . ', attendu ' . $s['to_db'] . ').');
                }
                slog($s, 'ok', 'Migration constatée (schéma ' . $s['to_db'] . ').');
                $s['status'] = 'running';
                $s['step'] = 'cache';
                save_state($s);
                $out = ['state' => public_state(run_steps())];
                break;
            case 'retry':    // reprendre après une erreur, sur la même étape
                $s = load_state();
                if (($s['status'] ?? '') !== 'error') {
                    throw new RuntimeException('Rien à reprendre.');
                }
                $s['status'] = 'running';
                $s['error'] = '';
                save_state($s);
                $out = ['state' => public_state(run_steps())];
                break;
            case 'reset':    // abandonner une opération en erreur (avant la bascule)
                $s = load_state();
                if (($s['status'] ?? '') === 'running') {
                    throw new RuntimeException('Opération en cours.');
                }
                if (!empty($s['work_dir']) && is_dir($s['work_dir'])) {
                    rm_tree($s['work_dir']);
                }
                $s = ['status' => 'idle', 'log' => [], 'last_update' => $s['last_update'] ?? null, 'last_backup' => $s['last_backup'] ?? null];
                save_state($s);
                $out = ['state' => public_state($s)];
                break;
            default:
                throw new RuntimeException('Action inconnue.');
        }
        echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } catch (Throwable $e) {
        http_response_code(400);
        echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// ============================================================================
//  Pages HTML
// ============================================================================
function page_message(string $title, string $html): void
{
    page_header($title);
    echo '<main class="narrow"><div class="card"><h1>' . h($title) . '</h1><p>' . $html . '</p></div></main>';
    page_footer();
    exit;
}

function page_header(string $title): void
{
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="fr"><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width, initial-scale=1">'
       . '<meta name="robots" content="noindex, nofollow">'
       . '<title>' . h($title) . ' — Mise à jour LimeSurvey</title><style>' . css() . '</style></head><body>';
}

function page_footer(): void
{
    echo '</body></html>';
}

function css(): string
{
    return <<<'CSS'
:root{--bg:#f5f6f8;--card:#fff;--ink:#1d2330;--muted:#636b7a;--line:#e1e4ea;--accent:#14833b;--accent-ink:#fff;
--warn:#a35d00;--warn-bg:#fff4e0;--err:#b3261e;--err-bg:#fdeceb;--ok:#14833b;--ok-bg:#e7f5ec;--code:#eef0f4}
@media (prefers-color-scheme:dark){:root{--bg:#14171c;--card:#1d2129;--ink:#e6e8ec;--muted:#9aa3b2;--line:#2e3440;
--accent:#3fb96a;--accent-ink:#0b1a10;--warn:#f0b35a;--warn-bg:#3a2c14;--err:#f28b82;--err-bg:#3b1d1b;--ok:#6fd394;--ok-bg:#16301f;--code:#262b35}}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--ink);font:15px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}
main{max-width:980px;margin:0 auto;padding:24px 16px 64px}main.narrow{max-width:420px;padding-top:12vh}
header.top{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:20px}
h1{font-size:22px;margin:0 0 12px}h2{font-size:16px;margin:0 0 12px}
.card{background:var(--card);border:1px solid var(--line);border-radius:12px;padding:20px;margin-bottom:16px}
.grid{display:grid;grid-template-columns:1fr 1fr;gap:16px}@media (max-width:760px){.grid{grid-template-columns:1fr}}
.kv{display:grid;grid-template-columns:auto 1fr;gap:6px 16px;margin:0}.kv dt{color:var(--muted)}.kv dd{margin:0;font-weight:600;word-break:break-all}
.big{font-size:28px;font-weight:700;line-height:1.1}.muted{color:var(--muted)}
label{display:block;font-weight:600;margin:12px 0 6px}input[type=password],select{width:100%;padding:10px 12px;border:1px solid var(--line);
border-radius:8px;background:var(--bg);color:var(--ink);font:inherit}.check{display:flex;gap:8px;align-items:flex-start;font-weight:400;margin:10px 0}
.check input{margin-top:4px}.btn{display:inline-flex;align-items:center;gap:6px;border:1px solid var(--line);background:var(--card);color:var(--ink);
padding:9px 16px;border-radius:8px;font:inherit;font-weight:600;cursor:pointer;text-decoration:none}.btn:hover{border-color:var(--muted)}
.btn.primary{background:var(--accent);border-color:var(--accent);color:var(--accent-ink)}.btn.danger{color:var(--err)}
.btn:disabled{opacity:.5;cursor:not-allowed}.actions{display:flex;flex-wrap:wrap;gap:10px;margin-top:16px}
form .btn{margin-top:16px;width:100%;justify-content:center}
.checks{list-style:none;margin:0;padding:0}.checks li{display:flex;gap:10px;padding:6px 0;border-bottom:1px solid var(--line)}.checks li:last-child{border:0}
.dot{flex:none;width:20px;height:20px;border-radius:50%;display:grid;place-items:center;font-size:12px;font-weight:700;margin-top:1px}
.dot.ok{background:var(--ok-bg);color:var(--ok)}.dot.warn{background:var(--warn-bg);color:var(--warn)}.dot.err{background:var(--err-bg);color:var(--err)}
.alert{padding:12px 14px;border-radius:8px;margin:0 0 12px}.alert.err{background:var(--err-bg);color:var(--err)}.alert.warn{background:var(--warn-bg);color:var(--warn)}
.alert.ok{background:var(--ok-bg);color:var(--ok)}
.steps{list-style:none;margin:0 0 12px;padding:0;display:flex;flex-wrap:wrap;gap:6px}.steps li{font-size:13px;padding:4px 10px;border-radius:99px;border:1px solid var(--line);color:var(--muted)}
.steps li.done{background:var(--ok-bg);color:var(--ok);border-color:transparent}.steps li.current{border-color:var(--accent);color:var(--ink);font-weight:600}
.steps li.error{background:var(--err-bg);color:var(--err);border-color:transparent}.steps li.manual{background:var(--warn-bg);color:var(--warn);border-color:transparent}
.bar{height:8px;background:var(--line);border-radius:99px;overflow:hidden;margin:6px 0 4px}.bar>div{height:100%;background:var(--accent);transition:width .3s}
.log{background:var(--code);border-radius:8px;padding:12px;font:12.5px/1.6 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;max-height:340px;overflow:auto;white-space:pre-wrap;word-break:break-word}
.log .ok{color:var(--ok)}.log .warn{color:var(--warn)}.log .err{color:var(--err)}code{background:var(--code);padding:1px 5px;border-radius:4px}
.hidden{display:none!important}
.inline{display:inline-flex;align-items:center;gap:6px}.inline select{width:auto;padding:6px 8px}
#backups li{align-items:center}#backups label{display:flex;gap:10px;align-items:center;margin:0;font-weight:400;flex:1;min-width:0}
#backups .name{word-break:break-all}.tag{font-size:12px;padding:1px 8px;border-radius:99px;background:var(--code);color:var(--muted);white-space:nowrap}
.tag.err{background:var(--err-bg);color:var(--err)}.btn.small{padding:4px 10px;font-size:13px;margin-left:8px}.tag.keep{background:var(--ok-bg);color:var(--ok)}
CSS;
}

function render_app(): void
{
    global $CFG;
    page_header('Mise à jour');
    $csrf = h($_SESSION['csrf']);
    $adminUrl = h(rtrim((string) $CFG['limesurvey_url'], '/') . '/index.php?r=admin');
    $keep = $CFG['keep_htaccess'] ? 'checked' : '';
    $ver = LSU_VERSION;
    echo <<<HTML
<main>
<header class="top"><h1>Mise à jour LimeSurvey</h1><a class="btn" href="?logout=1">Déconnexion</a></header>
<div id="global-error" class="alert err hidden"></div>
<div class="grid">
  <section class="card">
    <h2>Installation</h2>
    <div class="big" id="cur-version">…</div>
    <p class="muted" id="cur-detail"></p>
    <dl class="kv"><dt>Dossier</dt><dd id="ls-dir">…</dd><dt>Dernière version</dt><dd id="latest">…</dd></dl>
  </section>
  <section class="card">
    <h2>Mettre à jour</h2>
    <label for="tag">Version cible</label>
    <select id="tag"></select>
    <label class="check"><input type="checkbox" id="keep_htaccess" $keep> Conserver mon fichier .htaccess</label>
    <label class="check"><input type="checkbox" id="allow_major"> Autoriser le passage à une version majeure supérieure</label>
    <div class="actions">
      <button class="btn primary" id="btn-update">Mettre à jour</button>
      <button class="btn" id="btn-backup">Sauvegarder la base</button>
    </div>
  </section>
</div>
<section class="card" id="job-card">
  <h2 id="job-title">Opérations</h2>
  <ul class="steps" id="steps"></ul>
  <div id="progress" class="hidden"><div class="bar"><div id="bar" style="width:0"></div></div><div class="muted" id="progress-label"></div></div>
  <div id="manual" class="alert warn hidden">
    <strong>Dernière étape à faire dans LimeSurvey.</strong> Les nouveaux fichiers sont en place, mais la base doit être migrée
    depuis l'administration (la ligne de commande PHP n'est pas disponible ici).<br>
    1. Ouvrez <a href="$adminUrl" target="_blank" rel="noopener">l'administration LimeSurvey</a> et connectez-vous en super-administrateur ;<br>
    2. LimeSurvey propose la mise à jour de la base : validez ;<br>
    3. Revenez ici et cliquez sur « Vérifier ».
    <div class="actions"><button class="btn primary" id="btn-verify">Vérifier</button></div>
  </div>
  <div id="done" class="alert ok hidden"></div>
  <div id="job-error" class="alert err hidden"></div>
  <div class="log" id="log"><span class="muted">Aucune opération en cours.</span></div>
  <div class="actions">
    <button class="btn hidden" id="btn-retry">Reprendre</button>
    <button class="btn hidden" id="btn-reset">Abandonner</button>
    <button class="btn danger hidden" id="btn-rollback">Revenir à la version précédente</button>
    <button class="btn hidden" id="btn-cleanup">Supprimer les anciennes versions</button>
  </div>
</section>
<section class="card">
  <h2>Sauvegardes de la base</h2>
  <p class="muted" id="bk-summary"></p>
  <ul class="checks" id="backups"></ul>
  <div class="actions">
    <button class="btn danger" id="btn-bk-delete" disabled>Supprimer la sélection</button>
    <span class="inline">Garder les <select id="bk-keep"><option>1</option><option>2</option><option selected>3</option><option>5</option><option>10</option></select> plus récentes</span>
    <button class="btn" id="btn-bk-prune">Supprimer les plus anciennes</button>
  </div>
</section>
<section class="card">
  <h2>Vérifications</h2>
  <ul class="checks" id="checks"><li class="muted">Chargement…</li></ul>
</section>
<p class="muted">limesurvey-updater $ver</p>
</main>
<script>
const CSRF = "$csrf";
HTML;
    echo js();
    echo '</script>';
    page_footer();
}

function js(): string
{
    return <<<'JS'
const $ = id => document.getElementById(id);
let info = {}, busy = false;

async function api(action, data = {}) {
  const body = new FormData();
  for (const [k, v] of Object.entries(data)) body.append(k, v);
  let r;
  try {
    r = await fetch('?api=' + action, {method: 'POST', headers: {'X-CSRF': CSRF}, body, credentials: 'same-origin'});
  } catch (e) { throw new Error('Connexion au serveur impossible.'); }
  let j;
  try { j = await r.json(); } catch (e) { throw new Error('Réponse invalide du serveur (HTTP ' + r.status + '). Le délai d\'exécution a peut-être été dépassé : cliquez sur « Reprendre ».'); }
  if (!r.ok || j.error) throw new Error(j.error || ('Erreur HTTP ' + r.status));
  return j;
}

function showError(msg) { const e = $('global-error'); e.textContent = msg; e.classList.toggle('hidden', !msg); }

function renderOverview(o) {
  const p = o.preflight, i = p.info;
  info = i;
  $('cur-version').textContent = i.version ? 'LimeSurvey ' + i.version : 'Introuvable';
  $('cur-detail').textContent = i.db ? 'Schéma de base ' + (i.schema ?? '?') + ' (fichiers : ' + i.db + ')' : '';
  $('ls-dir').textContent = i.ls_dir || '';
  $('checks').innerHTML = '';
  for (const c of p.checks) {
    const li = document.createElement('li');
    const sym = {ok: '✓', warn: '!', err: '✕'}[c.level];
    li.innerHTML = '<span class="dot ' + c.level + '">' + sym + '</span><span><strong></strong> <span class="muted"></span></span>';
    li.querySelector('strong').textContent = c.label;
    li.querySelector('.muted').textContent = c.detail;
    $('checks').appendChild(li);
  }
  const sel = $('tag'); sel.innerHTML = '';
  const cur = i.version || '0', major = parseInt(cur);
  const newer = o.versions.filter(v => cmp(base(v), cur) > 0).reverse();
  const latestSame = newer.find(v => parseInt(v) === major);
  $('latest').textContent = o.versions.length ? o.versions[o.versions.length - 1] : '?';
  for (const v of newer) {
    const opt = document.createElement('option');
    opt.value = v; opt.textContent = v + (parseInt(v) !== major ? ' (version majeure)' : '') + (v === latestSame ? ' — recommandée' : '');
    if (v === latestSame) opt.selected = true;
    sel.appendChild(opt);
  }
  if (!newer.length) { const opt = document.createElement('option'); opt.textContent = 'Déjà à jour'; opt.value = ''; sel.appendChild(opt); }
  $('btn-update').disabled = !newer.length || busy;
  renderState(o.state);
  renderBackups(o.backups);
}

function renderBackups(list) {
  const ul = $('backups'); ul.innerHTML = '';
  $('bk-summary').textContent = list.length
    ? list.length + ' sauvegarde(s), de la plus récente à la plus ancienne.'
    : 'Aucune sauvegarde pour le moment.';
  for (const b of list) {
    const li = document.createElement('li');
    li.innerHTML = '<label><input type="checkbox"><span class="name"></span></label><span class="muted"></span>';
    const cb = li.querySelector('input');
    cb.value = b.name; cb.disabled = b.protected; cb.onchange = updateBkButtons;
    li.querySelector('.name').textContent = b.name;
    li.querySelector('span.muted').textContent = b.date + ' · ' + b.size;
    if (!b.invalid) {
      const a = document.createElement('a');
      a.className = 'btn small'; a.textContent = 'Télécharger';
      a.href = '?download=' + encodeURIComponent(b.name); a.setAttribute('download', b.name);
      li.appendChild(a);
    }
    if (b.protected) li.querySelector('label').insertAdjacentHTML('beforeend', '<span class="tag keep" title="Nécessaire pour revenir à la version précédente">retour arrière</span>');
    if (b.invalid) li.querySelector('label').insertAdjacentHTML('beforeend', '<span class="tag err">invalide</span>');
    ul.appendChild(li);
  }
  $('btn-bk-prune').disabled = list.length <= 1;
  updateBkButtons();
}

const checkedBackups = () => [...document.querySelectorAll('#backups input:checked')].map(c => c.value);
function updateBkButtons() {
  const n = checkedBackups().length;
  $('btn-bk-delete').disabled = !n;
  $('btn-bk-delete').textContent = n ? 'Supprimer la sélection (' + n + ')' : 'Supprimer la sélection';
}

const base = v => v.split('+')[0];
function cmp(a, b) { const x = a.split('.').map(Number), y = b.split('.').map(Number);
  for (let k = 0; k < 3; k++) { if ((x[k]||0) !== (y[k]||0)) return (x[k]||0) - (y[k]||0); } return 0; }

const TITLES = {update: 'Mise à jour', backup: 'Sauvegarde de la base', rollback: 'Retour arrière', cleanup: 'Ménage'};

function renderState(s) {
  $('job-title').textContent = s.job ? TITLES[s.job] : 'Opérations';
  $('steps').innerHTML = '';
  for (const st of s.steps) { const li = document.createElement('li'); li.className = st.state; li.textContent = st.label; $('steps').appendChild(li); }
  const pr = s.progress;
  $('progress').classList.toggle('hidden', !(pr && s.status === 'running'));
  if (pr) {
    const pct = pr.total ? Math.round(pr.done / pr.total * 100) : 0;
    $('bar').style.width = pct + '%';
    $('progress-label').textContent = pr.label + ' : ' + (pr.bytes ? pct + ' %' : pr.done + ' / ' + pr.total);
  }
  const log = $('log');
  if (s.log.length) {
    log.innerHTML = '';
    for (const [t, lvl, msg] of s.log) { const d = document.createElement('div'); d.className = lvl; d.textContent = t + '  ' + msg; log.appendChild(d); }
    log.scrollTop = log.scrollHeight;
  }
  $('manual').classList.toggle('hidden', s.status !== 'manual');
  $('job-error').classList.toggle('hidden', s.status !== 'error');
  $('job-error').textContent = s.error ? 'Erreur : ' + s.error : '';
  $('done').classList.toggle('hidden', s.status !== 'done');
  if (s.status === 'done' && s.log.length) $('done').textContent = s.log[s.log.length - 1][2];
  $('btn-retry').classList.toggle('hidden', s.status !== 'error');
  $('btn-reset').classList.toggle('hidden', s.status !== 'error');
  $('btn-rollback').classList.toggle('hidden', !s.can_rollback && s.status !== 'manual');
  $('btn-cleanup').classList.toggle('hidden', !(s.leftovers.length && s.status !== 'running' && s.status !== 'manual'));
  $('btn-cleanup').textContent = 'Supprimer les anciennes versions (' + s.leftovers.length + ')';
  const locked = s.status === 'running' || s.status === 'manual';
  $('btn-update').disabled = locked || !$('tag').value;
  $('btn-backup').disabled = locked;
}

async function loop(first) {
  busy = true;
  // nouvelle opération : on efface le résultat de la précédente
  for (const id of ['done', 'job-error', 'manual', 'btn-retry', 'btn-reset', 'btn-rollback', 'btn-cleanup']) $(id).classList.add('hidden');
  $('btn-update').disabled = $('btn-backup').disabled = true;
  $('log').innerHTML = '<span class="muted">Démarrage…</span>';
  try {
    let r = await first;
    renderState(r.state);
    while (r.state.status === 'running') { r = await api('step'); renderState(r.state); }
    showError('');
  } catch (e) { showError(e.message); $('btn-retry').classList.remove('hidden'); }
  busy = false;
  refresh();
}

async function refresh(force) {
  try { renderOverview(await api('overview', force ? {refresh: 1} : {})); } catch (e) { showError(e.message); }
}

$('btn-update').onclick = () => {
  const tag = $('tag').value;
  if (!tag) return;
  if (!confirm('Mettre à jour LimeSurvey ' + (info.version || '') + ' vers ' + tag + ' ?\n\nLa base est sauvegardée avant toute modification ; le site est indisponible quelques instants.')) return;
  loop(api('start', {job: 'update', tag, keep_htaccess: $('keep_htaccess').checked ? 1 : 0, allow_major: $('allow_major').checked ? 1 : ''}));
};
$('btn-backup').onclick = () => loop(api('start', {job: 'backup'}));
$('btn-rollback').onclick = () => {
  if (!confirm('Revenir à la version précédente ?\n\nLes fichiers ET la base seront restaurés tels qu\'avant la mise à jour : les réponses reçues depuis seront perdues.')) return;
  loop(api('start', {job: 'rollback'}).catch(async e => { throw e; }));
};
$('btn-cleanup').onclick = () => { if (confirm('Supprimer définitivement les anciennes versions ?\n\nLe retour arrière ne sera plus possible.')) loop(api('start', {job: 'cleanup'})); };
$('btn-verify').onclick = () => loop(api('verify'));
$('btn-retry').onclick = () => loop(api('retry').catch(() => api('step')));
$('btn-bk-delete').onclick = async () => {
  const names = checkedBackups();
  if (!names.length || !confirm('Supprimer définitivement ' + names.length + ' sauvegarde(s) ?')) return;
  try { const r = await api('delete_backups', {names: names.join('\n')}); renderBackups(r.backups); showError(''); }
  catch (e) { showError(e.message); }
};
$('btn-bk-prune').onclick = async () => {
  const keep = $('bk-keep').value;
  if (!confirm('Supprimer toutes les sauvegardes sauf les ' + keep + ' plus récentes ?\n\nLa sauvegarde utilisée pour le retour arrière est toujours conservée.')) return;
  try { const r = await api('prune_backups', {keep}); renderBackups(r.backups); showError(''); }
  catch (e) { showError(e.message); }
};
$('btn-reset').onclick = async () => { try { renderState((await api('reset')).state); } catch (e) { showError(e.message); } refresh(); };

(async () => {
  await refresh();
  const s = (await api('status')).state;
  if (s.status === 'running') loop(Promise.resolve({state: s}));
})();
JS;
}
