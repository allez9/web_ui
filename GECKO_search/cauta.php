<?php
/**
 * cauta.php — modul de căutare web pentru asistentul local (Pi 5)
 *
 * Folosire din terminal:
 *     php cauta.php "cine este primarul Sibiului"
 *     php cauta.php "cine este primarul Sibiului" --debug
 *
 * Folosire din interfață:
 *     require_once 'cauta.php';
 *     $ctx = cautare_context($intrebarea);
 *     $prompt = construieste_prompt($intrebarea, $ctx);
 *
 * STRATEGIE (v4):
 *  - Întrebările de tip "cine este <funcția> <locului>" NU merg pe extractul
 *    Wikipedia (acolo răspunsul nu e în primele paragrafe). Merg pe Wikidata,
 *    proprietatea P6 "head of government" / P35 "head of state" — date
 *    structurate, răspuns de 20 de caractere, nu de 2500.
 *  - Celelalte întrebări merg pe extract Wikipedia, dar cu filtru de relevanță
 *    (ca să nu mai întoarcă "Miercurea Sibiului" la "primarul Sibiului").
 *  - DuckDuckGo /lite/ rămâne rezerva pentru orice nu e în Wikipedia/Wikidata.
 */

const VERSIUNE = 'v10 (2026-11-19) — desfacere infobox + eliminare banner wiki';

// -------------------------------------------- compatibilitate fără mbstring

if (!function_exists('mb_strlen')) {
    function mb_strlen($s, $enc = null) { return preg_match_all('/./us', (string)$s); }
}
if (!function_exists('mb_substr')) {
    function mb_substr($s, $start, $length = null, $enc = null) {
        $car = preg_split('//u', (string)$s, -1, PREG_SPLIT_NO_EMPTY);
        $out = ($length === null) ? array_slice($car, $start) : array_slice($car, $start, $length);
        return implode('', $out);
    }
}
if (!function_exists('mb_strtolower')) {
    function mb_strtolower($s, $enc = null) {
        return strtolower(strtr((string)$s, [
            'Ă'=>'ă','Â'=>'â','Î'=>'î','Ș'=>'ș','Ş'=>'ş','Ț'=>'ț','Ţ'=>'ţ',
        ]));
    }
}
if (!function_exists('mb_strtoupper')) {
    function mb_strtoupper($s, $enc = null) {
        return strtoupper(strtr((string)$s, [
            'ă'=>'Ă','â'=>'Â','î'=>'Î','ș'=>'Ș','ş'=>'Ş','ț'=>'Ț','ţ'=>'Ţ',
        ]));
    }
}

// ---------------------------------------------------------------- configurare

const UA            = 'Mozilla/5.0 (X11; Linux aarch64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
const UA_WIKI       = 'AsistentLocal/1.0 (proiect personal Raspberry Pi)';
const TIMEOUT       = 12;
const MAX_QUERY_LEN = 80;
const MAX_PAGINI    = 3;   // o singura sesiune Firefox => paginile in plus sunt ieftine
const MAX_CHARS_PAG = 1200;   // era 1800 — prea mult pentru un 3B pe Pi
const MAX_CHARS_WIKI= 1200;   // era 2500
const PAUZA         = 1;

// SearXNG local — pornit de instalare-searxng.sh, ascultă doar pe loopback.
// DuckDuckGo a fost scos complet: din noiembrie 2026 întoarce HTTP 202 cu
// pagină anti-bot ("anomaly") pe orice endpoint, și nu e de ocolit din PHP.
const SEARXNG_URL   = 'http://127.0.0.1:8888';
// Pune true DOAR daca instalezi SearXNG. Cat timp e false, nu se atinge.
// Browserul acopera deja acelasi rol, doar mai lent (~4s vs ~1s).
const FOLOSESTE_SEARXNG = false;

// Nivelul 3: Firefox real prin geckodriver. Lent (~4s) dar trece pe unde
// cURL ia 202 anti-bot. Se foloseste doar daca nivelurile 1-2 nu dau nimic.
const FOLOSESTE_BROWSER = true;

// Nu suprascriem daca scriptul care ne include l-a setat deja (ex: web_search.php)
if (!isset($GLOBALS['DEBUG'])) $GLOBALS['DEBUG'] = false;

if (!function_exists('dbg')) {
function dbg(string $m): void {
    if ($GLOBALS['DEBUG']) fwrite(STDERR, "[debug] {$m}\n");
}
}

const STOPWORDS = [
    'a','ai','al','ale','alt','alta','am','ar','are','as','asta','astea','acesta',
    'aceasta','acum','acolo','aia','aici','atat','atata','au','avea','avem','aveti',
    'ca','care','cat','cate','cati','catre','ce','cel','cea','cei','cele','cine',
    'cineva','cu','cum','cumva','da','dar','de','deci','deja','despre','din','doar',
    'doua','e','ei','el','ele','era','esti','este','eu','fata','fi','fie','fii',
    'fost','ii','il','imi','in','intr','intre','isi','iti','la','le','li','lor',
    'lui','ma','mai','mea','mele','mi','mie','mine','momentul','mult','multa',
    'multe','ne','ni','nici','noi','nostru','nu','o','oare','ori','pe','pentru',
    'pot','poate','poti','prea','prin','rog','sa','sau','se','si','spui','spune',
    'sunt','te','ti','tine','tot','toti','toate','tu','un','una','unde','unei',
    'unele','unui','va','vor','vrei','vreau','zi','zice','zici',
];

