<?php

/*
 * Signs people from the panel into phpMyAdmin. It lies next to phpMyAdmin's own index.php. The README has the steps.
 *
 * The browser brings a ticket that works once and for 45 seconds, in the body of a form. This script swaps it for the
 * sign-in, straight from server to server, and keeps that in phpMyAdmin's session. No password passes through the browser.
 */
declare(strict_types=1);

// The address of the panel, as people open it.
const PANEL = 'https://panel.example.com';
// The same long random text as in the settings of the extension, at least 32 characters.
const KEY = '';
// How this machine reaches the panel, when that is another address than above, such as 'http://10.0.0.5'. Otherwise ''.
const PANEL_INSIDE = '';
// When phpMyAdmin reaches a host under another name than the panel does: ['127.0.0.1' => 'db.internal'].
const HOSTS = [];
// The number of the server in config.inc.php that has auth_type "signon".
const SERVER = 1;
// The same name as SignonSession in config.inc.php.
const SESSION = 'ByteprintSignon';

const WORDS = [
    'en' => ['Open phpMyAdmin from the panel, with the button on the page of your databases.', 'This did not work. Go back to the panel and press the button again.'],
    'ar' => ['افتح phpMyAdmin من اللوحة بواسطة الزر في صفحة قواعد بياناتك.', 'لم ينجح هذا. عُد إلى اللوحة واضغط الزر مجددًا.'],
    'de' => ['phpMyAdmin vom Panel aus öffnen, mit dem Knopf auf der Seite der Datenbanken.', 'Das hat nicht geklappt. Zurück zum Panel gehen und den Knopf noch einmal drücken.'],
    'fr' => ['Ouvrez phpMyAdmin depuis le panel, avec le bouton de la page de vos bases de données.', 'Cela n’a pas fonctionné. Retournez au panel et appuyez de nouveau sur le bouton.'],
    'es' => ['Abre phpMyAdmin desde el panel, con el botón de la página de tus bases de datos.', 'No ha funcionado. Vuelve al panel y pulsa el botón otra vez.'],
    'ru' => ['Откройте phpMyAdmin из панели кнопкой на странице баз данных.', 'Не получилось. Вернитесь в панель и нажмите кнопку ещё раз.'],
    'zh' => ['请在面板的数据库页面上点击按钮打开 phpMyAdmin。', '操作未成功。请返回面板并再次点击按钮。'],
];

/** Ends with a sentence. What went wrong in detail goes to PHP's log of errors, never the ticket or a password. */
function stop(int $status, int $which, string $log = ''): never
{
    if ($log !== '') {
        error_log("byteprint-signon: $log");
    }
    $language = strtolower(substr((string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''), 0, 2));
    $language = isset(WORDS[$language]) ? $language : 'en';
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    $side = $language === 'ar' ? 'rtl' : 'ltr';
    echo "<!doctype html><html lang=\"$language\" dir=\"$side\"><meta charset=\"utf-8\"><meta name=\"viewport\" content=\"width=device-width\"><meta name=\"color-scheme\" content=\"light dark\"><title>phpMyAdmin</title><body style=\"font:16px/1.5 system-ui;max-width:36em;margin:15vh auto;padding:0 20px\"><p>", WORDS[$language][$which], '</p></body></html>';
    exit;
}

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'");

if (strlen(KEY) < 32) {
    stop(503, 1, 'KEY is not set or shorter than 32 characters.');
}
$secure = ($_SERVER['HTTPS'] ?? 'off') !== 'off' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
session_name(SESSION);
session_set_cookie_params(['lifetime' => 0, 'path' => rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/').'/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    // phpMyAdmin sends people here when they sign out, and our session is the one with the password in it.
    if (isset($_COOKIE[SESSION])) {
        session_start();
        $_SESSION = [];
        session_destroy();
        $cookie = session_get_cookie_params();
        unset($cookie['lifetime']);
        setcookie(SESSION, '', ['expires' => 1] + $cookie);
    }
    stop(200, 0);
}
// Only the panel may send somebody here, so that nobody is signed into a stranger's database by another page.
$from = parse_url(PANEL);
$origin = strtolower(($from['scheme'] ?? '').'://'.($from['host'] ?? '').(isset($from['port']) ? ":{$from['port']}" : ''));
if (strtolower((string) ($_SERVER['HTTP_ORIGIN'] ?? '')) !== $origin) {
    stop(403, 1, 'The request did not come from '.PANEL.'.');
}
$ticket = $_POST['ticket'] ?? null;
if (! is_string($ticket) || ! preg_match('/^[A-Za-z0-9]{20,100}$/', $ticket)) {
    stop(400, 1);
}

$ask = curl_init(rtrim(PANEL_INSIDE ?: PANEL, '/').'/extensions/databases-plus/signon');
curl_setopt_array($ask, [
    CURLOPT_HTTPHEADER => ['Authorization: Bearer '.KEY, "X-Ticket: $ticket", 'Accept: application/json', ...(PANEL_INSIDE === '' ? [] : ['Host: '.$from['host'].(isset($from['port']) ? ":{$from['port']}" : '')])],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_CONNECTTIMEOUT => 5,
    CURLOPT_TIMEOUT => 10,
    CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
]);
$answer = curl_exec($ask);
$status = curl_getinfo($ask, CURLINFO_RESPONSE_CODE);
$about = is_string($answer) ? json_decode($answer, true) : null;
if ($status !== 200 || ! is_array($about) || ! isset($about['host'], $about['port'], $about['user'], $about['password'], $about['database'])) {
    stop(403, 1, $answer === false ? 'The panel cannot be reached: '.curl_error($ask) : "The panel answered with $status.");
}

session_start();
session_regenerate_id(true);
$_SESSION = [
    'PMA_single_signon_user' => $about['user'],
    'PMA_single_signon_password' => $about['password'],
    'PMA_single_signon_host' => HOSTS[$about['host']] ?? $about['host'],
    'PMA_single_signon_port' => (string) $about['port'],
    // An underscore stands for any letter here, so it is written with a backslash.
    'PMA_single_signon_cfgupdate' => ['only_db' => addcslashes($about['database'], '_%\\')],
    'PMA_single_signon_HMAC_secret' => hash('sha1', random_bytes(32)),
];
session_write_close();
header('Location: index.php?server='.SERVER, true, 303);
