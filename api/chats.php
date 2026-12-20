<?php
/**
 * Persistenta conversatii ca fisiere JSON in /db/
 *
 * GET              → lista toate conversatiile [ {id, title, updated} ]
 * GET  ?id=<id>    → o conversatie completa cu mesaje
 * POST {id, title, messages, created} → salveaza
 * DELETE ?id=<id>  → sterge fisierul
 */

define('DB_DIR', __DIR__ . '/../db');

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

// Asigura ca folderul db/ exista
if (!is_dir(DB_DIR)) mkdir(DB_DIR, 0755, true);

function safe_id(string $id): string {
    // Permite doar cifre (timestamp-uri JS) si litere simple
    return preg_replace('/[^a-zA-Z0-9_-]/', '', $id);
}
function chat_path(string $id): string {
    return DB_DIR . '/' . safe_id($id) . '.json';
}

$method = $_SERVER['REQUEST_METHOD'];

// ── GET ──────────────────────────────────────────────
if ($method === 'GET') {
    $id = trim($_GET['id'] ?? '');

    if ($id !== '') {
        $path = chat_path($id);
        if (!file_exists($path)) { http_response_code(404); echo json_encode(['error'=>'not found']); exit; }
        echo file_get_contents($path);
        exit;
    }

    // Lista toate: citeste doar id+title+updated fara mesaje
    $files = glob(DB_DIR . '/*.json') ?: [];
    $list  = [];
    foreach ($files as $f) {
        $data = json_decode(file_get_contents($f), true);
        if (!$data) continue;
        $list[] = [
            'id'      => $data['id']      ?? '',
            'title'   => $data['title']   ?? 'Conversatie',
            'created' => $data['created'] ?? 0,
            'updated' => $data['updated'] ?? filemtime($f) * 1000,
        ];
    }
    usort($list, fn($a,$b) => $b['updated'] - $a['updated']);
    echo json_encode($list, JSON_UNESCAPED_UNICODE);
    exit;
}

// ── POST ─────────────────────────────────────────────
if ($method === 'POST') {
    $in = json_decode(file_get_contents('php://input'), true);
    if (!$in || empty($in['id'])) { http_response_code(400); echo json_encode(['error'=>'id required']); exit; }

    $in['updated'] = (int)(microtime(true) * 1000);
    file_put_contents(chat_path($in['id']), json_encode($in, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    echo json_encode(['ok' => true]);
    exit;
}

// ── DELETE ────────────────────────────────────────────
if ($method === 'DELETE') {
    $id   = trim($_GET['id'] ?? '');
    $path = chat_path($id);
    if ($id && file_exists($path)) unlink($path);
    echo json_encode(['ok' => true]);
    exit;
}

http_response_code(405);
echo json_encode(['error' => 'method not allowed']);