/**
 * Funcții publice -> proprietatea Wikidata care le ține.
 * P6  = head of government (primar, prim-ministru, guvernator)
 * P35 = head of state      (președinte, rege, monarh)
 */
const FUNCTII = [
    'primar'        => 'P6',
    'primarul'      => 'P6',
    'primaria'      => 'P6',
    'primarita'     => 'P6',
    'prim-ministru' => 'P6',
    'premier'       => 'P6',
    'premierul'     => 'P6',
    'guvernator'    => 'P6',
    'guvernatorul'  => 'P6',
    'cancelar'      => 'P6',
    'cancelarul'    => 'P6',
    'presedinte'    => 'P35',
    'presedintele'  => 'P35',
    'rege'          => 'P35',
    'regele'        => 'P35',
    'regina'        => 'P35',
    'monarh'        => 'P35',
    'monarhul'      => 'P35',
];

// --------------------------------------------------------------- utile text

function diacritice_jos(string $s): string {
    return strtr(mb_strtolower($s), [
        'ă'=>'a','â'=>'a','î'=>'i','ș'=>'s','ş'=>'s','ț'=>'t','ţ'=>'t',
    ]);
}

/** Stemmer brut pentru română — taie terminațiile de genitiv/plural. */
function stem_ro(string $cuvant): string {
    $w = diacritice_jos($cuvant);
    $sufixe = ['urilor','ilor','elor','ului','lor','lui','ile','ele','uri','ei','ul','a','e','i','u'];
    foreach ($sufixe as $s) {
        if (str_ends_with($w, $s) && strlen($w) - strlen($s) >= 4) {
            return substr($w, 0, strlen($w) - strlen($s));
        }
    }
    return $w;
}

/** Două cuvinte se potrivesc dacă stemul unuia e prefixul celuilalt. */
function stem_potrivit(string $a, string $b): bool {
    $sa = stem_ro($a);
    $sb = stem_ro($b);
    if (strlen($sa) < 4 || strlen($sb) < 4) return $sa === $sb;
    return str_starts_with($sa, $sb) || str_starts_with($sb, $sa);
}

function tokenizeaza(string $s): array {
    $curat = preg_replace('/[^\p{L}\p{N}\s-]+/u', ' ', $s);
    return preg_split('/\s+/u', trim($curat), -1, PREG_SPLIT_NO_EMPTY) ?: [];
}

/**
 * Un cuvânt e util pentru căutare? Folosit ȘI la cuvinte cheie, ȘI la
 * detectarea funcțiilor — altfel "Spune-mi" scăpa în numele locului.
 */
function e_cuvant_util(string $cuv, bool $permite_scurt_cu_majuscula = true): bool {
    $normal = diacritice_jos($cuv);
    if (in_array($normal, STOPWORDS, true)) return false;

    // forme cu cratimă: "Spune-mi" = spune + mi, ambele stopwords -> afară.
    // "Cluj-Napoca" = cluj + napoca, niciunul stopword -> rămâne.
    if (str_contains($normal, '-')) {
        $parti = array_filter(explode('-', $normal), fn($p) => $p !== '');
        if ($parti) {
            $toate_stop = true;
            foreach ($parti as $p) {
                if (!in_array($p, STOPWORDS, true)) { $toate_stop = false; break; }
            }
            if ($toate_stop) return false;
        }
    }
    if (mb_strlen($normal) < 3) {
        return $permite_scurt_cu_majuscula && preg_match('/^\p{Lu}/u', $cuv) === 1;
    }
    return true;
}

function extrage_cuvinte_cheie(string $intrebare): string {
    $pastrate = [];
    $bucati = tokenizeaza($intrebare);

    foreach ($bucati as $cuv) {
        if (!e_cuvant_util($cuv)) continue;
        $pastrate[] = $cuv;
    }
    if (count($pastrate) === 0) $pastrate = array_slice($bucati, 0, 6);

    $q = implode(' ', $pastrate);
    if (mb_strlen($q) > MAX_QUERY_LEN) {
        $q = preg_replace('/\s+\S*$/u', '', mb_substr($q, 0, MAX_QUERY_LEN));
    }
    return trim($q);
}

/**
 * Detectează întrebările "cine ocupă funcția X la Y".
 * @return array{prop:string, functie:string, loc:string}|null
 */
/** Cuvinte care însoțesc funcția dar nu fac parte din numele locului. */
const MODIFICATORI_FUNCTIE = [
    'general','generala','interimar','interimara','actual','actuala',
    'nou','noua','ales','aleasa','municipiului','orasului','comunei','judetului',
];

