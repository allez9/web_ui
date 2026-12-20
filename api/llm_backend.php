<?php
/**
 * Adaptor: traduce intre API-ul Ollama si API-ul OpenAI-compatible
 * al llama-server (llama.cpp), ca web UI-ul sa poata folosi oricare
 * fara sa schimbi index.html.
 *
 * Schimba BACKEND intre 'ollama' si 'llama_cpp' dupa ce ai pornit.
 */

define('BACKEND', getenv('LLM_BACKEND') ?: 'ollama');   // 'ollama' sau 'llama_cpp'

define('OLLAMA_URL',   'http://127.0.0.1:11434');
define('LLAMACPP_URL', 'http://127.0.0.1:8081');  // portul tau de llama-server (443434 nu e port valid!)

function backend_base(): string {
    return BACKEND === 'llama_cpp' ? LLAMACPP_URL : OLLAMA_URL;
}

/** Lista modele normalizata la forma Ollama: {models:[{name:...}]} */
function backend_list_models(): array {
    if (BACKEND === 'ollama') {
        $ch = curl_init(backend_base() . '/api/tags');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5]);
        $res = curl_exec($ch);
        curl_close($ch);
        $data = json_decode((string)$res, true);
        return $data ?: ['models' => []];
    }

    // llama_cpp: /v1/models -> {data:[{id:"..."}]}
    $ch = curl_init(backend_base() . '/v1/models');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5]);
    $res = curl_exec($ch);
    curl_close($ch);
    $data = json_decode((string)$res, true);
    $models = [];
    foreach (($data['data'] ?? []) as $m) {
        $models[] = ['name' => $m['id'] ?? 'model'];
    }
    // llama-server de obicei raporteaza un singur "model" generic;
    // daca lista vine goala, punem un fallback ca sa nu ramana dropdown-ul vid
    if (!$models) {
        $models[] = ['name' => 'llama-server'];
    }
    return ['models' => $models];
}

/** Ping simplu: true daca backend-ul curent raspunde */
function backend_ping(): bool {
    $url = BACKEND === 'ollama' ? backend_base() . '/api/tags' : backend_base() . '/v1/models';
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 3]);
    curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    return !$err && $code === 200;
}

/**
 * Streameaza chat catre backend, normalizand totul la NDJSON stil Ollama:
 *   fiecare linie trimisa catre client: {"message":{"content":"..."}}\n
 *
 * $ollama_body = ['model'=>.., 'messages'=>[...], 'options'=>[...]]
 * $write_fn($ndjson_chunk) e apelat pentru fiecare bucata gata de trimis spre browser.
 * Returneaza true daca nu a fost eroare de curl (altfel decat abort voit).
 */
/**
 * Apel scurt, fara streaming: intoarce tot textul generat (sau '' la eroare).
 * Folosit ca modelul sa scrie interogarea de cautare inainte de raspuns.
 */
function backend_chat_once(array $ollama_body, int $timeout = 60): string {
    $opts = $ollama_body['options'] ?? [];
    if (BACKEND === 'ollama') {
        $url  = backend_base() . '/api/chat';
        $body = [
            'model'    => $ollama_body['model'],
            'messages' => $ollama_body['messages'],
            'stream'   => false,
            'options'  => $opts ? (object)$opts : new stdClass(),
        ];
    } else {
        $url  = backend_base() . '/v1/chat/completions';
        $body = [
            'model'       => $ollama_body['model'],
            'messages'    => $ollama_body['messages'],
            'stream'      => false,
            'temperature' => $opts['temperature'] ?? 0,
            'max_tokens'  => $opts['num_predict'] ?? 40,
        ];
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($body, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
    ]);
    $res = curl_exec($ch);
    curl_close($ch);
    $j = json_decode((string)$res, true);
    if (BACKEND === 'ollama') return (string)($j['message']['content'] ?? '');
    return (string)($j['choices'][0]['message']['content'] ?? '');
}

function backend_chat_stream(array $ollama_body, callable $write_fn): bool {

    if (BACKEND === 'ollama') {
        $body = json_encode([
            'model'    => $ollama_body['model'],
            'messages' => $ollama_body['messages'],
            'stream'   => true,
            'options'  => $ollama_body['options'] ?? new stdClass(),
        ], JSON_UNESCAPED_UNICODE);

        $ch = curl_init(backend_base() . '/api/chat');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_TIMEOUT        => 300,
            CURLOPT_WRITEFUNCTION  => function ($ch, $chunk) use ($write_fn) {
                // $write_fn intoarce false => oprim generarea (abort curl, errno 23)
                if ($write_fn($chunk) === false) return 0;
                return strlen($chunk);
            },
        ]);
        curl_exec($ch);
        $err = curl_error($ch);
        $errno = curl_errno($ch);
        curl_close($ch);
        // CURLE_WRITE_ERROR (23) e normal cand apelantul intrerupe voit streaming-ul
        return !$err || $errno === 23;
    }

    // ── llama_cpp: /v1/chat/completions (raspuns SSE) → NDJSON stil Ollama ──
    $opts = $ollama_body['options'] ?? [];
    $body = json_encode([
        'model'       => $ollama_body['model'],
        'messages'    => $ollama_body['messages'],
        'stream'      => true,
        'temperature' => $opts['temperature'] ?? 0.7,
        'max_tokens'  => $opts['num_predict'] ?? 1024,
    ], JSON_UNESCAPED_UNICODE);

    $sse_buf = '';
    $ch = curl_init(backend_base() . '/v1/chat/completions');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $body,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_TIMEOUT        => 300,
        CURLOPT_WRITEFUNCTION  => function ($ch, $chunk) use ($write_fn, &$sse_buf) {
            $sse_buf .= $chunk;
            // SSE vine ca linii "data: {...}\n\n"
            while (($pos = strpos($sse_buf, "\n")) !== false) {
                $line    = trim(substr($sse_buf, 0, $pos));
                $sse_buf = substr($sse_buf, $pos + 1);

                if ($line === '' || $line === 'data: [DONE]') continue;
                if (strpos($line, 'data: ') !== 0) continue;

                $json = json_decode(substr($line, 6), true);
                if (!$json) continue;

                $delta = $json['choices'][0]['delta']['content'] ?? '';
                if ($delta !== '') {
                    if ($write_fn(json_encode(['message' => ['content' => $delta]], JSON_UNESCAPED_UNICODE) . "\n") === false) return 0;
                }
            }
            return strlen($chunk);
        },
    ]);
    curl_exec($ch);
    $err   = curl_error($ch);
    $errno = curl_errno($ch);
    curl_close($ch);
    return !$err || $errno === 23;
}
