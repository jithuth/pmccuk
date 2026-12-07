<?php

namespace Tests\Feature;

use App\Services\TelegramService;
use Tests\TestCase;

class Phase1SecurityHardeningTest extends TestCase
{
    public function test_telegram_webhook_rejects_missing_or_invalid_secret_token(): void
    {
        config(['services.telegram.webhook_secret' => 'test-secret-token-12345']);

        $payload = [
            'message' => [
                'chat' => ['id' => 123456],
                'from' => ['id' => 123456],
                'text' => '/stats',
            ],
        ];

        $this->postJson('/telegram/webhook', $payload)->assertStatus(403);

        $this->postJson('/telegram/webhook', $payload, [
            'X-Telegram-Bot-Api-Secret-Token' => 'wrong-secret',
        ])->assertStatus(403);
    }

    public function test_telegram_webhook_rejects_unauthorized_chat_or_user(): void
    {
        $secret = TelegramService::getWebhookSecret();

        $payload = [
            'message' => [
                'chat' => ['id' => 999999999],
                'from' => ['id' => 999999999],
                'text' => '/stats',
            ],
        ];

        $this->postJson('/telegram/webhook', $payload, [
            'X-Telegram-Bot-Api-Secret-Token' => $secret,
        ])->assertStatus(403);
    }

    public function test_public_telegram_set_webhook_is_not_accessible(): void
    {
        $response = $this->get('/telegram/set-webhook');
        $this->assertTrue(in_array($response->status(), [302, 401, 403, 404, 405], true));

        $adminRoute = $this->post('/admin/config/telegram/set-webhook');
        $adminRoute->assertStatus(302);
    }

    public function test_public_media_routes_block_path_traversal_and_private_dirs(): void
    {
        $paths = [
            '/img?p=../../.env',
            '/img?p=../logs/laravel.log',
            '/storage/../logs/laravel.log',
            '/media/../../.env',
            '/uploads/../../.env',
            '/storage/event_student_docs/secret.pdf',
            '/storage/sar_exports/export.zip',
        ];

        foreach ($paths as $path) {
            $status = $this->get($path)->status();
            $this->assertTrue(in_array($status, [403, 404], true), "Expected 403 or 404 for {$path}, got {$status}");
        }
    }
}