function detecteaza_functie(string $intrebare): ?array {
    $bucati = tokenizeaza($intrebare);
    $prop = null; $functie = ''; $rest = [];

    foreach ($bucati as $cuv) {
        $n = diacritice_jos($cuv);

        // potrivire pe stem, ca să prindem toate formele:
        // primar/primarul, presedinte/presedintele, prim-ministru/prim-ministrul
        if ($prop === null) {
            foreach (FUNCTII as $cheie => $p) {
                if (stem_potrivit($n, $cheie)) {
                    $prop = $p;
                    $functie = $cuv;
                    continue 2;
                }
            }
        }
        if (!e_cuvant_util($cuv, false)) continue;
        if (in_array($n, MODIFICATORI_FUNCTIE, true)) continue;
        $rest[] = $cuv;
    }
    if ($prop === null || count($rest) === 0) return null;

    return ['prop' => $prop, 'functie' => $functie, 'loc' => implode(' ', $rest)];
}

// --------------------------------------------------------------- HTTP

function http_get(string $url, array $headere = [], ?array &$info = null): ?string {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 4,
        CURLOPT_TIMEOUT        => TIMEOUT,
        CURLOPT_CONNECTTIMEOUT => 6,
        CURLOPT_USERAGENT      => UA,
        CURLOPT_ENCODING       => '',
        CURLOPT_HTTPHEADER     => array_merge([
            'Accept: text/html,application/xhtml+xml,application/json;q=0.9,*/*;q=0.8',
            'Accept-Language: ro-RO,ro;q=0.9,en;q=0.5',
        ], $headere),
    ]);
    $body = curl_exec($ch);
    $cod  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    $info = ['cod' => $cod, 'eroare' => $err, 'octeti' => strlen((string)$body)];
    dbg("GET {$url} -> cod={$cod} octeti={$info['octeti']}" . ($err ? " eroare={$err}" : ''));
    return ($body !== false && $cod >= 200 && $cod < 300) ? $body : null;
}

function http_post(string $url, array $campuri, ?array &$info = null): ?string {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query($campuri),
        CURLOPT_TIMEOUT        => TIMEOUT,
        CURLOPT_CONNECTTIMEOUT => 6,
        CURLOPT_USERAGENT      => UA,
        CURLOPT_ENCODING       => '',
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/x-www-form-urlencoded',
            'Accept: text/html,application/xhtml+xml',
            'Accept-Language: ro-RO,ro;q=0.9',
            'Referer: https://lite.duckduckgo.com/',
        ],
    ]);
    $body = curl_exec($ch);
    $cod  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    $info = ['cod' => $cod, 'eroare' => $err, 'octeti' => strlen((string)$body)];
    dbg("POST {$url} (" . http_build_query($campuri) . ") -> cod={$cod} octeti={$info['octeti']}" . ($err ? " eroare={$err}" : ''));
    return ($body !== false && $cod >= 200 && $cod < 300) ? $body : null;
}

function json_get(string $url): ?array {
    $raw = http_get($url, ['Api-User-Agent: ' . UA_WIKI, 'Accept: application/json']);
    if ($raw === null) return null;
    $j = json_decode($raw, true);
    return is_array($j) ? $j : null;
}

/**
 * Fraze care apar in paginile Wikipedia dar sunt pentru EDITORI, nu cititori.
 * Fara diacritice, fiindca se compara prin diacritice_jos().
 */
const GUNOI_WIKI = [
    'acest articol documenteaza un eveniment',
    'informatiile se pot schimba rapid',
    'va rugam sa nu ezitati',
    'rapoartele initiale de stiri',
    'acest articol sau aceasta sectiune',
    'adus de la https://ro.wikipedia.org',
    'modifica text',
    'de la wikipedia, enciclopedia libera',
];

/**
 * Desface textul lipit din infoboxuri: "departajareData30 mai 2026" devine
 * "departajare Data 30 mai 2026".
 *
 * ATENTIE la de ce NU filtram liniile astea: arata exact ca un meniu
 * concatenat, dar in Wikipedia ele sunt infoboxul — adica partea cu cea mai
 * mare densitate de informatie. In testul cu Liga Campionilor, linia cu
 * "Paris Saint-Germain castiga cu 4-3" era chiar una din ele. Un filtru pe
 * "pare meniu" ar fi sters raspunsul. Deci: le desfacem, nu le aruncam.
 */
function desparte_lipituri(string $t): string {
    $tipar = '/([\p{Ll}\p{N}\)\]])(\p{Lu})/u';

    // ADAPTIV: desfacem doar liniile cu MULTE lipituri (infoboxuri si meniuri).
    // Proza normala poate conține un nume camelCase — "JavaScript", "GitHub",
    // "PyTorch" — si pe acelea nu vrem sa le rupem. Un infobox are zeci de
    // tranzitii, o propozitie are una sau doua. Pragul separa cele doua cazuri.
    $nr = preg_match_all($tipar, $t);
    if ($nr < 4) return $t;

    $t = preg_replace($tipar, '$1 $2', $t);

    // NU despartim litera de cifra: ar rupe "aarch64", "llama3.2", "Pi5".
    // Castigul ar fi fost cosmetic ("Spectatori61035"), pierderea reala.

    return preg_replace('/\s{2,}/u', ' ', $t);
}

