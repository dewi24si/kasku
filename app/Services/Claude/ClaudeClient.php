<?php

namespace App\Services\Claude;

use App\Exceptions\ClaudeRequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Throwable;

class ClaudeClient
{
    /**
     * Total percobaan untuk respons 429/529: satu kali kirim + satu kali coba ulang.
     */
    public const MAX_ATTEMPTS = 2;

    /**
     * @param  array<int, array{role: string, content: string|array<int, array<string, mixed>>}>  $messages
     * @param  array<int, array<string, mixed>>  $tools
     */
    public function createMessage(string $system, array $messages, array $tools): ClaudeResponse
    {
        $payload = [
            'model' => config('services.anthropic.model'),
            'max_tokens' => 1024,
            'system' => $system,
            'messages' => $messages,
            'tools' => $tools,
        ];

        for ($attempt = 1; ; $attempt++) {
            $response = $this->send($payload);

            if ($response->successful()) {
                return ClaudeResponse::fromArray($response->json());
            }

            $exception = ClaudeRequestException::fromResponse($response);

            if ($attempt >= self::MAX_ATTEMPTS || ! $exception->isOverloaded()) {
                throw $exception;
            }

            Log::warning('Claude API sibuk, mencoba ulang.', [
                'status' => $exception->status,
                'error_type' => $exception->errorType,
                'attempt' => $attempt,
            ]);

            Sleep::for((int) config('services.anthropic.retry_delay_ms', 1000))->milliseconds();
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function send(array $payload): Response
    {
        try {
            return Http::withHeaders([
                'x-api-key' => config('services.anthropic.key'),
                'anthropic-version' => '2023-06-01',
                'content-type' => 'application/json',
            ])
                ->timeout(30)
                ->post(config('services.anthropic.base_url').'/messages', $payload);
        } catch (Throwable $exception) {
            throw ClaudeRequestException::fromThrowable($exception);
        }
    }
}
