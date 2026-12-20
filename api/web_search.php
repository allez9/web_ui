#!/usr/bin/env php
<?php
/**
 * web_search.php — înlocuitor pentru api/ddg_search.py
 *
 * ACELAȘI contract, ca să nu schimbi nimic în front-end:
 *   apel:    php web_search.php "interogare" 5
 *   ieșire:  {"results":[{"title":"...","snippet":"...","url":"..."}],"query":"..."}
 *
 * Ce e diferit pe dedesubt:
 *   - caută prin Firefox real (geckodriver), nu prin biblioteca ddgs.
 *     ddgs folosește mecanismul cu token vqd, care e cel mai repede blocat —
 *     de acolo veneau rezultatele goale sau inconsistente.
 *   - "snippet" nu mai e fragmentul de 300 de caractere de la DuckDuckGo, ci
 *     text curățat din pagina reală. Mult mai util pentru model.
 *   - paginile care refuză cURL sunt citite tot cu Firefox.
 *
 * Instalare:
 *   cp web_search.php /var/www/html/web-ui/api/
 *   chmod +x /var/www/html/web-ui/api/web_search.php
 *
 * Apoi, oriunde era chemat ddg_search.py, schimbi o linie:
 *   vechi:  python3 .../api/ddg_search.py "$q" 5
 *   nou:    php     .../api/web_search.php "$q" 5
 *
 * Test:
 *   php web_search.php "cine a castigat Liga Campionilor in 2026" 3 | jq
 */

declare(strict_types=1);

// --------------------------------------------------- unde stau modulele

$candidati = [
    __DIR__ . '/../GECKO_search/cauta.php',   // structura ta
    __DIR__ . '/GECKO_search/cauta.php',
    __DIR__ . '/cauta.php',
];
$modul = null;
foreach ($candidati as $c) {
    if (is_file($c)) { $modul = $c; break; }
}
if ($modul === null) {
    fwrite(STDERR, "web_search.php: nu găsesc cauta.php. Căutat în:\n  "
                 . implode("\n  ", $candidati) . "\n");
    echo json_encode(['results' => [], 'query' => '',
                      'eroare' => 'cauta.php lipsește'], JSON_UNESCAPED_UNICODE), "\n";
    exit(1);
}

$GLOBALS['DEBUG'] = in_array('--debug', $argv, true);
require_once $modul;

// --------------------------------------------------- intrare

// Argumente pozitionale (fara --debug):
//   1 interogarea (scrisa de model, poate fi in engleza)
//   2 numar rezultate
//   3 regiunea DuckDuckGo: 'ro-ro' sau 'wt-wt'  (optional)
//   4 intrebarea originala, in romana           (optional)
$args  = array_values(array_filter(array_slice($argv, 1), fn($a) => $a !== '--debug'));
$query = $args[0] ?? '';
$n     = isset($args[1]) ? max(1, min(10, (int)$args[1])) : 5;
$GLOBALS['DDG_REGIUNE'] = in_array($args[2] ?? '', ['ro-ro', 'wt-wt'], true) ? $args[2] : 'ro-ro';
$interogare_gata = isset($args[2]);          // vine de la model: nu o mai "curatam"
// Data, vremea si functiile publice se recunosc dupa intrebarea in romana,
// nu dupa interogarea (eventual in engleza) scrisa de model.
$intrebare = trim($args[3] ?? '') !== '' ? $args[3] : $query;

if (trim($query) === '') {
    echo json_encode(['results' => [], 'query' => ''], JSON_UNESCAPED_UNICODE), "\n";
    exit(0);
}

// --------------------------------------------------- data si ora: ceasul local
// Internetul e o sursa PROASTA pentru "ce zi e azi": paginile sunt cachetate,
// serverele sunt in alte fusuri, iar un rezultat vechi de o zi contrazice
// explicit realitatea. Pi-ul are ceas — il folosim pe el, si nu mai cautam.

const ZILE_RO = ['duminica'=>'duminică','monday'=>'luni','tuesday'=>'marți',
    'wednesday'=>'miercuri','thursday'=>'joi','friday'=>'vineri',
    'saturday'=>'sâmbătă','sunday'=>'duminică'];