function html_in_text(string $html): string {
    $html = preg_replace('#<(script|style|noscript|svg|nav|footer|header|form)\b[^>]*>.*?</\1>#is', ' ', $html);

    // OBLIGATORIU inainte de strip_tags: strip_tags NU pune linii noi, deci pe
    // o pagina minificata tot textul ar ajunge pe o singura linie — si atunci
    // filtrele de mai jos ar pastra sau arunca pagina intreaga, in bloc.
    // Transformam marginile de bloc in linii noi, ca sa putem filtra pe bucati.
    $html = preg_replace('#<br\s*/?>#i', "\n", $html);
    $html = preg_replace('#</(p|div|li|tr|td|th|h[1-6]|section|article|blockquote|dd|dt|figcaption|caption)\s*>#i', "\n", $html);
    $html = preg_replace('#<(p|div|li|tr|h[1-6]|section|article|blockquote)\b[^>]*>#i', "\n", $html);

    $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace('/\x{00a0}/u', ' ', $text);
    $text = preg_replace('/[ \t]+/u', ' ', $text);
    $text = preg_replace('/\s*\n\s*/u', "\n", $text);

    $pastrate = [];
    foreach (explode("\n", $text) as $linie) {
        $linie = trim($linie);
        if (mb_strlen($linie) < 60) continue;

        // proza are propozitii, meniurile au titluri
        $nr_cuvinte = count(preg_split('/\s+/u', $linie, -1, PREG_SPLIT_NO_EMPTY) ?: []);
        if ($nr_cuvinte < 8) continue;

        // afara cu instructiunile pentru editorii Wikipedia
        $jos = diacritice_jos($linie);
        $e_gunoi = false;
        foreach (GUNOI_WIKI as $g) {
            if (str_contains($jos, $g)) { $e_gunoi = true; break; }
        }
        if ($e_gunoi) continue;

        $pastrate[] = desparte_lipituri($linie);
    }
    return trim(implode("\n", $pastrate));
}

// ----------------------------------------------- Wikipedia: căutare + relevanță

/**
 * Titlul e relevant doar dacă FIECARE cuvânt de conținut din el se potrivește
 * cu un cuvânt din interogare. Așa "Miercurea Sibiului" cade la "primarul
 * Sibiului" (fiindcă "Miercurea" nu apare în întrebare), dar "Sibiu" trece.
 */
function titlu_relevant(string $titlu, string $query): bool {
    $titlu_curat = preg_replace('/\s*\([^)]*\)/u', '', $titlu); // scoate "(dezambiguizare)"
    $tt = tokenizeaza($titlu_curat);
    $qq = tokenizeaza($query);
    if (!$tt) return false;

    foreach ($tt as $t) {
        $n = diacritice_jos($t);
        if (in_array($n, STOPWORDS, true)) continue;
        if (mb_strlen($n) < 4) continue;

        $gasit = false;
        foreach ($qq as $q) {
            if (stem_potrivit($t, $q)) { $gasit = true; break; }
        }
        if (!$gasit) {
            dbg("titlu respins: \"{$titlu}\" (cuvantul \"{$t}\" nu e in interogare)");
            return false;
        }
    }
    return true;
}

function wiki_search(string $q, int $limita): array {
    $j = json_get('https://ro.wikipedia.org/w/api.php?' . http_build_query([
        'action' => 'query', 'list' => 'search', 'srsearch' => $q,
        'srlimit' => $limita, 'format' => 'json', 'utf8' => 1,
    ]));
    return array_column($j['query']['search'] ?? [], 'title');
}

/** Căutare pe prefix — prinde "Sibiu" plecând de la stemul "sibi". */
function wiki_prefixsearch(string $q, int $limita): array {
    $j = json_get('https://ro.wikipedia.org/w/api.php?' . http_build_query([
        'action' => 'query', 'list' => 'prefixsearch', 'pssearch' => $q,
        'pslimit' => $limita, 'format' => 'json', 'utf8' => 1,
    ]));
    return array_column($j['query']['prefixsearch'] ?? [], 'title');
}

/**
 * Punctaj pentru titlu — mai mic e mai bun.
 * Penalizează titlurile lungi (multe cuvinte) și stemurile care se abat
 * mult de la interogare: pentru "Sibiului" preferă "Sibiu" peste "Sibiel".
 */
function punctaj_titlu(string $titlu, string $query): int {
    $tt = tokenizeaza(preg_replace('/\s*\([^)]*\)/u', '', $titlu));
    $qq = tokenizeaza($query);
    $utile = 0; $abatere = 0;

    foreach ($tt as $t) {
        $n = diacritice_jos($t);
        if (in_array($n, STOPWORDS, true) || mb_strlen($n) < 4) continue;
        $utile++;
        $st = stem_ro($t);
        $cea_mai_buna = 99;
        foreach ($qq as $q) {
            if (!stem_potrivit($t, $q)) continue;
            $cea_mai_buna = min($cea_mai_buna, abs(strlen($st) - strlen(stem_ro($q))));
        }
        $abatere += ($cea_mai_buna === 99) ? 50 : $cea_mai_buna;
    }
    return $utile * 100 + $abatere;
}

/**
 * Caută în Wikipedia RO și întoarce cel mai potrivit titlu relevant.
 * Încearcă mai mulți candidați, fiindcă genitivul românesc ("Sibiului")
 * nu e legat automat de articol ("Sibiu") de motorul Wikipedia.
 */
