<?php
/**
 * browser.php — Firefox real, condus din PHP prin geckodriver (W3C WebDriver)
 *
 * De ce există: cURL simplu e blocat de anti-bot (amprentă TLS + provocări
 * JavaScript). Un Firefox adevărat are amprenta corectă prin definiție și
 * execută JS. Nu mințim pe un strat și spunem adevărul pe celelalte.
 *
 * geckodriver e un simplu server HTTP care vorbește protocolul W3C WebDriver,
 * deci nu avem nevoie de Selenium — doar cURL.
 *
 * CERINȚE pe Pi:
 *   - firefox instalat (ai deja, îl folosești prin VNC)
 *   - geckodriver pornit și ascultând pe 127.0.0.1:4444
 *
 * Pornire geckodriver ca serviciu (recomandat — vezi geckodriver.service):
 *   systemctl start geckodriver
 * Sau manual, pentru test:
 *   /my/geckodriver/geckodriver --host 127.0.0.1 --port 4444 &
 *
 * Folosire:
 *   require_once 'browser.php';
 *   $b = new Browser();
 *   $html = $b->ia_pagina('https://exemplu.ro');   // deschide, citește, închide
 *
 *   // sau sesiune refolosită pentru mai multe pagini (mai rapid):
 *   $b->porneste();
 *   $b->navigheaza('https://a.ro');  $a = $b->sursa();
 *   $b->navigheaza('https://b.ro');  $c = $b->sursa();
 *   $b->opreste();
 */

const GECKO_URL       = 'http://127.0.0.1:4444';
const FIREFOX_BIN     = '';     // gol = geckodriver găsește singur firefox
const BROWSER_TIMEOUT = 45;     // secunde pentru un apel WebDriver
const PAGELOAD_MS     = 25000;  // cât aștept încărcarea unei pagini
const BLOCHEAZA_POZE  = true;   // economisește RAM și timp pe Pi.
                                // Pune false dacă un site anti-bot te refuză:
                                // un browser care nu încarcă imagini e mai
                                // ușor de remarcat.

if (!function_exists('dbg')) {
    function dbg(string $m): void {
        if (!empty($GLOBALS['DEBUG'])) fwrite(STDERR, "[debug] {$m}\n");
    }
}

class BrowserEroare extends RuntimeException {}

class Browser
{
    private ?string $sesiune = null;
    private string $url;
    private bool $headless;

    public function __construct(string $url = GECKO_URL, bool $headless = true) {
        $this->url = rtrim($url, '/');
        $this->headless = $headless;
    }

    public function __destruct() {
        // dacă uităm să închidem, nu lăsăm un Firefox agățat în RAM
        if ($this->sesiune !== null) {
            try { $this->opreste(); } catch (\Throwable $e) { /* nimic */ }
        }
    }

    // ------------------------------------------------------------ transport

