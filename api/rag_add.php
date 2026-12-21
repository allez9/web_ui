<?php
/**
 * Adauga continut nou in RAG (text direct sau URL fetched).
 * POST JSON: { type: 'text', content: '...', title: '...', overwrite?: bool }
 *         or { type: 'url',  url: 'http://...' }
 * Raspunde JSON: { ok, file?, title?, chunks?, log?, error? }
 */
define('PYTHON_BIN',  '/my/opt/python/bin/python3');
define('SCRIPTS_DIR', __DIR__);
define('DOCS_FOLDER', '/var/www/asistent/docs');

header('Content-Type: application/json; charset=utf-8');

$in = json_decode(file_get_contents('php://input'), true);
if (!$in) { echo json_encode(['ok'=>false,'error'=>'JSON invalid']); exit; }

$type = $in['type'] ?? '';

// ── Asigura-te ca folderul docs/ exista ──────────────
if (!is_dir(DOCS_FOLDER)) {
    if (!@mkdir(DOCS_FOLDER, 0755, true)) {
        echo json_encode(['ok'=>false,'error'=>'Nu pot crea ' . DOCS_FOLDER . ' (permisiuni)']);
        exit;
    }
}
if (!is_writable(DOCS_FOLDER)) {
    echo json_encode(['ok'=>false,'error'=>'Folderul ' . DOCS_FOLDER . ' nu e writable pentru ' . get_current_user()]);
    exit;
}

// ── Utilitar: ruleaza rag_index.py si returneaza log + numar chunks ──
function run_index(): array {
    $python = PYTHON_BIN;
    if (!file_exists($python)) $python = 'python3';
    $script = SCRIPTS_DIR . '/rag_index.py';
    if (!file_exists($script)) {
        return ['log' => 'rag_index.py lipseste la ' . $script, 'chunks' => null];
    }
    $cmd = $python . ' ' . escapeshellarg($script) . ' 2>&1';
    $log = (string) shell_exec($cmd);

    // Extrage numarul de chunk-uri noi din linia "TOTAL: N chunk-uri noi"
    $chunks = null;
    if (preg_match('/TOTAL:\s*(\d+)\s*chunk-uri\s*noi/u', $log, $m)) {
        $chunks = (int)$m[1];
    } elseif (preg_match('/(\d+)\s*chunk-uri\s*noi/u', $log, $m)) {
        // fallback pentru versiunea veche a script-ului
        $chunks = (int)$m[1];
    }
    return ['log' => $log, 'chunks' => $chunks];
}

function safe_name(string $raw): string {
    $safe = preg_replace('/[^a-zA-Z0-9_-]/', '_', $raw);
    $safe = preg_replace('/_+/', '_', $safe);
    $safe = trim($safe, '_');
    return $safe ?: 'nota';
}

// ── TEXT ─────────────────────────────────────────────
if ($type === 'text') {
    $content = trim($in['content'] ?? '');
    if (!$content) { echo json_encode(['ok'=>false,'error'=>'Continut gol']); exit; }

    $raw_title = trim($in['title'] ?? '');
    $has_title = $raw_title !== '';
    if (!$has_title) {
        $raw_title = 'nota_' . date('Ymd_His');
    }
    $base  = safe_name($raw_title);
    $fname = DOCS_FOLDER . '/' . $base . '.txt';

    // Daca utilizatorul a dat titlu si fisierul exista deja cu acelasi conținut → nimic de facut
    if (file_exists($fname)) {
        $existing = @file_get_contents($fname);
        if ($existing !== false && trim($existing) === $content) {
            echo json_encode([
                'ok'      => true,
                'file'    => basename($fname),
                'chunks'  => 0,
                'message' => 'Fisierul exista deja cu acelasi continut — nu se schimba nimic.',
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
        // Altfel: continutul difera → suprascriem (indexer va detecta prin mtime si re-indexeaza)
    }

    if (@file_put_contents($fname, $content) === false) {
        echo json_encode(['ok'=>false,'error'=>'Nu pot scrie ' . $fname]);
        exit;
    }
    // Forteaza update mtime chiar daca continutul e identic byte-la-byte (defensive)
    @touch($fname);

    $idx = run_index();

    echo json_encode([
        'ok'     => true,
        'file'   => basename($fname),
        'chunks' => $idx['chunks'],
        'log'    => $idx['log'],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// ── URL ──────────────────────────────────────────────
if ($type === 'url') {
    $url = trim($in['url'] ?? '');
    if (!$url) { echo json_encode(['ok'=>false,'error'=>'URL gol']); exit; }

    $python = PYTHON_BIN;
    if (!file_exists($python)) $python = 'python3';
    $script = SCRIPTS_DIR . '/rag_fetch_url.py';

    if (!file_exists($script)) {
        echo json_encode(['ok'=>false,'error'=>'rag_fetch_url.py lipseste']); exit;
    }

    $cmd  = $python . ' ' . escapeshellarg($script)
          . ' ' . escapeshellarg($url)
          . ' ' . escapeshellarg(DOCS_FOLDER)
          . ' 2>&1';
    $out  = shell_exec($cmd);
    $res  = json_decode((string)$out, true);

    if (!$res || empty($res['ok'])) {
        echo json_encode([
            'ok'    => false,
            // Eroarea reala a scriptului Python (ultimele randuri), nu doar "Fetch esuat"
            'error' => ($res['error'] ?? ('Fetch esuat: ' . mb_substr(trim((string)$out), -400))),
            'raw'   => $out,
        ]);
        exit;
    }

    // Forteaza update mtime pe fisierul descarcat (in caz de re-fetch acelasi URL)
    @touch(DOCS_FOLDER . '/' . $res['file']);

    $idx = run_index();

    echo json_encode([
        'ok'     => true,
        'file'   => $res['file'],
        'title'  => $res['title'] ?? '',
        'chunks' => $idx['chunks'],
        'log'    => $idx['log'],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

echo json_encode(['ok'=>false,'error'=>'type necunoscut: ' . $type]);
