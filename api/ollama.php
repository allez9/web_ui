<?php
/**
 * Proxy Ollama / llama.cpp → browser
 * Pune fisierul in /root/Desktop/asistent/api/ollama.php
 *
 * Backend-ul activ (Ollama sau llama-server) se alege in llm_backend.php,
 * prin constanta BACKEND (sau variabila de mediu LLM_BACKEND).
 */

require __DIR__ . '/llm_backend.php';

// CORS (permite cereri din acelasi host)
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

$action = $_GET['action'] ?? '';

switch ($action) {

    // ── Ping ─────────────────────────────────────────
    case 'ping':
        if (backend_ping()) {
            http_response_code(200);
            echo json_encode(['status' => 'ok', 'backend' => BACKEND]);
        } else {
            http_response_code(503);
            echo json_encode(['error' => BACKEND . ' offline']);
        }
        break;

    // ── Lista modele ──────────────────────────────────
    case 'models':
        header('Content-Type: application/json');
        try {
            echo json_encode(backend_list_models(), JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            http_response_code(503);
            echo json_encode(['error' => $e->getMessage(), 'models' => []]);
        }
        break;

    // ── Chat cu streaming ─────────────────────────────
    case 'chat':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'POST required']);
            exit;
        }

        $body = file_get_contents('php://input');
        if (!$body) {
            http_response_code(400);
            echo json_encode(['error' => 'Empty body']);
            exit;
        }

        $decoded = json_decode($body, true);
        if (!$decoded || !isset($decoded['model'])) {
            http_response_code(400);
            echo json_encode(['error' => 'model field required']);
            exit;
        }
        $stream = $decoded['stream'] ?? true;

        if ($stream) {
            // ── Mod streaming (raspuns normal chat) ──
            header('Content-Type: application/x-ndjson');
            header('X-Accel-Buffering: no');
            header('Cache-Control: no-cache');

            if (ob_get_level()) ob_end_flush();
            flush();

            $ok = backend_chat_stream($decoded, function ($chunk) {
                echo $chunk;
                flush();
            });

            if (!$ok) {
                echo "\n" . json_encode(['error' => 'Eroare la comunicarea cu ' . BACKEND, 'done' => true]);
                flush();
            }
        } else {
            // ── Mod non-streaming (tool calling — primul apel) ──
            // Doar backend-ul Ollama suporta nativ asta; pentru llama_cpp
            // adunam tot continutul din stream si il reimpachetam o singura data.
            header('Content-Type: application/json');

            if (BACKEND === 'ollama') {
                $ch = curl_init('http://127.0.0.1:11434/api/chat');
                curl_setopt_array($ch, [
                    CURLOPT_POST           => true,
                    CURLOPT_POSTFIELDS     => $body,
                    CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
                    CURLOPT_TIMEOUT        => 60,
                    CURLOPT_RETURNTRANSFER => true,
                ]);
                $res = curl_exec($ch);
                $err = curl_error($ch);
                curl_close($ch);

                if ($err) {
                    http_response_code(503);
                    echo json_encode(['error' => $err]);
                } else {
                    echo $res;
                }
            } else {
                $full = '';
                backend_chat_stream($decoded, function ($chunk) use (&$full) {
                    foreach (explode("\n", $chunk) as $line) {
                        $line = trim($line);
                        if (!$line) continue;
                        $j = json_decode($line, true);
                        if ($j && isset($j['message']['content'])) {
                            $full .= $j['message']['content'];
                        }
                    }
                });
                echo json_encode(['message' => ['role' => 'assistant', 'content' => $full]], JSON_UNESCAPED_UNICODE);
            }
        }
        break;

    // ── Generate (completare simpla) ──────────────────
    // Disponibil doar pe backend Ollama (llama-server nu are /api/generate).
    case 'generate':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405); exit;
        }
        if (BACKEND !== 'ollama') {
            http_response_code(501);
            echo json_encode(['error' => '/api/generate nu e disponibil pe backend-ul llama_cpp']);
            exit;
        }
        $body = file_get_contents('php://input');
        $decoded = json_decode($body, true);
        if (!$decoded) { http_response_code(400); exit; }
        $decoded['stream'] = true;
        $body = json_encode($decoded);

        header('Content-Type: application/x-ndjson');
        header('X-Accel-Buffering: no');
        header('Cache-Control: no-cache');
        if (ob_get_level()) ob_end_flush();
        flush();

        $ch = curl_init('http://127.0.0.1:11434/api/generate');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_TIMEOUT        => 300,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_WRITEFUNCTION  => function ($ch, $data) {
                echo $data;
                flush();
                return strlen($data);
            },
        ]);
        curl_exec($ch);
        curl_close($ch);
        break;

    default:
        http_response_code(400);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Unknown action: ' . htmlspecialchars($action)]);
}