    /**
     * @return array{cod:int, corp:mixed, eroare:string}
     */
    private function apel(string $metoda, string $cale, ?array $date = null): array {
        $ch = curl_init($this->url . $cale);
        $opt = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => BROWSER_TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_CUSTOMREQUEST  => $metoda,
            // geckodriver verifică headerul Origin la POST; nu trimitem niciunul
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json; charset=utf-8',
                'Accept: application/json',
            ],
        ];
        if ($date !== null) {
            $opt[CURLOPT_POSTFIELDS] = json_encode($date, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        curl_setopt_array($ch, $opt);

        $corp = curl_exec($ch);
        $cod  = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);

        $decodat = ($corp === false) ? null : json_decode((string)$corp, true);
        dbg("webdriver {$metoda} {$cale} -> cod={$cod}" . ($err ? " eroare={$err}" : ''));

        return ['cod' => $cod, 'corp' => $decodat, 'eroare' => $err];
    }

    /** Scoate mesajul de eroare din răspunsul WebDriver. */
    private static function mesaj_eroare(array $r): string {
        $v = $r['corp']['value'] ?? null;
        if (is_array($v)) {
            $e = $v['error']   ?? '';
            $m = $v['message'] ?? '';
            if ($e !== '' || $m !== '') return trim("{$e}: {$m}", ': ');
        }
        if ($r['eroare'] !== '') return $r['eroare'];
        return "cod HTTP {$r['cod']}";
    }

    // ------------------------------------------------------------ ciclu de viață

    public function ruleaza_geckodriver(): bool {
        $r = $this->apel('GET', '/status');
        return $r['cod'] === 200;
    }

    public function porneste(): void {
        if ($this->sesiune !== null) return;

        $args = [];
        if ($this->headless) $args[] = '-headless';

        $prefs = [
            'dom.ipc.processCount'        => 1,      // un singur proces: RAM
            'browser.cache.disk.enable'   => false,
            'media.autoplay.default'      => 5,      // fără autoplay
            'media.peerconnection.enabled'=> false,
            'app.update.auto'             => false,
            'datareporting.healthreport.uploadEnabled' => false,
            // javascript.enabled rămâne TRUE — JS-ul e exact motivul
            // pentru care folosim browser și nu cURL
        ];
        if (BLOCHEAZA_POZE) $prefs['permissions.default.image'] = 2;

        $opt = ['args' => $args, 'prefs' => $prefs];
        if (FIREFOX_BIN !== '') $opt['binary'] = FIREFOX_BIN;

        $r = $this->apel('POST', '/session', [
            'capabilities' => [
                'alwaysMatch' => [
                    'browserName'        => 'firefox',
                    'acceptInsecureCerts'=> true,
                    'pageLoadStrategy'   => 'normal',
                    'timeouts'           => [
                        'pageLoad'  => PAGELOAD_MS,
                        'script'    => 10000,
                        'implicit'  => 0,
                    ],
                    'moz:firefoxOptions' => $opt,
                ],
            ],
        ]);

        if ($r['cod'] !== 200) {
            throw new BrowserEroare('nu pot porni sesiunea Firefox: ' . self::mesaj_eroare($r));
        }

        // W3C: sessionId e în value.sessionId. Unele versiuni îl pun și la rădăcină.
        $id = $r['corp']['value']['sessionId'] ?? $r['corp']['sessionId'] ?? null;
        if (!is_string($id) || $id === '') {
            throw new BrowserEroare('geckodriver a răspuns 200 dar fără sessionId');
        }
        $this->sesiune = $id;
        dbg("sesiune Firefox pornită: {$id}");
    }

    public function opreste(): void {
        if ($this->sesiune === null) return;
        $id = $this->sesiune;
        $this->sesiune = null;              // întâi, ca __destruct să nu reintre
        $this->apel('DELETE', '/session/' . rawurlencode($id));
        dbg("sesiune închisă: {$id}");
    }

    // ------------------------------------------------------------ acțiuni

    private function cere_sesiune(): string {
        if ($this->sesiune === null) throw new BrowserEroare('sesiune neporni­tă');
        return rawurlencode($this->sesiune);
    }

    public function navigheaza(string $url): void {
        $r = $this->apel('POST', '/session/' . $this->cere_sesiune() . '/url', ['url' => $url]);
        if ($r['cod'] !== 200) {
            throw new BrowserEroare("navigare eșuată la {$url}: " . self::mesaj_eroare($r));
        }
    }

    /** HTML-ul randat, DUPĂ execuția JavaScript. */
    public function sursa(): string {
        $r = $this->apel('GET', '/session/' . $this->cere_sesiune() . '/source');
        if ($r['cod'] !== 200) {
            throw new BrowserEroare('nu pot citi sursa: ' . self::mesaj_eroare($r));
        }
        return (string)($r['corp']['value'] ?? '');
    }

    public function titlu(): string {
        $r = $this->apel('GET', '/session/' . $this->cere_sesiune() . '/title');
        return (string)($r['corp']['value'] ?? '');
    }

    public function url_curent(): string {
        $r = $this->apel('GET', '/session/' . $this->cere_sesiune() . '/url');
        return (string)($r['corp']['value'] ?? '');
    }

    /** Rulează JavaScript în pagină și întoarce rezultatul. */
    public function executa(string $script, array $argumente = []) {
        $r = $this->apel('POST', '/session/' . $this->cere_sesiune() . '/execute/sync', [
            'script' => $script,
            'args'   => $argumente,
        ]);
        if ($r['cod'] !== 200) {
            throw new BrowserEroare('script eșuat: ' . self::mesaj_eroare($r));
        }
        return $r['corp']['value'] ?? null;
    }

    /**
     * Așteaptă până când un selector CSS apare în pagină.
     * Necesar fiindcă unele pagini se completează din JS după încărcare.
     */
    public function asteapta(string $selector, int $secunde = 10): bool {
        $limita = microtime(true) + $secunde;
        $script = 'return document.querySelector(arguments[0]) !== null;';
        while (microtime(true) < $limita) {
            try {
                if ($this->executa($script, [$selector]) === true) return true;
            } catch (BrowserEroare $e) {
                return false;
            }
            usleep(400000);
        }
        dbg("asteapta('{$selector}') a expirat după {$secunde}s");
        return false;
    }

    // ------------------------------------------------------------ comode

    /** Deschide o pagină, întoarce HTML-ul randat, închide sesiunea. */
    public function ia_pagina(string $url, ?string $asteapta_selector = null): ?string {
        try {
            $this->porneste();
            $this->navigheaza($url);
            if ($asteapta_selector !== null) $this->asteapta($asteapta_selector, 10);
            return $this->sursa();
        } catch (BrowserEroare $e) {
            dbg('browser: ' . $e->getMessage());
            return null;
        } finally {
            $this->opreste();
        }
    }
}

// ---------------------------------------------------------------- mod terminal

if (PHP_SAPI === 'cli' && e_scriptul_rulat(__FILE__)) {
    $GLOBALS['DEBUG'] = in_array('--debug', $argv, true);
    $url = $argv[1] ?? null;

    $b = new Browser();
    if (!$b->ruleaza_geckodriver()) {
        fwrite(STDERR, "geckodriver NU răspunde pe " . GECKO_URL . "\n");
        fwrite(STDERR, "Pornește-l:  systemctl start geckodriver\n");
        fwrite(STDERR, "Sau manual:  /my/geckodriver/geckodriver --host 127.0.0.1 --port 4444 &\n");
        exit(1);
    }
    fwrite(STDERR, "geckodriver: răspunde\n");

    if ($url === null) {
        fwrite(STDERR, "Folosire: php browser.php <url> [--debug]\n");
        exit(0);
    }

    $t0 = microtime(true);
    $html = $b->ia_pagina($url);
    $durata = round(microtime(true) - $t0, 2);

    if ($html === null) {
        fwrite(STDERR, "eșec la {$url}\n");
        exit(1);
    }
    fwrite(STDERR, "OK: " . strlen($html) . " octeți în {$durata}s\n");
    echo $html;
}
