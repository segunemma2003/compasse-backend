<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp message through the school's WhatsApp Business account (Meta WhatsApp Cloud API).
 * Settings → Integrations → WhatsApp: access token, phone number ID and, for messages the school
 * starts (clock-in alerts), an approved template whose body has one variable, e.g.
 * "{{1}}" or "Compasse update: {{1}}". Without a template WhatsApp only delivers to parents who
 * messaged the school's number in the last 24 hours.
 */
class SendWhatsAppJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public array $backoff = [30, 120, 300];
    public int $timeout = 60;

    public function __construct(
        public readonly string $to,
        public readonly string $message,
    ) {}

    /** @return array{token: ?string, phone_id: ?string, template: ?string, lang: string} */
    /**
     * WhatsApp is Compasse's account for every school, set by the super admin (Platform settings),
     * like SMS — schools do not enter WhatsApp credentials.
     */
    public static function settings(): array
    {
        $p = fn ($k) => ($x = trim((string) \App\Support\PlatformSettings::get($k))) === '' ? null : $x;

        return ['token' => $p('whatsapp_token'), 'phone_id' => $p('whatsapp_phone_number_id'),
            'template' => $p('whatsapp_template'), 'lang' => $p('whatsapp_template_lang') ?? 'en'];
    }

    /** Send one message; null when Meta accepted it, otherwise Meta's reason. */
    public static function sendNow(array $s, string $to, string $message): ?array
    {
        $payload = $s['template']
            ? ['messaging_product' => 'whatsapp', 'to' => SendSMSJob::normaliseNumber($to), 'type' => 'template', 'template' => [
                'name' => $s['template'], 'language' => ['code' => $s['lang']],
                'components' => [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => $message]]]],
            ]]
            : ['messaging_product' => 'whatsapp', 'to' => SendSMSJob::normaliseNumber($to), 'type' => 'text', 'text' => ['body' => $message]];
        $response = Http::withToken($s['token'])->acceptJson()->timeout(20)
            ->post('https://graph.facebook.com/v21.0/' . rawurlencode($s['phone_id']) . '/messages', $payload);
        if ($response->successful()) {
            return null;
        }

        return ['status' => $response->status(), 'retry' => ! $response->clientError() || $response->status() === 429,
            'message' => 'WhatsApp: ' . $response->status() . ' ' . mb_substr((string) ($response->json('error.message') ?? $response->body()), 0, 300)];
    }

    public static function isConfigured(): bool
    {
        $s = self::settings();

        return (bool) ($s['token'] && $s['phone_id']);
    }

    public function handle(): void
    {
        $s = self::settings();
        if (! $s['token'] || ! $s['phone_id']) {
            $this->failNow(new \RuntimeException('WhatsApp is not set up (Super admin → Platform settings → WhatsApp).'));

            return;
        }
        $err = self::sendNow($s, $this->to, $this->message);
        if ($err) {
            // 4xx (bad token, unknown template, number not on WhatsApp) will not fix itself.
            if (! $err['retry']) {
                $this->failNow(new \RuntimeException($err['message']));

                return;
            }
            throw new \RuntimeException($err['message']);
        }
        SendSMSJob::record('whatsapp', $this->to, $this->message, null, 'whatsapp', 'sent');
    }

    /** No retries; outside a queue (called directly) the error is thrown to the caller. */
    private function failNow(\Throwable $e): void
    {
        if (! $this->job) {
            throw $e;
        }
        $this->fail($e);
    }

    public function failed(\Throwable $e): void
    {
        Log::warning('SendWhatsAppJob failed', ['to' => $this->to, 'error' => $e->getMessage()]);
        SendSMSJob::record('whatsapp', $this->to, $this->message, null, 'whatsapp', 'failed', $e->getMessage());
    }
}
