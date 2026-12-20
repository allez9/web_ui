<?php
/**
 * api-cauta.php — endpoint JSON pentru interfața web
 *
 * Îl cheamă JS-ul tău, îi dă întrebarea utilizatorului, primește contextul
 * de pe internet plus promptul gata de trimis la Ollama/llama-server.
 *
 * Instalare (în /var/www/html/web-ui/, lângă cauta.php și browser.php):
 *   cp cauta.php browser.php api-cauta.php /var/www/html/web-ui/
 *   chown www-data:www-data /var/www/html/web-ui/{cauta,browser,api-cauta}.php
 *
 * Folosire din JS:
 *   const r = await fetch('api-cauta.php?q=' + encodeURIComponent(intrebare));
 *   const d = await r.json();
 *   // d.gasit   -> true/false
 *   // d.prompt  -> textul de trimis modelului ca mesaj de system
 *   // d.surse   -> listă de URL-uri, pentru afișare sub răspuns
 *   // d.secunde -> cât a durat (util pentru indicatorul de încărcare)
 *
 * Test din terminal:
 *   curl -s 'http://127.0.0.1:8080/web-ui/api-cauta.php?q=cine+e+primarul+Sibiului' | jq
 *
 * ATENȚIE la securitate: endpointul ăsta pornește Firefox pe Pi-ul tău.
 * Dacă Apache e expus în internet, oricine îl poate chema. Vezi PERMIS_DOAR_LOCAL.
 */

declare(strict_types=1);

// Căutarea cu browser poate dura ~10s. PHP taie implicit la 30s.
set_time_limit(90);
ignore_user_abort(false);

// -------------------------------------------------------------- securitate

// true  = accept doar cereri din rețeaua locală (recomandat)
// false = accept de oriunde (doar dacă știi ce faci)
const PERMIS_DOAR_LOCAL = true;

function e_adresa_locala(string $ip): bool {
    // necunoscut sau invalid => REFUZ. (Prima variantă trata un REMOTE_ADDR
    // gol ca "local", fiindcă filter_var dă false și la IP invalid.)
    if ($ip === '') return false;
    if ($ip === '127.0.0.1' || $ip === '::1') return true;
    if (filter_var($ip, FILTER_VALIDATE_IP) === false) return false;

    // E IP valid: e local dacă filter_var îl respinge ca privat sau rezervat.
    // Acoperă 10/8, 172.16/12, 192.168/16, plus fd00::/8 la IPv6.
    return filter_var(
        $ip,
        FILTER_VALIDATE_IP,
        FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
    ) === false;
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$ip = $_SERVER['REMOTE_ADDR'] ?? '';
if (PERMIS_DOAR_LOCAL && !e_adresa_locala($ip)) {
    http_response_code(403);
    echo json_encode(['eroare' => 'permis doar din rețeaua locală', 'ip' => $ip],
                     JSON_UNESCAPED_UNICODE);
    exit;
}

// -------------------------------------------------------------- intrare

$intrebare = '';
$metoda = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($metoda === 'POST') {
    $brut = file_get_contents('php://input') ?: '';
    $j = json_decode($brut, true);
    if (is_array($j)) {
        $intrebare = (string)($j['q'] ?? $j['intrebare'] ?? $j['query'] ?? '');
    }
    if ($intrebare === '') $intrebare = (string)($_POST['q'] ?? '');
} else {
    $intrebare = (string)($_GET['q'] ?? '');
}

$intrebare = trim($intrebare);

if ($intrebare === '') {
    http_response_code(400);
    echo json_encode(['eroare' => 'lipsește parametrul q'], JSON_UNESCAPED_UNICODE);
    exit;
}
if (mb_strlen($intrebare) > 500) {
    $intrebare = mb_substr($intrebare, 0, 500);
}

// debug activabil cu &debug=1 (scrie în error_log, nu în răspuns)
$GLOBALS['DEBUG'] = isset($_GET['debug']) || isset($_POST['debug']);

// -------------------------------------------------------------- căutare

require_once __DIR__ . '/cauta.php';

// în context web, dbg() trebuie să scrie în error_log, nu pe STDERR
if ($GLOBALS['DEBUG']) {
    // cauta.php a definit deja dbg(); redirectăm prin buffer de erori
    ini_set('log_errors', '1');
}

$t0 = microtime(true);
try {
    $ctx = cautare_context($intrebare);
    $prompt = construieste_prompt($intrebare, $ctx);
    $cod = 200;
    $raspuns = [
        'gasit'     => $ctx['gasit'],
        'intrebare' => $intrebare,
        'query'     => $ctx['query'],
        'context'   => $ctx['context'],
        'prompt'    => $prompt,
        'surse'     => $ctx['surse'],
        'caractere' => mb_strlen($ctx['context']),
    ];
} catch (\Throwable $e) {
    error_log('api-cauta.php: ' . $e->getMessage());
    $cod = 500;
    $raspuns = [
        'gasit'  => false,
        'eroare' => 'căutarea a eșuat',
        // mesajul exact doar în log, nu îl expunem în răspuns
        'prompt' => "Nu am putut căuta pe internet acum.\n"
                  . "Spune utilizatorului că nu ai putut verifica și NU inventa.\n\n"
                  . "Întrebarea utilizatorului: {$intrebare}",
        'surse'  => [],
    ];
}

$raspuns['secunde'] = round(microtime(true) - $t0, 2);

http_response_code($cod);
echo json_encode($raspuns, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