function wiki_gaseste_titlu(string $q, int $limita = 5): ?string {
    $candidati = wiki_search($q, $limita);
    dbg('wiki search("' . $q . '"): ' . (implode(' | ', $candidati) ?: '(nimic)'));

    // al doilea val: prefix pe stemuri — "Sibiului" -> "Sibi"
    $stemuri = [];
    foreach (tokenizeaza($q) as $t) {
        if (!e_cuvant_util($t, false)) continue;
        $s = stem_ro($t);
        if (strlen($s) >= 4) $stemuri[] = $s;
    }
    if ($stemuri) {
        $prefix = implode(' ', $stemuri);
        $pf = wiki_prefixsearch($prefix, $limita);
        dbg('wiki prefixsearch("' . $prefix . '"): ' . (implode(' | ', $pf) ?: '(nimic)'));
        $candidati = array_merge($candidati, $pf);
    }
    $candidati = array_values(array_unique($candidati));
    if (!$candidati) return null;

    $acceptate = [];
    foreach ($candidati as $t) {
        if (titlu_relevant($t, $q)) $acceptate[$t] = punctaj_titlu($t, $q);
    }
    if (!$acceptate) { dbg('niciun titlu nu a trecut filtrul de relevanta'); return null; }

    asort($acceptate);
    foreach ($acceptate as $t => $p) dbg("  candidat acceptat: \"{$t}\" punctaj={$p}");
    $ales = array_key_first($acceptate);
    dbg("titlu ales: \"{$ales}\"");
    return $ales;
}

function wiki_extract(string $titlu): ?string {
    $j = json_get('https://ro.wikipedia.org/w/api.php?' . http_build_query([
        'action' => 'query', 'prop' => 'extracts', 'explaintext' => 1,
        'exsectionformat' => 'plain', 'titles' => $titlu,
        'format' => 'json', 'utf8' => 1,
    ]));
    foreach (($j['query']['pages'] ?? []) as $p) {
        $t = trim($p['extract'] ?? '');
        if ($t !== '') return mb_substr($t, 0, MAX_CHARS_WIKI);
    }
    return null;
}

function wiki_url(string $titlu): string {
    return 'https://ro.wikipedia.org/wiki/' . rawurlencode(str_replace(' ', '_', $titlu));
}

/** Q-id-ul Wikidata al unui articol Wikipedia. */
function wiki_qid(string $titlu): ?string {
    $j = json_get('https://ro.wikipedia.org/w/api.php?' . http_build_query([
        'action' => 'query', 'prop' => 'pageprops', 'ppprop' => 'wikibase_item',
        'titles' => $titlu, 'format' => 'json', 'utf8' => 1,
    ]));
    foreach (($j['query']['pages'] ?? []) as $p) {
        $q = $p['pageprops']['wikibase_item'] ?? null;
        if ($q) { dbg("qid pentru \"{$titlu}\": {$q}"); return $q; }
    }
    return null;
}

// ----------------------------------------------------- Wikidata: funcții publice

function wikidata_etichete(array $qids): array {
    if (!$qids) return [];
    $j = json_get('https://www.wikidata.org/w/api.php?' . http_build_query([
        'action' => 'wbgetentities', 'ids' => implode('|', $qids),
        'props' => 'labels', 'languages' => 'ro|en', 'format' => 'json',
    ]));
    $out = [];
    foreach (($j['entities'] ?? []) as $qid => $e) {
        $out[$qid] = $e['labels']['ro']['value'] ?? $e['labels']['en']['value'] ?? $qid;
    }
    return $out;
}

/**
 * Întoarce cine ocupă funcția acum, din Wikidata.
 * Preferă declarația FĂRĂ end time (P582) — adică cea curentă.
 */
function wikidata_functie(string $qid, string $prop): ?array {
    $j = json_get('https://www.wikidata.org/w/api.php?' . http_build_query([
        'action' => 'wbgetclaims', 'entity' => $qid, 'property' => $prop, 'format' => 'json',
    ]));
    $declaratii = $j['claims'][$prop] ?? [];
    if (!$declaratii) { dbg("fara {$prop} pe {$qid}"); return null; }

    $curente = []; $vechi = [];
    foreach ($declaratii as $d) {
        $pid = $d['mainsnak']['datavalue']['value']['id'] ?? null;
        if (!$pid) continue;
        $start = $d['qualifiers']['P580'][0]['datavalue']['value']['time'] ?? null;
        $final = $d['qualifiers']['P582'][0]['datavalue']['value']['time'] ?? null;
        $rand = ['qid' => $pid, 'start' => $start, 'final' => $final];
        if ($final === null) $curente[] = $rand; else $vechi[] = $rand;
    }
    $alese = $curente ?: $vechi;
    if (!$alese) return null;

    // dacă sunt mai multe fără dată de final, luăm cea cu start-ul cel mai recent
    usort($alese, fn($a, $b) => strcmp((string)$b['start'], (string)$a['start']));
    $ales = $alese[0];

    $et = wikidata_etichete([$ales['qid']]);
    $nume = $et[$ales['qid']] ?? $ales['qid'];

    $an_start = $ales['start'] ? substr(ltrim($ales['start'], '+'), 0, 4) : null;
    $an_final = $ales['final'] ? substr(ltrim($ales['final'], '+'), 0, 4) : null;

    return [
        'nume'     => $nume,
        'start'    => $an_start,
        'final'    => $an_final,
        'curent'   => $ales['final'] === null,
        'url'      => "https://www.wikidata.org/wiki/{$qid}",
    ];
}

