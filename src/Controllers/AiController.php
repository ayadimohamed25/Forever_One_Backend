<?php
namespace App\Controllers;
use App\Services\LocalAnswerService;
use App\Config\Database;

use App\Repositories\AiContextRepository;
use App\Repositories\AiConversationRepository;
use App\Services\AuditService;
use App\Services\GeminiService;

class AiController extends BaseController {
    public function chat(): void {
        header('Content-Type: application/json');
        $claims = $this->authorize('use_ai');
        $data = $this->getJsonBody();

        $question = trim($data['question'] ?? '');
        if ($question === '') {
            http_response_code(422);
            echo json_encode(['error' => 'MISSING_FIELDS']);
            return;
        }

        $locale = in_array($data['locale'] ?? 'en', ['en', 'fr'], true) ? $data['locale'] : 'en';
        $context = (new AiContextRepository())->buildContext($claims['tenant_id'], $locale, $claims['role'] ?? '');

        // AI_FORCE_FALLBACK=1 in .env exercises the offline path without
        // waiting for a real quota error. Leave it off outside testing.
        $forced = filter_var($_ENV['AI_FORCE_FALLBACK'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $result = $forced
            ? ['ok' => false, 'code' => 'AI_QUOTA', 'detail' => 'forced by AI_FORCE_FALLBACK']
            : (new GeminiService())->ask($context, $question);

        $source = 'ai';

        if (!$result['ok']) {
            // Whatever went wrong (quota, busy model, network, key), the user
            // still gets an answer built from their own data, never an error.
            $result = [
                'ok' => true,
                'text' => (new LocalAnswerService())->answer($claims['tenant_id'], $question, $locale, $claims['role'] ?? ''),
            ];
            $source = 'local';
        }

        $conversation = (new AiConversationRepository())->create(
            $claims['tenant_id'], $claims['user_id'], $question, $result['text']
        );
        $conversation['created_at'] = date('Y-m-d H:i:s');
        $conversation['source'] = $source;

        // Stored too, so the pill is still there when the history reloads.
        if ($source === 'local') {
            $stmt = Database::connect()->prepare('UPDATE ai_conversations SET source = ? WHERE id = ?');
            $stmt->execute([$source, $conversation['id']]);
        }

        AuditService::log(
            $claims['tenant_id'], $claims['user_id'], 'ai_query',
            'ai_conversation', $conversation['id'],
            ['question' => $question, 'source' => $source]
        );

        echo json_encode($conversation);
    }

    public function history(): void {
        header('Content-Type: application/json');
        $claims = $this->authorize('use_ai');
        // An answer can hold figures only its asker's role may see, so everyone
        // but the admin gets their own conversations back, not the company's.
        $onlyUser = ($claims['role'] ?? '') === 'admin' ? null : $claims['user_id'];
        echo json_encode((new AiConversationRepository())->findAllByTenant($claims['tenant_id'], $onlyUser));
    }

    /// Exactly what the AI receives — to verify the figures.
    public function context(): void {
        $claims = $this->authorize('use_ai');
        $locale = ($_GET['locale'] ?? 'en') === 'fr' ? 'fr' : 'en';

        header('Content-Type: text/plain; charset=utf-8');
        echo (new AiContextRepository())->buildContext($claims['tenant_id'], $locale, $claims['role'] ?? '');
    }

    /// Why the AI is failing: key, model, HTTP status.
    public function health(): void {
        header('Content-Type: application/json');
        $this->authorize('manage_users'); // admin only: shows the key and model status
        echo json_encode((new GeminiService())->health(), JSON_PRETTY_PRINT);
    }
}