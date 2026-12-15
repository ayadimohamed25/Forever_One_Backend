<?php
namespace App\Services;

/// Talks to Google Gemini. Returns a structured result instead of a canned
/// sentence, so the app can tell the user what actually went wrong — in their
/// own language — and offer a retry instead of a dead end.
class GeminiService {
    /// Tried in order after the configured one. A retired model answers 404,
    /// which used to look exactly like "the service is down".
    /// Tested 2026-12-15 with curl and the real data context: 3.1 Flash-Lite
    /// answers in about 1.2 s with a clean answer; 3 Flash preview "thinks" for
    /// 9 s by default (2 s with minimal thinking, but its answers add unrelated
    /// disclaimers), 3.5 Flash-Lite is the slow last resort. gemini-3.8 / 3.7 / 3.6 / 3.5 Flash accept the request and
    /// then hang for 30 s+ (that was the "AI timed out"); 2.5 models are gone
    /// (404); the Pro models have a free quota of 0.
    private const FALLBACK_MODELS = [
        'gemini-3.1-flash-lite',
        'gemini-3-flash-preview',
        'gemini-3.5-flash-lite',
    ];

    /// Total time spent on Gemini before the local answer takes over.
    private const BUDGET_SECONDS = 10.0;

    private string $apiKey;
    private string $model;

    public function __construct() {
        $this->apiKey = trim($_ENV['GEMINI_API_KEY'] ?? '');
        $this->model = trim($_ENV['GEMINI_MODEL'] ?? '') ?: self::FALLBACK_MODELS[0];
    }

    /// ['ok' => true, 'text' => …] or ['ok' => false, 'code' => …, 'detail' => …]
    public function ask(string $systemContext, string $question): array {
        if ($this->apiKey === '') {
            return $this->failure('AI_NO_KEY', 'GEMINI_API_KEY is empty in .env');
        }

        $models = array_values(array_unique(array_merge([$this->model], self::FALLBACK_MODELS)));
        $last = null;
        $started = microtime(true);

        foreach ($models as $model) {
            // Past the budget, the local answer is better than more waiting.
            $left = self::BUDGET_SECONDS - (microtime(true) - $started);
            if ($left < 1.5) break;
            $result = $this->call($model, $systemContext, $question, $left);
            if ($result['ok']) return $result;

            // Keep the real reason: the first failure is the one that matters.
            $last ??= $result;

            // A retired, busy or out-of-quota model is worth another candidate
            // (quotas are per model); a bad key or a blocked prompt is not.
            if (!in_array($result['code'], ['AI_MODEL_NOT_FOUND', 'AI_UNAVAILABLE', 'AI_QUOTA', 'AI_NETWORK'], true)) {
                break;
            }
        }

        return $last ?? $this->failure('AI_UNAVAILABLE', 'no model candidates configured');
    }


    /// Diagnosis for /ai/health: is the key set, which model answers, what status.
    public function health(): array {
        $out = [
            'key_present' => $this->apiKey !== '',
            'key_length' => strlen($this->apiKey),
            'configured_model' => $this->model,
            'attempts' => [],
        ];

        if ($this->apiKey === '') {
            $out['status'] = 'AI_NO_KEY';
            return $out;
        }

        $models = array_values(array_unique(array_merge([$this->model], self::FALLBACK_MODELS)));
        foreach ($models as $model) {
            $result = $this->call($model, 'You are a test.', 'Reply with the single word OK.');
            $out['attempts'][] = [
                'model' => $model,
                'ok' => $result['ok'],
                'code' => $result['ok'] ? 'OK' : $result['code'],
                'detail' => $result['ok'] ? substr($result['text'], 0, 40) : $result['detail'],
            ];
            if ($result['ok']) {
                $out['status'] = 'OK';
                $out['working_model'] = $model;
                return $out;
            }
        }

        $out['status'] = 'FAILED';
        return $out;
    }

    private function call(string $model, string $context, string $question, float $timeout = 25.0): array {
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/'
            . rawurlencode($model) . ':generateContent?key=' . urlencode($this->apiKey);

        $payload = [
            'contents' => [[
                'parts' => [['text' => $context . "\n\n=== QUESTION ===\n" . $question]],
            ]],
            // Low temperature: factual answers grounded in the data.
            'generationConfig' => ['temperature' => 0.2],
        ];
        // Gemini 3 Flash spends seconds "thinking" by default: keep it short.
        if ($model === 'gemini-3-flash-preview') {
            $payload['generationConfig']['thinkingConfig'] = ['thinkingLevel' => 'minimal'];
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_TIMEOUT_MS => (int) ($timeout * 1000),
            CURLOPT_CONNECTTIMEOUT_MS => (int) min(4000, $timeout * 1000),
        ]);
        // XAMPP's curl re-reads its large certificate file on every request
        // (~0.35 s). On Windows, check against the system store instead;
        // certificates are still verified. Elsewhere the default is kept.
        if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA')) {
            curl_setopt_array($ch, [
                CURLOPT_SSL_OPTIONS => CURLSSLOPT_NATIVE_CA,
                CURLOPT_CAINFO => null,
                CURLOPT_CAPATH => null,
            ]);
        }

        $response = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            return $this->failure('AI_NETWORK', "curl: $curlError");
        }

        $data = json_decode($response, true);
        $apiMessage = $data['error']['message'] ?? substr((string) $response, 0, 300);

        if ($status !== 200) {
            $code = match (true) {
                $status === 404 => 'AI_MODEL_NOT_FOUND',
                $status === 429 => 'AI_QUOTA',
                $status === 401, $status === 403 => 'AI_NO_KEY',
                // A 400 mentioning the key is a bad key, not a bad request.
                $status === 400 && stripos($apiMessage, 'api key') !== false => 'AI_NO_KEY',
                default => 'AI_UNAVAILABLE',
            };
            return $this->failure($code, "HTTP $status ($model): $apiMessage");
        }

        $text = $data['candidates'][0]['content']['parts'][0]['text'] ?? '';
        if (trim($text) === '') {
            $blocked = $data['promptFeedback']['blockReason'] ?? null;
            return $blocked
                ? $this->failure('AI_BLOCKED', "blocked: $blocked")
                : $this->failure('AI_UNAVAILABLE', 'empty answer from the model');
        }

        return ['ok' => true, 'text' => $text, 'model' => $model];
    }

    private function failure(string $code, string $detail): array {
        $this->log("$code — $detail");
        return ['ok' => false, 'code' => $code, 'detail' => $detail];
    }

    /// Keeps the real reason on disk; the app only ever sees the code.
    private function log(string $line): void {
        $dir = dirname(__DIR__, 2) . '/storage';
        if (!is_dir($dir)) @mkdir($dir, 0777, true);
        @file_put_contents(
            $dir . '/ai.log',
            date('Y-m-d H:i:s') . ' ' . $line . PHP_EOL,
            FILE_APPEND
        );
    }
}