// ------------------------------------------------------- SearXNG local

/**
 * Interoghează SearXNG local. Agregă mai multe motoare și întoarce JSON curat.
 * Fără cheie, fără cont, fără rate limit impus de altcineva.
 */
function searxng(string $q, int $limita = 5): array {
    $url = SEARXNG_URL . '/search?' . http_build_query([
        'q'        => $q,
        'format'   => 'json',
        'language' => 'ro',
        'safesearch' => 0,
    ]);
    $info = null;
    $raw = http_get($url, ['Accept: application/json'], $info);

    if ($raw === null) {
        if (($info['cod'] ?? 0) === 403) {
            dbg('searxng: 403 — formatul json NU e activat. Adaugă "json" la');
            dbg('        search: formats: in /etc/searxng/settings.yml, apoi');
            dbg('        systemctl restart searxng');
        } elseif (($info['cod'] ?? 0) === 0) {
            dbg('searxng: nu răspunde. Verifică: systemctl status searxng');
        } else {
            dbg("searxng: cod={$info['cod']} eroare={$info['eroare']}");
        }
        return [];
    }

    $j = json_decode($raw, true);
    if (!is_array($j)) { dbg('searxng: răspuns care nu e JSON valid'); return []; }

    // motoarele moarte sunt informație utilă de diagnostic
    $morti = $j['unresponsive_engines'] ?? [];
    if ($morti) {
        $nume = [];
        foreach ($morti as $m) $nume[] = is_array($m) ? ($m[0] ?? '?') : (string)$m;
        dbg('searxng: motoare care nu au răspuns: ' . implode(', ', array_unique($nume)));
    }

    $rezultate = [];
    foreach (($j['results'] ?? []) as $r) {
        $u = $r['url'] ?? '';
        if (!preg_match('#^https?://#i', $u)) continue;
        if (isset($rezultate[$u])) continue;

        $rezultate[$u] = [
            'titlu'   => trim((string)($r['title'] ?? '')),
            'url'     => $u,
            'snippet' => trim((string)($r['content'] ?? '')),
            'motor'   => (string)($r['engine'] ?? '?'),
        ];
        if (count($rezultate) >= $limita) break;
    }

    $r = array_values($rezultate);
    dbg('searxng: ' . count($r) . ' rezultate');
    foreach ($r as $i => $x) dbg('  ' . ($i+1) . ". [{$x['motor']}] {$x['titlu']} -> {$x['url']}");
    return $r;
}


// -------------------------------------------- nivelul 3: Firefox real

$GLOBALS['BROWSER_DISPONIBIL'] = false;
if (FOLOSESTE_BROWSER) {
    $cale_browser = __DIR__ . '/browser.php';
    if (is_file($cale_browser)) {
        require_once $cale_browser;
        $GLOBALS['BROWSER_DISPONIBIL'] = true;
    } else {
        dbg('browser.php nu e in acelasi folder — nivelul 3 e dezactivat');
    }
}

/**
 * Extrage rezultatele din pagina html.duckduckgo.com, randata de Firefox.
 * Tolerant la ordinea atributelor: caut intai tagul <a>, apoi ii citesc
 * class si href separat (altfel un regex fix se rupe la orice reordonare).
 */
