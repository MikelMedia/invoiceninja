<?php

namespace App\MikelMedia\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TelegramNotifierService
{
    public function isConfigured(): bool
    {
        return (bool) config('mikel_media.telegram.enabled', true)
            && trim((string) config('mikel_media.telegram.bot_token', '')) !== ''
            && trim((string) config('mikel_media.telegram.chat_id', '')) !== '';
    }

    /**
     * Send an HTML-formatted alert to Mikel's Telegram chat (with optional inline URL buttons).
     * Never throws so webhook/billing flows remain resilient even if Telegram is unreachable.
     *
     * @param array<int, array{text:string, url:string}>|null $buttons
     */
    public function send(string $htmlMessage, ?array $buttons = null): bool
    {
        if (!$this->isConfigured()) {
            return false;
        }

        $token = trim((string) config('mikel_media.telegram.bot_token'));
        $chatId = trim((string) config('mikel_media.telegram.chat_id'));

        $payload = [
            'chat_id' => $chatId,
            'text' => $htmlMessage,
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
        ];

        if (!empty($buttons)) {
            $payload['reply_markup'] = [
                'inline_keyboard' => [array_values($buttons)],
            ];
        }

        try {
            $resp = Http::timeout(8)
                ->acceptJson()
                ->post("https://api.telegram.org/bot{$token}/sendMessage", $payload);

            if (!$resp->successful()) {
                Log::warning('[MikelMedia Telegram] API returned non-2xx', [
                    'status' => $resp->status(),
                    'body' => substr($resp->body(), 0, 240),
                ]);
                return false;
            }

            return true;
        } catch (\Throwable $e) {
            Log::warning('[MikelMedia Telegram] Failed to send alert', ['error' => $e->getMessage()]);
            return false;
        }
    }

    public static function esc(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
