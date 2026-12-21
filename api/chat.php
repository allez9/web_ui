<?php
/**
 * Creierul: primeste conversatia, decide daca cauta pe net / RAG,
 * injecteaza context si streameaza raspunsul catre backend (Ollama sau llama.cpp).
 *
 * Backend-ul activ se alege in llm_backend.php (BACKEND = 'ollama' | 'llama_cpp').
 *
 * Intrare (POST JSON): { model, messages, options, search: bool, rag: bool, search_n: int }
 * Iesire: NDJSON stream
 *
 * Trigger automat de cautare:
 *   - keywords din needs_search()
 *   - modelul raspunde cu [[CAUTA]] in primele tokeni → PHP opreste,
 *     cauta si reface cererea cu context web
 */

require __DIR__ . '/llm_backend.php';

// Fara asta, PHP sub Apache poate lua UTC si data injectata in context
// e greşita cu 2-3 ore (sau cu o zi, la schimbarea zilei).
date_default_timezone_set('Europe/Bucharest');

define('PYTHON_BIN',    '/my/opt/python/bin/python3');
define('SCRIPTS_DIR',   __DIR__);
define('SEARCH_TRIGGER','[[CAUTA]]');
define('BUFFER_TEXT_LEN', 60);   // cate caractere de text real acumulam inainte sa renuntam la detectare

header('Content-Type: application/x-ndjson');
header('X-Accel-Buffering: no');
header('Cache-Control: no-cache');
while (ob_get_level() > 0 && @ob_end_flush()) {}
set_time_limit(0);

// Daca browserul se inchide, NU oprim generarea: raspunsul se termina
// si se salveaza in conversatie. Oprirea voita vine prin ?stop=<gen_id>.
ignore_user_abort(true);

define('DB_DIR', __DIR__ . '/../db');

function safe_id(string $id): string { return preg_replace('/[^a-zA-Z0-9_-]/', '', $id); }
function stop_flag(string $gen_id): string { return sys_get_temp_dir() . '/ai_stop_' . safe_id($gen_id); }

// ── Butonul Stop din interfata: GET chat.php?stop=<gen_id> ──
if (isset($_GET['stop'])) {
    $g = safe_id((string)$_GET['stop']);
    if ($g !== '') @touch(stop_flag($g));
    echo json_encode(['ok' => true]) . "\n";
    exit;
}

// Starea generarii curente (pentru salvarea pe server)
$GEN = ['chat_id' => '', 'gen_id' => '', 'model' => '', 'text' => '', 'sources' => [],
        'linebuf' => '', 'last_save' => 0.0, 'stopped' => false];

function gen_stopped(): bool {
    global $GEN;
    if ($GEN['stopped']) return true;
    if ($GEN['gen_id'] === '') return false;
    $f = stop_flag($GEN['gen_id']);
    clearstatcache(true, $f);
    if (file_exists($f)) $GEN['stopped'] = true;
    return $GEN['stopped'];
}