function extrage_rezultate_ddg(string $html, int $limita = 5): array {
    $rezultate = [];
    if (!preg_match_all('#<a\b([^>]*)>(.*?)</a>#is', $html, $m, PREG_SET_ORDER)) return [];

    foreach ($m as $hit) {
        $atribute = $hit[1];
        if (stripos($atribute, 'result__a') === false) continue;   // doar linkuri de rezultat
        if (!preg_match('#href=["\']([^"\']+)["\']#i', $atribute, $h)) continue;

        $href = html_entity_decode($h[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (preg_match('#[?&]uddg=([^&]+)#', $href, $u)) $href = urldecode($u[1]);
        if (str_starts_with($href, '//')) $href = 'https:' . $href;
        if (!preg_match('#^https?://#i', $href)) continue;
        if (stripos($href, 'duckduckgo.com') !== false) continue;
        if (isset($rezultate[$href])) continue;

        $titlu = trim(html_entity_decode(strip_tags($hit[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $titlu = preg_replace('/\s+/u', ' ', $titlu);
        if (mb_strlen($titlu) < 5) continue;

        $rezultate[$href] = ['titlu' => $titlu, 'url' => $href, 'snippet' => '', 'motor' => 'firefox/ddg'];
        if (count($rezultate) >= $limita) break;
    }
    return array_values($rezultate);
}

/**
 * O SINGURĂ sesiune Firefox pe toată durata unei căutări.
 * Varianta anterioară deschidea un Firefox nou pentru fiecare pagină:
 * 3 porniri = ~45s pe Pi. Acum: o pornire, mai multe navigări.
 */
function browser_partajat(): ?Browser {
    if (empty($GLOBALS['BROWSER_DISPONIBIL'])) return null;

    if (!isset($GLOBALS['BROWSER_INSTANTA'])) {
        $b = new Browser();
        if (!$b->ruleaza_geckodriver()) {
            dbg('geckodriver nu răspunde — nivelul 3 indisponibil');
            dbg('  pornește-l:  systemctl start geckodriver');
            $GLOBALS['BROWSER_INSTANTA'] = false;
            return null;
        }
        try {
            $b->porneste();
            $GLOBALS['BROWSER_INSTANTA'] = $b;
            dbg('browser: sesiune pornită (se refolosește pentru tot)');
        } catch (BrowserEroare $e) {
            dbg('browser: ' . $e->getMessage());
            $GLOBALS['BROWSER_INSTANTA'] = false;
            return null;
        }
    }
    $b = $GLOBALS['BROWSER_INSTANTA'];
    return ($b instanceof Browser) ? $b : null;
}

function inchide_browser_partajat(): void {
    if (isset($GLOBALS['BROWSER_INSTANTA']) && $GLOBALS['BROWSER_INSTANTA'] instanceof Browser) {
        $GLOBALS['BROWSER_INSTANTA']->opreste();
        dbg('browser: sesiune închisă');
    }
    unset($GLOBALS['BROWSER_INSTANTA']);
}

/** Navighează în sesiunea partajată și întoarce HTML-ul randat. */
function browser_citeste(string $url): ?string {
    $b = browser_partajat();
    if ($b === null) return null;
    try {
        $b->navigheaza($url);
        return $b->sursa();
    } catch (BrowserEroare $e) {
        dbg('browser: ' . $e->getMessage());
        return null;
    }
}

/** Caută pe DuckDuckGo folosind Firefox real. */
function caut_cu_browser(string $q, int $limita = 5): array {
    // Regiunea vine din web_search.php: 'ro-ro' pentru subiecte romanesti,
    // 'wt-wt' (fara regiune) pentru restul — acolo sunt cele mai multe informatii.
    $kl  = $GLOBALS['DDG_REGIUNE'] ?? 'ro-ro';
    $url = 'https://html.duckduckgo.com/html/?' . http_build_query(['q' => $q, 'kl' => $kl]);
    dbg("browser: caut \"{$q}\"");

    $html = browser_citeste($url);
    if ($html === null) { dbg('browser: pagina nu s-a încărcat'); return []; }

    if (stripos($html, 'anomaly') !== false) {
        dbg('browser: a primit și el pagina anti-bot (IP marcat, nu amprentă)');
        return [];
    }
    $r = extrage_rezultate_ddg($html, $limita);
    dbg('browser: ' . count($r) . ' rezultate din ' . strlen($html) . ' octeți');
    foreach ($r as $i => $x) dbg('  ' . ($i+1) . ". {$x['titlu']} -> {$x['url']}");
    return $r;
}

/**
 * Citește o pagină: întâi cu cURL (rapid), apoi cu Firefox dacă e blocată.
 * Multe site-uri românești de știri refuză cURL dar servesc un browser.
 */
function ia_pagina_oricum(string $url): ?string {
    $html = http_get($url);
    if ($html !== null && mb_strlen(html_in_text($html)) >= 200) return $html;

    if (empty($GLOBALS['BROWSER_DISPONIBIL'])) return $html;

    dbg("cURL n-a reușit pe {$url} — încerc cu Firefox");
    $prin_browser = browser_citeste($url);
    return $prin_browser ?? $html;
}

// ------------------------------------------------------------ funcția principală

function cautare_context(string $intrebare): array {
    $q = extrage_cuvinte_cheie($intrebare);
    $bucati = [];
    $surse  = [];

    // =====================================================================
    // MOTORUL PRINCIPAL: caută pe web pentru ORICE întrebare.
    // Firefox real prin geckodriver, fiindcă e singurul care nu e respins.
    // Nu există nicio cale care să sară peste pasul ăsta.
    // =====================================================================
    $hituri = [];

    if (FOLOSESTE_SEARXNG) {
        $hituri = searxng($q, 6);              // mai rapid, dacă e instalat
        if (!$hituri) dbg('SearXNG n-a dat nimic — trec pe Firefox');
    }
    if (!$hituri) {
        $hituri = caut_cu_browser($q, 6);
    }

    $luate = 0;
    foreach ($hituri as $h) {
        if ($luate >= MAX_PAGINI) break;

        $text = null;
        $html = ia_pagina_oricum($h['url']);
        if ($html !== null) {
            $t = html_in_text($html);
            if (mb_strlen($t) >= 200) $text = mb_substr($t, 0, MAX_CHARS_PAG);
            else dbg("pagina prea scurta: {$h['url']}");
        }
        if ($text === null) {
            if (($h['snippet'] ?? '') === '') continue;
            $text = $h['snippet'];
        }
        $bucati[] = "[{$h['titlu']} — {$h['url']}]\n" . $text;
        $surse[]  = $h['url'];
        $luate++;
    }

    // =====================================================================
    // ADAOS OPȚIONAL: dacă întrebarea e despre cine ocupă o funcție publică,
    // Wikidata dă faptul structurat, cu dată de început. Se pune PRIMUL în
    // context, ca modelul să-l vadă înaintea prozei de pe web — dar NU
    // înlocuiește și NU blochează căutarea de mai sus.
    // Motivul: paginile web despre funcții publice sunt plictisitor de
    // nesigure (liste istorice, articole vechi). Faptul structurat le ancorează.
    // =====================================================================
    $fn = detecteaza_functie($intrebare);
    if ($fn !== null) {
        dbg("intrebare despre o functie: prop={$fn['prop']} loc=\"{$fn['loc']}\"");
        $titlu = wiki_gaseste_titlu($fn['loc'], 5);
        if ($titlu !== null) {
            $qid = wiki_qid($titlu);
            if ($qid !== null) {
                $r = wikidata_functie($qid, $fn['prop']);
                if ($r !== null) {
                    $cand = $r['curent']
                        ? 'în funcție în prezent' . ($r['start'] ? ", din {$r['start']}" : '')
                        : 'ATENȚIE: mandat încheiat' . ($r['final'] ? " în {$r['final']}" : '');
                    array_unshift($bucati,
                        "[FAPT STRUCTURAT din Wikidata — {$fn['functie']} {$titlu}]\n"
                        . "{$r['nume']} ({$cand}).\n"
                        . "Dacă textele de mai jos contrazic linia asta, linia asta are dreptate.");
                    array_unshift($surse, $r['url']);
                }
            }
        }
    }

    inchide_browser_partajat();

    if (!$bucati) {
        return [
            'context' => 'NU S-A GĂSIT NICIO INFORMAȚIE pe internet pentru această întrebare.',
            'surse' => [], 'query' => $q, 'gasit' => false,
        ];
    }
    return [
        'context' => implode("\n\n---\n\n", $bucati),
        'surse' => $surse, 'query' => $q, 'gasit' => true,
    ];
}

function construieste_prompt(string $intrebare, array $ctx): string {
    if (!$ctx['gasit']) {
        return "Nu am găsit informații pe internet despre asta.\n"
             . "Răspunde utilizatorului exact: că nu ai găsit informația și că nu vrei să inventezi.\n"
             . "NU ghici. NU completa din memorie.\n\n"
             . "Întrebarea utilizatorului: {$intrebare}";
    }
    return "Mai jos sunt informații luate acum de pe internet.\n"
         . "REGULI OBLIGATORII:\n"
         . "- Răspunde EXCLUSIV pe baza informațiilor de mai jos.\n"
         . "- Dacă răspunsul nu se află în ele, spune: \"Nu găsesc asta în sursele pe care le-am citit.\"\n"
         . "- NU completa din memoria ta. NU ghici nume, date sau cifre.\n"
         . "- Răspunde în română, scurt și la obiect.\n\n"
         . "=== INFORMAȚII DE PE INTERNET ===\n"
         . $ctx['context'] . "\n"
         . "=== SFÂRȘIT INFORMAȚII ===\n\n"
         . "Întrebarea utilizatorului: {$intrebare}";
}

// --------------------------------------------------------------- mod terminal

function e_scriptul_rulat(string $fisier): bool {
    $rulat = $_SERVER['SCRIPT_FILENAME'] ?? ($_SERVER['PHP_SELF'] ?? '');
    if ($rulat === '') return false;
    $a = realpath($fisier);
    $b = realpath($rulat);
    return ($a !== false && $b !== false) ? ($a === $b) : false;
}

if (PHP_SAPI === 'cli' && isset($argv[1]) && e_scriptul_rulat(__FILE__)) {
    $GLOBALS['DEBUG'] = in_array('--debug', $argv, true);

    fwrite(STDERR, '--- cauta.php ' . VERSIUNE . "\n");
    $lipsa = [];
    if (!function_exists('curl_init'))   $lipsa[] = 'curl (OBLIGATORIU: apt install php-curl)';
    if (!function_exists('json_decode')) $lipsa[] = 'json (OBLIGATORIU)';
    if (!extension_loaded('mbstring'))   $lipsa[] = 'mbstring (opțional, polyfill activ)';
    if (!class_exists('DOMDocument'))    $lipsa[] = 'dom (opțional, parser regex activ) -> apt install php-xml';
    if ($lipsa) fwrite(STDERR, '--- extensii lipsă: ' . implode(' | ', $lipsa) . "\n");
    if (!function_exists('curl_init') || !function_exists('json_decode')) {
        fwrite(STDERR, "--- nu pot continua fără curl și json.\n");
        exit(1);
    }

    $intrebare = $argv[1];
    $t0 = microtime(true);
    $ctx = cautare_context($intrebare);
    $durata = round(microtime(true) - $t0, 2);

    fwrite(STDERR, "--- query: \"{$ctx['query']}\"\n");
    fwrite(STDERR, '--- găsit: ' . ($ctx['gasit'] ? 'DA' : 'NU')
                 . ' | surse: ' . count($ctx['surse'])
                 . " | {$durata}s | context: " . mb_strlen($ctx['context']) . " caractere\n\n");

    echo construieste_prompt($intrebare, $ctx), "\n";
}