const LUNI_RO = ['january'=>'ianuarie','february'=>'februarie','march'=>'martie',
    'april'=>'aprilie','may'=>'mai','june'=>'iunie','july'=>'iulie',
    'august'=>'august','september'=>'septembrie','october'=>'octombrie',
    'november'=>'noiembrie','december'=>'decembrie'];

const CUVINTE_DATA = ['ce zi','ce data','ce dată','in ce zi','în ce zi','data de azi',
    'data curenta','data curentă','ce an','in ce an','în ce an','ce luna','ce lună',
    'cat e ceasul','cât e ceasul','ce ora','ce oră','cate ore','azi e','astazi e',
    'astăzi e','ziua de azi','today','what day','what date'];

function e_intrebare_de_data(string $q): bool {
    $jos = diacritice_jos($q);
    foreach (CUVINTE_DATA as $c) {
        if (str_contains($jos, diacritice_jos($c))) return true;
    }
    return false;
}

function data_locala(): array {
    // Explicit, ca sa nu depindem de php.ini: daca fusul nu e setat, PHP ia UTC
    // si ora ar fi greşita cu 2-3 ore.
    date_default_timezone_set('Europe/Bucharest');

    $zi   = ZILE_RO[strtolower(date('l'))] ?? date('l');
    $luna = LUNI_RO[strtolower(date('F'))] ?? date('F');
    $text = sprintf('Astăzi este %s, %d %s %s. Ora locală: %s (fus %s).',
        $zi, (int)date('j'), $luna, date('Y'), date('H:i'), date('T'));

    return [
        'title'   => 'FAPT STRUCTURAT - data si ora de pe acest calculator',
        'snippet' => $text . ' Sursa este ceasul sistemului, nu o pagina web. '
                   . 'Daca vreun rezultat de pe internet spune alta data, '
                   . 'acela e cachetat sau din alt fus — aceasta linie are dreptate. '
                   . 'Format ISO: ' . date('Y-m-d') . '.',
        'url'     => 'local://ceas-sistem',
    ];
}

// --------------------------------------------------- scurtătura pentru vreme
// Păstrată din ddg_search.py: pentru întrebări de meteo, un fetch direct pe
// vremea.net e mai rapid decât o căutare. Funcționează pentru orașele care
// sunt și capitale de județ (Sibiu, Cluj, Brașov...). Pentru restul, cade
// în căutarea normală de mai jos.

const CUVINTE_VREME = ['vreme','vremea','meteo','temperatura','ploua','plouă',
                       'ninge','forecast','weather','grade','celsius','prognoza','prognoză'];

const ORASE = ['sibiu','cluj','bucuresti','timisoara','iasi','brasov','oradea',
               'constanta','galati','craiova','pitesti','bacau','arad','deva',
               'suceava','ploiesti','targoviste','slatina','focsani','buzau'];

function extrage_oras(string $q): ?string {
    $jos = diacritice_jos($q);
    foreach (ORASE as $o) {
        if (str_contains($jos, $o)) return $o;
    }
    if (preg_match('/\b(?:la|in|din|pentru)\s+([a-z-]{3,20})/u', $jos, $m)) {
        return $m[1];
    }
    return null;
}