// Citeste-modifica-scrie fisierul conversatiei, cu lock
function db_update(callable $fn): void {
    global $GEN;
    if ($GEN['chat_id'] === '') return;
    $path = DB_DIR . '/' . $GEN['chat_id'] . '.json';
    if (!file_exists($path)) return;
    $lock = fopen($path . '.lock', 'c');
    if (!$lock) return;
    flock($lock, LOCK_EX);
    $data = json_decode((string)file_get_contents($path), true);
    if (is_array($data)) {
        $data = $fn($data);
        file_put_contents($path . '.tmp', json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        rename($path . '.tmp', $path);
    }
    flock($lock, LOCK_UN);
    fclose($lock);
}

// Retine textul trimis spre browser (si il salveaza periodic pe server)
function gen_capture(string $ndjson): void {
    global $GEN;
    if ($GEN['chat_id'] === '') return;
    $GEN['linebuf'] .= $ndjson;
    while (($pos = strpos($GEN['linebuf'], "\n")) !== false) {
        $line = substr($GEN['linebuf'], 0, $pos);
        $GEN['linebuf'] = substr($GEN['linebuf'], $pos + 1);
        $j = json_decode(trim($line), true);
        if (!$j) continue;
        if (isset($j['message']['content'])) $GEN['text'] .= $j['message']['content'];
        if (!empty($j['error']))             $GEN['text'] .= "\n⚠ " . $j['error'];
        if (($j['status'] ?? '') === 'sources' && !empty($j['list'])) $GEN['sources'] = $j['list'];
    }
    if (microtime(true) - $GEN['last_save'] > 2) {
        $GEN['last_save'] = microtime(true);
        $t = $GEN['text'];
        db_update(function ($d) use ($t) {
            global $GEN;
            if (($d['pending']['gen_id'] ?? '') === $GEN['gen_id']) $d['pending']['text'] = $t;
            return $d;
        });
    }
}

function emit_raw(string $s): void {
    echo $s; flush();
    gen_capture($s);
}

function out($arr) {
    emit_raw(json_encode($arr, JSON_UNESCAPED_UNICODE) . "\n");
}

// ── Citim input ──────────────────────────────────────
$in = json_decode(file_get_contents('php://input'), true);
if (!$in || empty($in['model']) || empty($in['messages'])) {
    out(['error' => 'model si messages sunt obligatorii', 'done' => true]);
    exit;
}

$messages  = $in['messages'];

// Data si ora curente, din ceasul Pi-ului, intra in contextul modelului la
// fiecare mesaj. Modelul o scrie singur in romana, fara traduceri in cod.
// Se lipeste de primul mesaj system (daca exista), ca sa nu avem doua
// mesaje system — unele template-uri llama.cpp nu le accepta.
date_default_timezone_set('Europe/Bucharest');
$acum = 'Data si ora curente (ceasul acestui calculator, Europe/Bucharest): '
      . date('l, Y-m-d, H:i') . '. Foloseste-le cand te intreaba de data, zi sau ora; '
      . 'raspunde in romana.';
if (($messages[0]['role'] ?? '') === 'system') {
    $messages[0]['content'] = rtrim((string)$messages[0]['content']) . "\n\n" . $acum;
} else {
    array_unshift($messages, ['role' => 'system', 'content' => $acum]);
}
$last      = end($messages);
$question  = ($last['role'] ?? '') === 'user' ? trim($last['content']) : '';
$search_n  = max(1, min(20, intval($in['search_n'] ?? 4)));  // numar surse, default 4

// ── Salvare pe server: raspunsul ajunge in conversatie chiar daca browserul e inchis ──
$GEN['chat_id'] = safe_id((string)($in['chat_id'] ?? ''));
$GEN['gen_id']  = safe_id((string)($in['gen_id']  ?? ''));
$GEN['model']   = (string)$in['model'];
if ($GEN['chat_id'] === '' || $GEN['gen_id'] === '') {
    $GEN['chat_id'] = '';   // client vechi: fara salvare pe server
} else {
    db_update(function ($d) {
        global $GEN;
        $d['pending'] = ['gen_id' => $GEN['gen_id'], 'model' => $GEN['model'],
                         'started' => (int)(microtime(true) * 1000), 'text' => ''];
        return $d;
    });
    register_shutdown_function(function () {
        global $GEN;
        @unlink(stop_flag($GEN['gen_id']));
        $text = trim($GEN['text']);
        if ($text === '') $text = $GEN['stopped'] ? '(oprit)' : '⚠ Răspunsul s-a întrerupt.';
        db_update(function ($d) use ($text) {
            global $GEN;
            if (($d['pending']['gen_id'] ?? '') === $GEN['gen_id']) unset($d['pending']);
            $msg = ['role' => 'ai', 'content' => $text, 'model' => $GEN['model'],
                    'sources' => $GEN['sources'], 'gen_id' => $GEN['gen_id']];
            $found = false;
            foreach ($d['messages'] as $i => $m) {
                if (($m['gen_id'] ?? '') === $GEN['gen_id']) { $d['messages'][$i] = $msg; $found = true; }
            }
            if (!$found) $d['messages'][] = $msg;
            $d['updated'] = (int)(microtime(true) * 1000);
            return $d;
        });
    });
}

// ── Mesaj social (salut, ce faci)? Atunci nu cautam, nici daca modelul cere ──
function is_social(string $text): bool {
    $t = strtolower(strtr($text, [
        'Ă'=>'a','Â'=>'a','Î'=>'i','Ș'=>'s','Ş'=>'s','Ț'=>'t','Ţ'=>'t',
        'ă'=>'a','â'=>'a','î'=>'i','ș'=>'s','ş'=>'s','ț'=>'t','ţ'=>'t'
    ]));
    if (strlen($t) >= 45) return false;
    $social = [
        '/^\s*(salut|buna|bun[ae]\s+(ziua|seara|dimineata)|hey|hei|noroc|servus|ciao)\b/',
        '/\bce\s+(mai\s+)?faci\b/',
        '/\bcum\s+(esti|te\s+simti|merge|o\s+duci|stai)\b/',
        '/\b(multumesc|mersi|merci|pardon|scuze)\b/',
        '/\bcine\s+(esti|te-?a\s+facut)\b/',
        '/\bce\s+(esti|poti\s+sa\s+faci|stii\s+sa\s+faci)\b/',
    ];
    foreach ($social as $re) if (preg_match($re, $t)) return true;
    return false;
}

// ── Model care cere [[CAUTA]] cand nu trebuie: il rugam sa raspunda direct ──
// Notita merge INAINTEA ultimului mesaj user (nu dupa), ca sa nu stricam
// alternanta user/assistant la template-urile stricte din llama.cpp.
function answer_without_search(array $messages, array $opts, string $note): void {
    array_splice($messages, count($messages) - 1, 0, [['role' => 'system', 'content' => $note]]);
    if (stream_to_backend($messages, $opts, true)) {
        out(['message' => ['content' =>
            "Modelul tot cere căutare în loc să răspundă. Încearcă **Regenerează** sau alt model."]]);
    }
}

// ── Decizie: are nevoie de internet? ─────────────────
function needs_search(string $text): bool {
    $t = strtolower(strtr($text, [
        'Ă'=>'a','Â'=>'a','Î'=>'i','Ș'=>'s','Ş'=>'s','Ț'=>'t','Ţ'=>'t',
        'ă'=>'a','â'=>'a','î'=>'i','ș'=>'s','ş'=>'s','ț'=>'t','ţ'=>'t'
    ]));

    if (preg_match('/^(web:|cauta\b|search\b|google\b)/', $t)) return true;

    if (preg_match('/\b(scrie|traduce|corecteaza|rezuma|calculeaza|poezie|poveste|email|genereaza)\b/', $t)) return false;

    // CONVERSATIE, nu cerere de informatii. Fara asta, "ce faci bosss?" si
    // "cum te simti astazi?" treceau de regula generica de la finalul
    // functiei si porneau o cautare de ~6 secunde, al carei rezultat doar
    // incurca modelul.
    $social = [
        '/^\s*(salut|buna|bun[ae]\s+(ziua|seara|dimineata)|hey|hei|noroc|servus|ciao)\b/',
        '/\bce\s+(mai\s+)?faci\b/',
        '/\bcum\s+(esti|te\s+simti|merge|o\s+duci|stai)\b/',
        '/\b(multumesc|mersi|merci|pardon|scuze)\b/',
        '/\bcine\s+(esti|te-?a\s+facut)\b/',
        '/\bce\s+(esti|poti\s+sa\s+faci|stii\s+sa\s+faci)\b/',
    ];
    // Cele sociale conteaza doar in mesaje scurte: "ce faci" intr-o fraza
    // lunga e probabil o intrebare reala ("ce faci cu un Pi 5 ca sa...").
    if (strlen($t) < 45) {
        foreach ($social as $re) if (preg_match($re, $t)) return false;
    }
    // Cererile de opinie nu se rezolva pe internet, indiferent de lungime.
    if (preg_match('/\bce\s+(parere|crezi|zici|spui)\b|\bcum\s+ti\s+se\s+pare\b/', $t)) return false;

    // Data si ora le stie modelul din context (ceasul Pi-ului): nu cautam.
    if (preg_match('/\b(ce|in\s+ce)\s+(zi|data|an|luna|ora)\b|\bcat\s+e\s+ceasul\b|\bce\s+data\s+e\b|\bwhat\s+(day|date|time)\b/', $t)) return false;

    $triggers_time = [
        'azi','astazi','acum','maine','ieri','saptamana asta','luna asta','anul asta',
        'recent','ultim','actual','curent','in prezent','today','now','latest','current',
        '2025','2026','2027',
    ];
    $triggers_live = [
        'vreme','meteo','temperatur','ploua','ninge','prognoz','weather',
        'pret','cost','curs','euro','dolar','bitcoin','crypto','bursa','actiuni','benzina','motorina',
        'stiri','stire','news','eveniment','alegeri','presedinte','premier','guvern','razboi',
        'scor','meci','rezultat','clasament','campionat',
        'cine este','cine e ','ce s-a intamplat','cand apare','cand iese','lansare','program','orar',
        'unde gasesc','deschis','adresa','telefon',
    ];
    $triggers_tech = [
        'instaleaza','instalare','install','download','descarca','configurare','config',
        'cum se foloseste','cum functioneaza','cum instalez','cum rulez','cum descarc',
        'comanda','terminal','linux','package','pachet','versiune','version','release',
        'github','gitlab','repo','repository','npm','pip','apt','brew','docker',
        'error','eroare','failed','nu merge','nu functioneaza','problema cu',
        'tutorial','ghid','documentatie','docs','manpage',
    ];

    foreach (array_merge($triggers_time, $triggers_live, $triggers_tech) as $k) {
        if (strpos($t, $k) !== false) return true;
    }

    if (preg_match('/\b[a-z][a-z0-9]*[-_][a-z0-9][-a-z0-9]*\b/', $t)) return true;

    if (preg_match('/\b(ce|cum)\s+(e|este|face|inseamna|reprezinta|functioneaza|se foloseste)\s+\S/', $t)) return true;

    if (preg_match('/^(ce|cine|cum|cand|unde|de ce|pentru ce|care)\b.{3,60}\??\s*$/', $t)) return true;

    return false;
}

// ── RAG: cauta in documente locale ───────────────────
function query_rag(string $question, int $k = 3): array {
    $python = PYTHON_BIN;
    $script = SCRIPTS_DIR . '/rag_query.py';
    if (!file_exists($script)) return [];
    if (!file_exists($python))  $python = 'python3';
    $cmd  = $python . ' ' . escapeshellarg($script)
          . ' ' . escapeshellarg($question)
          . ' ' . intval($k)
          . ' 2>/dev/null';
    $out  = shell_exec($cmd);
    if (!$out) return [];
    $data = json_decode($out, true);
    return $data['chunks'] ?? [];
}

// ── Curata o intrebare conversationala intr-o interogare scurta, buna pentru DDG ──
function clean_search_query(string $q): string {
    $t = trim($q);
    // scoate prefixele explicite de comanda
    $t = preg_replace('/^\s*(web:|caut[aă]|search|google)\s*/iu', '', $t) ?: $t;
    // scoate semnele de intrebare/exclamare si punctuatia de final
    $t = preg_replace('/[?!.]+\s*$/u', '', $t);
    // scoate formule conversationale tipice de inceput de propozitie
    $fillers = [
        '/^\s*dar\s+/iu',
        '/^\s*deci\s+/iu',
        '/^\s*pai\s+/iu',
        '/^\s*(bro|frate|mah)[\s,]+/iu',
        '/^\s*cine\s+(e|este)\s+/iu',
        '/^\s*ce\s+(e|este)\s+/iu',
        '/^\s*cum\s+(e|este)\s+/iu',
        '/^\s*care\s+(e|este)\s+/iu',
        '/^\s*(te-?am\s+intrebat|stii|ai\s+idee)\s*/iu',
    ];
    foreach ($fillers as $re) $t = preg_replace($re, '', $t) ?: $t;
    // scoate cuvinte de umplutura de la final ("bro", "frate" etc.)
    $t = preg_replace('/\s+(bro|frate|mah)\s*$/iu', '', $t) ?: $t;
    $t = trim($t);
    if ($t === '') $t = trim($q, " ?!.");

    // Intrebari de tip "cine e X" (functie/pozitie) risca sa dea pagini enciclopedice
    // generale, fara numele curent. Impingem usor cautarea spre rezultate actuale,
    // dar fara sa supraincarcam interogarea (DDG se incurca la fraze lungi).
    $is_who_question = (bool) preg_match('/\b(presedint|premier|primar|ministr|rege|regina|papa)/iu', $q);
    if ($is_who_question && stripos($t, 'actual') === false) {
        $t .= ' actual';
    }

    return $t;
}

// Interogare in romana -> rezultate din Romania; altfel fara regiune (toata lumea).
function e_romana(string $q): bool {
    if (preg_match('/[ăâîșşțţĂÂÎȘŞȚŢ]/u', $q)) return true;
    $t = ' ' . strtolower($q) . ' ';
    foreach ([' si ',' de ',' la ',' din ',' pentru ',' cu ',' pe ',' azi ',' acum ',' pret ',
              ' vremea ',' stiri ',' primar ',' presedinte',' guvern',' judet',' romania',
              ' bucuresti',' cine ',' cum ',' unde ',' care ',' este ',' sunt '] as $w) {
        if (strpos($t, $w) !== false) return true;
    }
    return false;
}

function run_ddg(string $python, string $script, string $q, int $n, string $intrebare = ''): array {
    $regiune = e_romana($q) ? 'ro-ro' : 'wt-wt';
    $cmd = $python . ' ' . escapeshellarg($script)
         . ' ' . escapeshellarg($q) . ' ' . intval($n)
         . ' ' . escapeshellarg($regiune) . ' ' . escapeshellarg($intrebare) . ' 2>/dev/null';
    $data = json_decode((string) shell_exec($cmd), true);
    $results = $data['results'] ?? [];
    // scoate rezultatele-sentinela de eroare (ex: "Eroare DDG") ca sa nu polueze contextul
    return array_values(array_filter($results, fn($r) =>
        !empty($r['url']) || (($r['title'] ?? '') !== 'Eroare DDG')
    ));
}

// ── Modelul scrie ce sa caute ─────────────────────────
// Primeste ultimele mesaje + intrebarea si intoarce 2-8 cuvinte cheie.
// Asa "si la noi?" devine o cautare completa, iar "bro stii cumva cine e
// presedintele" devine "presedintele Romaniei 2026". '' daca nu reuseste.
function model_search_query(array $messages, string $question): string {
    global $in;
    $conv  = [];
    $hist  = array_values(array_filter($messages, fn($m) => in_array($m['role'] ?? '', ['user', 'assistant'])));
    if ($hist && end($hist)['role'] === 'user') array_pop($hist);   // intrebarea curenta vine separat
    $prev  = array_slice($hist, -4);      // pana la 4 mesaje dinaintea intrebarii
    foreach ($prev as $m) {
        $who    = $m['role'] === 'user' ? 'Utilizator' : 'Asistent';
        $txt    = preg_replace('/\s+/u', ' ', (string)$m['content']);
        $conv[] = $who . ': ' . mb_substr($txt, 0, 300);
    }
    $prompt = ($conv ? "Conversatia de pana acum:\n" . implode("\n", $conv) . "\n\n" : '')
            . "Ultima intrebare: {$question}\n\nInterogarea de cautare:";

    $sys = "Scrii interogari pentru un motor de cautare web. Data de azi: " . date('d.m.Y') . ".\n"
         . "Raspunde DOAR cu interogarea, pe un singur rand: 2-8 cuvinte cheie, fara ghilimele, "
         . "fara explicatii, fara punct la final.\n"
         . "- Pastreaza exact numele proprii, cifrele si termenii tehnici.\n"
         . "- Scoate cuvintele de conversatie (bro, stii, poti sa-mi spui, te rog).\n"
         . "- Daca intrebarea continua conversatia (ex. 'si la noi?', 'dar el?'), completeaz-o din context.\n"
         . "- Pentru lucruri care se schimba (functii, preturi, stiri, vreme) adauga anul curent sau 'azi'.\n"
         . "- LIMBA: scrie interogarea in ENGLEZA, pentru ca acolo sunt cele mai multe informatii "
         . "(stiinta, tehnologie, sanatate, istorie, lume, produse, oameni cunoscuti).\n"
         . "- Scrie in ROMANA doar daca subiectul e despre Romania: politica romaneasca, stiri locale, "
         . "orase si institutii din Romania, preturi sau legi din Romania, vremea in Romania.\n"
         . "Exemple:\n"
         . "cum functioneaza un motor electric -> how electric motor works\n"
         . "efectele cafelei asupra somnului -> caffeine effects on sleep study\n"
         . "cine e primarul Sibiului -> primar Sibiu 2026\n"
         . "pretul benzinei azi -> pret benzina Romania azi";

    $opts = (array)($in['options'] ?? []);
    $opts['temperature'] = 0;
    $opts['num_predict'] = 40;   // num_ctx ramane acelasi, ca Ollama sa nu reincarce modelul

    $raw = backend_chat_once([
        'model'    => $in['model'],
        'messages' => [['role' => 'system', 'content' => $sys], ['role' => 'user', 'content' => $prompt]],
        'options'  => $opts,
    ], 60);

    $q = preg_replace('/<think>.*?<\/think>/su', '', $raw);          // modele care "gandesc"
    $q = trim(strtok(trim($q), "\n") ?: '');                          // doar primul rand
    $q = preg_replace('/^\s*(interogare(a)?( de cautare)?|query|cautare)\s*:\s*/iu', '', $q);
    $q = preg_replace('/^\[{1,2}\s*cauta\b[\s:,.-]*|\]{1,2}$/iu', '', $q);  // daca o scrie ca [[CAUTA: ...]]
    $q = trim($q, " \t\"'`*.„”“");
    // Validare: daca a scris o fraza lunga sau nimic, folosim varianta veche
    if ($q === '' || mb_strlen($q) > 100 || count(preg_split('/\s+/u', $q)) > 12) return '';
    return $q;
}

// ── Filtru de relevanta ───────────────────────────────
// Un rezultat trece daca titlul + textul lui contin cel putin 60% din cuvintele
// importante ale cautarii. Comparam primele 4 litere, fara diacritice, ca
// "neural / neuronale / neurale" sau "retea / retele" sa se potriveasca.
function cuvinte_cheie_rel(string $s): array {
    $s = strtolower(strtr($s, ['ă'=>'a','â'=>'a','î'=>'i','ș'=>'s','ş'=>'s','ț'=>'t','ţ'=>'t',
                              'Ă'=>'a','Â'=>'a','Î'=>'i','Ș'=>'s','Ş'=>'s','Ț'=>'t','Ţ'=>'t']));
    preg_match_all('/[a-z0-9]+/', $s, $m);
    static $stop = ['pentru','despre','care','este','sunt','cum','ce','din','the','and','what','how',
                    'with','from','that','this','does','work','works','azi','acum','actual','today',
                    'latest','current','2024','2025','2026','2027'];
    $out = [];
    foreach ($m[0] as $w) {
        if (in_array($w, $stop, true)) continue;
        if (strlen($w) < 4 && !ctype_digit($w)) continue;
        $out[substr($w, 0, 4)] = true;
    }
    return array_keys($out);
}

function filtreaza_relevante(array $results, string $q): array {
    $chei = cuvinte_cheie_rel($q);
    if (count($chei) < 2) return $results;            // prea putin ca sa judecam
    $nevoie = (int)ceil(count($chei) * 0.6);
    $bune = [];
    foreach ($results as $r) {
        $titlu = (string)($r['title'] ?? '');
        if (str_starts_with($titlu, 'FAPT STRUCTURAT') || str_starts_with((string)($r['url'] ?? ''), 'local://')) {
            $bune[] = $r; continue;                    // date sigure: raman mereu
        }
        $text = array_flip(cuvinte_cheie_rel($titlu . ' ' . ($r['snippet'] ?? '')));
        $gasite = 0;
        foreach ($chei as $c) if (isset($text[$c])) $gasite++;
        if ($gasite >= $nevoie) $bune[] = $r;
    }
    return $bune;
}

// ── Web search ────────────────────────────────────────
function do_web_search(string $question, int $n = 4, string $model_q = ''): array {
    // Interpretorul e PHP acum: cautarea trece prin web_search.php (Firefox
    // real), nu prin ddg_search.py (biblioteca ddgs, blocata de DuckDuckGo).
    $python = '/usr/bin/php';
    $script = SCRIPTS_DIR . '/web_search.php';
    if (!file_exists($script)) return ['query' => $question, 'results' => []];
    if (!file_exists($python))  $python = 'php';

    $q       = $model_q !== '' ? $model_q : clean_search_query($question);
    $results = run_ddg($python, $script, $q, $n, $question);

    // Interogarea modelului n-a dat nimic: incercam si varianta veche
    if (!$results && $model_q !== '') {
        $q_old = clean_search_query($question);
        if ($q_old !== $q) {
            $results = run_ddg($python, $script, $q_old, $n, $question);
            if ($results) $q = $q_old;
        }
    }

    // Fallback: daca interogarea "imbunatatita" (cu "actual" etc.) nu da nimic,
    // reincearca cu varianta simpla, fara cuvintele adaugate automat
    if (!$results) {
        $q_simple = preg_replace('/\s+actual\s*$/iu', '', $q) ?: $q;
        if ($q_simple !== $q) {
            $results = run_ddg($python, $script, $q_simple, $n, $question);
            if ($results) $q = $q_simple;
        }
    }

    // Aruncam rezultatele care nu sunt despre subiect (ex. "retele neuronale"
    // -> pagini despre "Retele Electrice"): modelele mici le folosesc oricum.
    $results = filtreaza_relevante($results, $q);

    return ['query' => $q, 'results' => $results];
}

// ── Construieste context web si il injecteaza in messages ──
// Returneaza lista de surse [{title, url}] pentru citatii
function inject_web_context(array &$messages, string $question, bool $emit = true, int $n = 4, bool $ask_model = true): array {
    $model_q = '';
    if ($ask_model) {
        if ($emit) out(['status' => 'query_gen']);
        $model_q = model_search_query($messages, $question);
    }
    $search_data = do_web_search($question, $n, $model_q);
    $results     = $search_data['results'] ?? [];
    $q_used      = $search_data['query']   ?? $question;

    if ($emit) out(['status' => 'search', 'query' => $q_used, 'count' => count($results)]);

    $sources = [];
    if ($results) {
        $ctx  = "Rezultate web actuale pentru \"{$q_used}\" (" . date('d.m.Y') . "):\n";
        foreach ($results as $i => $r) {
            $ctx .= "\n" . ($i + 1) . ". {$r['title']}\n{$r['snippet']}\n";
            if (!empty($r['url'])) {
                $ctx .= "Sursa: {$r['url']}\n";
                $sources[] = [
                    'title'   => $r['title'] ?? '',
                    'url'     => $r['url'],
                    'snippet' => mb_substr($r['snippet'] ?? '', 0, 600),
                ];
            }
        }
        $ctx .= "\nSursele pot fi in engleza. Raspunde OBLIGATORIU in romana, chiar daca "
              . "textele de mai sus sunt in alta limba. TRADU informatia, nu o copia. "
              . "Pastreaza numele proprii, cifrele si datele exact cum apar. "
              . "Daca informatiile nu sunt relevante pentru intrebare, ignora-le si "
              . "spune scurt ca nu ai gasit. Nu scrie URL-uri sau liste de surse in raspuns.";
        array_splice($messages, count($messages) - 1, 0, [
            ['role' => 'system', 'content' => $ctx]
        ]);
    }

    // Emite sursele ca linie NDJSON separata — frontend-ul le va afisa ca citatii
    if ($sources) {
        out(['status' => 'sources', 'list' => $sources]);
    }

    return $sources;
}

// ── Streameaza catre backend (Ollama sau llama.cpp, prin adaptor) ────
// Returneaza true daca s-a detectat triggerul [[CAUTA]] in primele tokeni
function stream_to_backend(array $messages, array $in_options, bool $detect_trigger): bool {
    $ollama_body = [
        'model'    => $GLOBALS['in']['model'],
        'messages' => $messages,
        'options'  => $in_options ?: [],
    ];

    $raw_buf        = '';   // buffer brut NDJSON
    $text_extracted = '';   // text real acumulat pentru masurare
    $buffering      = $detect_trigger;
    $trigger_found  = false;

    if (gen_stopped()) return false;

    $write_fn = function ($chunk) use (&$raw_buf, &$text_extracted, &$buffering, &$trigger_found) {
        if ($trigger_found) return false;   // opreste modelul, restul nu ne trebuie
        if (gen_stopped())  return false;   // utilizatorul a apasat Stop
        if (!$buffering) {
            emit_raw($chunk);
            return;
        }

        $raw_buf .= $chunk;

        // Extrage text real din NDJSON acumulat, ca sa putem detecta triggerul
        // chiar daca modelul nu scrie exact "[[CAUTA]]" (modelele mici variaza formatul)
        $text_extracted = '';
        foreach (explode("\n", $raw_buf) as $line) {
            $line = trim($line);
            if (!$line) continue;
            $j = @json_decode($line, true);
            if ($j && isset($j['message']['content'])) {
                $text_extracted .= $j['message']['content'];
            }
        }

        // Triggerul se declanseaza doar pe o paranteza INCHISA. Doua motive:
        //  - regexul vechi se potrivea pe simplul cuvant "cauta" aparut in
        //    proza normala, deci declansa cautari degeaba;
        //  - detectia ruleaza pe bufferul care inca se umple, deci fara
        //    inchidere am fi capturat o interogare pe jumatate
        //    ("vremea in Sib" in loc de "vremea in Sibiu").
        if (preg_match('/\[{1,2}\s*cauta\b[\s:,.-]*([^\]\[\n]{0,80}?)\s*\]{1,2}/iu', $text_extracted, $m_trig)) {
            $trigger_found = true;
            $GLOBALS['trigger_query'] = trim($m_trig[1] ?? '');
            $buffering     = false;
            $raw_buf = '';   // a fost doar triggerul, nu raspuns
            return false;
        }

        // Am vazut deschiderea dar nu inchiderea: mai asteptam. Daca modelul
        // nu o inchide niciodata, luam ce a scris dupa "cauta" si pornim.
        if (preg_match('/\[{1,2}\s*cauta\b/iu', $text_extracted)) {
            if (strlen($text_extracted) < 200) return;
            if (preg_match('/\[{1,2}\s*cauta\b[\s:,.-]*([^\]\[\n]{0,80})/iu', $text_extracted, $m2)) {
                $GLOBALS['trigger_query'] = trim($m2[1] ?? '');
            }
            $trigger_found = true;
            $buffering     = false;
            $raw_buf = '';
            return false;
        }

        // Destui tokeni fara trigger — flusheaza si continua normal
        if (strlen($text_extracted) >= BUFFER_TEXT_LEN) {
            $buffering = false;
            emit_raw($raw_buf);
            $raw_buf = '';
        }
    };

    $ok = backend_chat_stream($ollama_body, $write_fn);

    // Flusheaza ce a ramas in buffer daca nu s-a gasit trigger
    if ($raw_buf && !$trigger_found) {
        emit_raw($raw_buf);
    }

    if (!$ok && !$trigger_found && !gen_stopped()) {
        out(['error' => 'Eroare la comunicarea cu ' . BACKEND, 'done' => true]);
    }

    return $trigger_found;
}

// ────────────────────────────────────────────────────────
//  FLOW PRINCIPAL
// ────────────────────────────────────────────────────────

// 1. RAG context (embeddings merg mereu prin Ollama, indiferent de backend-ul de chat)
if (!empty($in['rag']) && $question !== '') {
    $chunks = query_rag($question, 4);
    if ($chunks) {
        out(['status' => 'rag', 'chunks' => count($chunks)]);
        $ctx  = "Informatii din documentele tale locale:\n\n";
        foreach ($chunks as $i => $ch) {
            $src  = !empty($ch['source']) ? " [sursa: {$ch['source']}]" : '';
            $ctx .= ($i + 1) . ". {$ch['content']}{$src}\n\n";
        }
        $ctx .= "Foloseste informatiile de mai sus daca sunt relevante. Daca nu, ignora-le.";
        array_splice($messages, count($messages) - 1, 0, [
            ['role' => 'system', 'content' => $ctx]
        ]);
    } else {
        out(['status' => 'rag', 'chunks' => 0]);
    }
}

// 2. Web search — daca e activat si triggerul keyword e indeplinit
$web_searched = false;
$social       = $question !== '' && is_social($question);
if (!empty($in['search']) && $question !== '' && !$social && needs_search($question)) {
    inject_web_context($messages, $question, true, $search_n);
    $web_searched = true;
} elseif (empty($in['rag'])) {
    out(['status' => 'direct']);
}

// 3. Stream catre backend
//    Daca nu am cautat deja pe net, activam detectia triggerului [[CAUTA]]
// Detectam MEREU: altfel, cu butonul Web stins, textul "[[CAUTA ...]]"
// ajunge direct pe ecran ca si cum ar fi raspunsul modelului.
// Detectam si dupa o cautare: unele modele (ex. llama3:8b) scriu [[CAUTA]]
// chiar daca au primit deja rezultatele; fara detectie ajungea pe ecran.
$detect = $question !== '';
$opts   = $in['options'] ?? [];

$trigger_fired = stream_to_backend($messages, (array)$opts, $detect);

// 4. Daca modelul a cerut cautare — facem search si reincercam
$NOTE_HAVE_RESULTS = "Rezultatele cautarii web sunt deja mai sus. Raspunde ACUM direct la intrebare "
                   . "folosindu-le. Nu scrie [[CAUTA]] si nu cere alta cautare.";

if ($trigger_fired && !gen_stopped()) {
    $cerut = trim((string)($GLOBALS['trigger_query'] ?? ''));

    if ($web_searched) {
        answer_without_search($messages, (array)$opts, $NOTE_HAVE_RESULTS);
    } elseif ($social) {
        answer_without_search($messages, (array)$opts,
            "Mesajul utilizatorului este doar conversatie (salut, small talk). Raspunde natural "
          . "si scurt, in romana, fara cautare pe internet si fara [[CAUTA]].");
    } elseif (empty($in['search'])) {
        // Butonul Web e stins. NU facem al doilea apel la model: cu llama.cpp
        // si un chat_template strict pe alternanta user/assistant, un mesaj
        // de system adaugat acum incurca modelul mai rau decat problema.
        // Spunem utilizatorului ce s-a intamplat si ne oprim curat.
        out(['status' => 'search_off', 'query' => $cerut !== '' ? $cerut : $question]);
        out(['message' => ['content' =>
            "Pentru asta am nevoie de internet, dar căutarea web e oprită.\n\n"
          . "Aprinde butonul **🔍 Web** de sub caseta de scris și întreabă din nou."
        ]]);
    } else {
        // Folosim ce a cerut MODELUL, daca a cerut ceva concret: el a citit
        // toata conversatia, iar intrebarea bruta poate fi "si la noi?",
        // care fara context nu produce nicio cautare utila.
        // Daca modelul a scris deja ce sa caute ([[CAUTA: ...]]), nu-l mai intrebam o data
        $tinta = $cerut !== '' ? $cerut : $question;
        out(['status' => 'search_auto', 'query' => $tinta]);
        inject_web_context($messages, $tinta, true, $search_n, $cerut === '');
        if (stream_to_backend($messages, (array)$opts, true)) {
            answer_without_search($messages, (array)$opts, $NOTE_HAVE_RESULTS);
        }
    }
}
