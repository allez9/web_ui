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
// Functiile publice (Wikidata) se recunosc dupa intrebarea in romana,
// nu dupa interogarea (eventual in engleza) scrisa de model.
$intrebare = trim($args[3] ?? '') !== '' ? $args[3] : $query;

if (trim($query) === '') {
    echo json_encode(['results' => [], 'query' => ''], JSON_UNESCAPED_UNICODE), "\n";
    exit(0);
}

// --------------------------------------------------- căutare

$rezultate = [];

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

// căutarea generală, pentru orice altceva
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