function vremea_directa(string $oras): ?array {
    $slug = ucfirst($oras);
    $url = "https://www.vremea.net/Vremea-in-{$slug}-judetul-{$slug}/prognoza-meteo-pe-7-zile";

    $html = ia_pagina_oricum($url);     // cURL, apoi Firefox dacă e nevoie
    if ($html === null) return null;

    $fragment = '';
    if (preg_match('/(\d{1,2})\s*°\s*C/u', $html, $m)) {
        $fragment .= "Temperatura: {$m[1]}°C. ";
    }
    if (preg_match('/<meta\s+name=["\']description["\']\s+content=["\']([^"\']{20,250})["\']/i', $html, $m)) {
        $fragment .= html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    if (trim($fragment) === '') {
        $text = html_in_text($html);
        if (mb_strlen($text) < 80) return null;
        $fragment = mb_substr($text, 0, 400);
    }
    return ['title' => "Vremea în {$slug} - vremea.net", 'snippet' => trim($fragment), 'url' => $url];
}

// --------------------------------------------------- căutare

$rezultate = [];

// Intrebare despre data/ora => raspundem din ceasul local si NU mai cautam.
// O cautare aici ar aduce doar pagini cachetate care contrazic ceasul.
if (e_intrebare_de_data($intrebare)) {
    dbg('intrebare despre data/ora — raspund din ceasul local, fara cautare');
    echo json_encode(
        ['results' => [data_locala()], 'query' => $query],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    ), "\n";
    exit(0);
}

$jos = diacritice_jos($intrebare . ' ' . $query);
$e_vreme = false;
foreach (CUVINTE_VREME as $c) {
    if (str_contains($jos, diacritice_jos($c))) { $e_vreme = true; break; }
}

if ($e_vreme) {
    $oras = extrage_oras($intrebare) ?? extrage_oras($query);
    if ($oras !== null) {
        dbg("vreme detectata, oras=\"{$oras}\"");
        $v = vremea_directa($oras);
        if ($v !== null) $rezultate[] = $v;
    }
}

// FAPT STRUCTURAT pentru funcții publice (primar, președinte, premier...).
// Pagini web despre funcții publice sunt nesigure: liste istorice, articole
// vechi, pagini enciclopedice fără numele curent. De aceea chat.php adaugă
// " actual" la interogare — un simptom al problemei. Wikidata o rezolvă la
// sursă: fapt structurat, cu data de început a mandatului.
// Se pune PRIMUL în listă, ca modelul să-l vadă înaintea prozei.
$fn = detecteaza_functie($intrebare) ?? detecteaza_functie($query);
if ($fn !== null) {
    dbg("functie publica detectata: prop={$fn['prop']} loc=\"{$fn['loc']}\"");
    $titlu = wiki_gaseste_titlu($fn['loc'], 5);
    if ($titlu !== null) {
        $qid = wiki_qid($titlu);
        if ($qid !== null) {
            $r = wikidata_functie($qid, $fn['prop']);
            if ($r !== null) {
                $cand = $r['curent']
                    ? 'in functie in prezent' . ($r['start'] ? ", din {$r['start']}" : '')
                    : 'ATENTIE: mandat incheiat' . ($r['final'] ? " in {$r['final']}" : '');
                array_unshift($rezultate, [
                    'title'   => "FAPT STRUCTURAT - {$fn['functie']} {$titlu}",
                    'snippet' => "{$r['nume']} ({$cand}). "
                               . "Daca celelalte rezultate contrazic aceasta linie, "
                               . "aceasta linie are dreptate - vine din date structurate, "
                               . "nu din text de pagina.",
                    'url'     => $r['url'],
                ]);
            }
        }
    }
}

// căutarea generală, pentru orice altceva (și ca completare la vreme)
if (count($rezultate) < $n) {
    $q = $interogare_gata ? trim($query) : extrage_cuvinte_cheie($query);
    dbg("caut: \"{$q}\"");

    $hituri = FOLOSESTE_SEARXNG ? searxng($q, $n + 2) : [];
    if (!$hituri) $hituri = caut_cu_browser($q, $n + 2);

    foreach ($hituri as $h) {
        if (count($rezultate) >= $n) break;

        // snippet din textul real al paginii, nu din fragmentul motorului
        $snippet = '';
        $html = ia_pagina_oricum($h['url']);
        if ($html !== null) {
            $text = html_in_text($html);
            if (mb_strlen($text) >= 120) $snippet = mb_substr($text, 0, 700);
        }
        if ($snippet === '') $snippet = (string)($h['snippet'] ?? '');
        if (trim($snippet) === '') continue;

        $rezultate[] = [
            'title'   => $h['titlu'],
            'snippet' => $snippet,
            'url'     => $h['url'],
        ];
    }
    inchide_browser_partajat();
}

echo json_encode(
    ['results' => array_slice($rezultate, 0, $n), 'query' => $query],
    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
), "\n";
