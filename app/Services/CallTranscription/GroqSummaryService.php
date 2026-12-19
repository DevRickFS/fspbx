<?php

namespace App\Services\CallTranscription;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use RuntimeException;
use Throwable;

class GroqSummaryService
{
    private string $apiKey;
    private string $baseUrl;
    private string $model;
    private int $maxChars;
    private int $timeout;
    private int $maxOutputTokens;
    private string $reasoningEffort;
    private int $summaryRpm;
    private string $summaryLanguage;

    /** @var callable */
    private $throttle;

    public function __construct(
        array $conn,
        private GroqSummaryLimiter $limiter,
        ?callable $throttle = null,
    ) {
        $this->apiKey = (string) ($conn['api_key'] ?? '');

        if ($this->apiKey === '') {
            throw new RuntimeException('Groq API key is not configured.');
        }

        $this->baseUrl = rtrim((string) ($conn['base_url'] ?? 'https://api.groq.com/openai/v1'), '/');
        $this->model = (string) ($conn['summary_model'] ?? 'openai/gpt-oss-20b');
        $this->maxChars = max(1, (int) ($conn['summary_max_chars'] ?? 12000));
        $this->timeout = max(1, (int) ($conn['summary_timeout'] ?? 30));
        $this->maxOutputTokens = max(1, (int) ($conn['summary_max_output_tokens'] ?? 1024));
        $this->reasoningEffort = trim((string) ($conn['summary_reasoning_effort'] ?? ''));
        $this->summaryRpm = max(1, (int) ($conn['summary_rpm'] ?? 20));
        $this->summaryLanguage = $this->sanitizeLanguage($conn['summary_language'] ?? null);

        $summaryRpm = $this->summaryRpm;
        $this->throttle = $throttle !== null
            ? \Closure::fromCallable($throttle)
            : static function (callable $callback) use ($summaryRpm) {
                return Redis::throttle('groq-summary')
                    ->allow($summaryRpm)
                    ->every(60)
                    ->block(10)
                    ->then($callback, static function (): void {
                        throw new GroqRateLimitedException(60);
                    });
            };
    }

    public function summarize(array $utterances): array
    {
        $lines = [];

        foreach ($utterances as $utterance) {
            if (! is_array($utterance)) {
                continue;
            }

            $speaker = trim((string) ($utterance['speaker'] ?? ''));
            $text = trim((string) ($utterance['text'] ?? ''));

            if ($speaker === '' || $text === '') {
                continue;
            }

            $lines[] = $speaker . ': ' . $text;
        }

        $lineCount = count($lines);

        if ($lineCount === 0) {
            $this->logOutcome(0, 0, 'failed', 'no_utterances');

            return $this->failed('no_utterances', 'No utterances available for summarization.');
        }

        [$lines, $charsOmitted] = $this->truncateLines($lines);

        if ($this->limiter->isExhausted()) {
            $this->logOutcome($lineCount, $charsOmitted, 'failed', 'daily_limit');

            return $this->failed('daily_limit', 'Daily Groq summary limit reached.');
        }

        if (! $this->limiter->reserve()) {
            $this->logOutcome($lineCount, $charsOmitted, 'failed', 'daily_limit');

            return $this->failed('daily_limit', 'Daily Groq summary limit reached.');
        }

        $userText = implode("\n", $lines);

        try {
            $response = ($this->throttle)(function () use ($userText) {
                $payload = [
                    'model' => $this->model,
                    'messages' => [
                        ['role' => 'system', 'content' => $this->systemPrompt()],
                        ['role' => 'user', 'content' => $userText],
                    ],
                    'response_format' => ['type' => 'json_object'],
                    'temperature' => 0.2,
                    'max_completion_tokens' => $this->maxOutputTokens,
                ];

                if ($this->reasoningEffort !== '') {
                    $payload['reasoning_effort'] = $this->reasoningEffort;
                }

                return Http::withToken($this->apiKey)
                    ->timeout($this->timeout)
                    ->acceptJson()
                    ->post($this->baseUrl . '/chat/completions', $payload);
            });
        } catch (GroqRateLimitedException $e) {
            $this->limiter->release();
            $this->logOutcome($lineCount, $charsOmitted, 'failed', 'rate_limited');

            throw $e;
        } catch (Throwable $e) {
            $this->limiter->release();
            $this->logOutcome($lineCount, $charsOmitted, 'failed', 'transient_error');

            throw new RuntimeException('Groq summary request failed.');
        }

        $status = $response->status();

        if ($status === 429) {
            $this->limiter->release();
            $retryAfter = $this->parseRetryAfter($response->header('Retry-After'));

            if ($retryAfter > 3600) {
                $this->limiter->blockUntilNextUtcDay();
                $this->logOutcome($lineCount, $charsOmitted, 'failed', 'daily_limit');

                return $this->failed('daily_limit', 'Daily Groq summary limit reached.');
            }

            $this->logOutcome($lineCount, $charsOmitted, 'failed', 'rate_limited');

            throw new GroqRateLimitedException($retryAfter);
        }

        if ($status === 413 || $this->isRequestTooLarge($response->body())) {
            $this->limiter->release();
            $this->logOutcome($lineCount, $charsOmitted, 'failed', 'input_too_large');

            return $this->failed('input_too_large', 'Transcript input is too large to summarize.');
        }

        if ($status === 400) {
            $this->limiter->release();
            $this->logOutcome($lineCount, $charsOmitted, 'failed', 'bad_request');

            return $this->failed('bad_request', 'Groq summary request was rejected.');
        }

        if ($status >= 400 && $status < 500) {
            $this->limiter->release();
            $this->logOutcome($lineCount, $charsOmitted, 'failed', 'http_error');

            return $this->failed('http_error', 'Groq summary request failed with HTTP ' . $status . '.');
        }

        if ($status >= 500) {
            $this->limiter->release();
            $this->logOutcome($lineCount, $charsOmitted, 'failed', 'transient_error');

            throw new RuntimeException('Groq summary request failed.');
        }

        $content = $response->json('choices.0.message.content');

        if (! is_string($content)) {
            $this->logOutcome($lineCount, $charsOmitted, 'failed', 'invalid_schema');

            return $this->failed('invalid_schema', 'Groq returned a summary outside the expected schema.');
        }

        $decoded = $this->decodeContent($content);
        $payload = $this->normalizePayload($decoded);

        if ($payload === null) {
            $this->logOutcome($lineCount, $charsOmitted, 'failed', 'invalid_schema');

            return $this->failed('invalid_schema', 'Groq returned a summary outside the expected schema.');
        }

        $payload['_meta'] = [
            'provider' => 'groq',
            'model' => $this->model,
        ];

        $this->logOutcome($lineCount, $charsOmitted, 'completed');

        return [
            'status' => 'completed',
            'payload' => $payload,
        ];
    }

    private function systemPrompt(): string
    {
        return implode("\n", [
            'You are a precise call-summary assistant for a VoIP platform.',
            'Transform call transcripts into a concise summary and structured insights.',
            'Rules:',
            '- Use only information present; do not guess or invent.',
            '- Attribute statements correctly when relevant.',
            '- Prefer plain, clear business language.',
            '- If a field is unknown, use null.',
            '- If you can guess the participants name, use that name in your responses.',
            '- If the name is unknown, use the guessed role instead (e.g., "Agent", "Customer").',
            '- Return ONLY valid JSON matching the schema below—no prose.',
            '- Write ALL text values (summary, key_points, decisions_made, action_items descriptions, follow_up_risks, compliance_flags, next_best_step) in ' . $this->summaryLanguage . ', even though these instructions are in English. Write every text field in the same language as the transcript: ' . $this->summaryLanguage . '.',
            '',
            'Output JSON schema:',
            '{',
            '  "summary": "string (2-4 sentences)",',
            '  "participants": [',
            '    {"label": "A|B|C...", "role_guess": "agent|customer|other|null", "name_guess": "string|null"}',
            '  ],',
            '  "key_points": ["string"],',
            '  "decisions_made": ["string"],',
            '  "action_items": [',
            '    {"owner": "name_guess|role_guess|name|null", "description": "string", "due": "ISO-8601 date or null"}',
            '  ],',
            '  "follow_up_risks": ["string"],',
            '  "sentiment_overall": "positive|neutral|negative|null",',
            '  "compliance_flags": ["string"],',
            '  "next_best_step": "string",',
            '  "confidence": 0.0',
            '}',
            'Reminder: respond in ' . $this->summaryLanguage . '. Keep JSON keys and enum values in English.',
        ]);
    }

    private function sanitizeLanguage(mixed $value): string
    {
        $language = is_string($value) ? $value : '';
        $language = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $language) ?? '';
        $language = trim($language);
        $language = mb_substr($language, 0, 40, 'UTF-8');
        $language = trim($language);

        return $language === '' ? 'Brazilian Portuguese' : $language;
    }

    /**
     * @param array<int, string> $lines
     * @return array{0: array<int, string>, 1: int}
     */
    private function truncateLines(array $lines): array
    {
        $joined = implode("\n", $lines);
        $totalChars = mb_strlen($joined, 'UTF-8');

        if ($totalChars <= $this->maxChars) {
            return [$lines, 0];
        }

        // Reserve two characters for the newlines surrounding the marker so the
        // final text never exceeds maxChars plus the marker itself.
        $contentBudget = max(1, $this->maxChars - 2);
        $half = max(1, intdiv($contentBudget, 2));

        if (count($lines) === 1) {
            $line = $lines[0];
            $lineChars = mb_strlen($line, 'UTF-8');

            if ($lineChars <= 2 * $half) {
                return [$lines, 0];
            }

            $startPart = mb_substr($line, 0, $half, 'UTF-8');
            $endPart = mb_substr($line, -$half, null, 'UTF-8');
            $startChars = mb_strlen($startPart, 'UTF-8');
            $endChars = mb_strlen($endPart, 'UTF-8');
            $omitted = max(0, $totalChars - $startChars - $endChars);

            return [[
                $startPart,
                '[... ' . $omitted . ' characters omitted ...]',
                $endPart,
            ], $omitted];
        }

        $startLines = [];
        $startChars = 0;

        foreach ($lines as $line) {
            $lineChars = mb_strlen($line, 'UTF-8');
            $addition = $startChars === 0 ? $lineChars : $lineChars + 1;

            if ($startChars + $addition > $half) {
                break;
            }

            $startLines[] = $line;
            $startChars += $addition;
        }

        if ($startLines === []) {
            $startPart = mb_substr($lines[0], 0, $half, 'UTF-8');
            $startLines = [$startPart];
            $startChars = mb_strlen($startPart, 'UTF-8');
        }

        $endLines = [];
        $endChars = 0;

        for ($i = count($lines) - 1; $i >= 0; $i--) {
            $line = $lines[$i];
            $lineChars = mb_strlen($line, 'UTF-8');
            $addition = $endChars === 0 ? $lineChars : $lineChars + 1;

            if ($endChars + $addition > $half) {
                break;
            }

            array_unshift($endLines, $line);
            $endChars += $addition;
        }

        if ($endLines === []) {
            $endPart = mb_substr($lines[count($lines) - 1], -$half, null, 'UTF-8');
            $endLines = [$endPart];
            $endChars = mb_strlen($endPart, 'UTF-8');
        }

        $omitted = max(0, $totalChars - $startChars - $endChars);
        $truncated = array_merge(
            $startLines,
            ['[... ' . $omitted . ' characters omitted ...]'],
            $endLines
        );

        return [$truncated, $omitted];
    }

    private function parseRetryAfter(?string $header): int
    {
        if ($header === null || ! is_numeric(trim($header))) {
            return 60;
        }

        return max(1, (int) trim($header));
    }

    private function isRequestTooLarge(string $body): bool
    {
        $decoded = json_decode($body, true);

        if (! is_array($decoded)) {
            return false;
        }

        $error = $decoded['error'] ?? null;

        if (! is_array($error)) {
            return false;
        }

        $found = false;

        foreach (['code', 'type', 'message'] as $key) {
            $value = $error[$key] ?? null;

            if (is_string($value)) {
                $haystack = strtolower($value);

                if (str_contains($haystack, 'request_too_large') || str_contains($haystack, 'too large')) {
                    $found = true;
                }
            }
        }

        return $found;
    }

    private function decodeContent(string $content): mixed
    {
        $content = trim($content);

        if (str_contains($content, '```')) {
            $content = preg_replace('/^```[^\r\n]*\r?\n?/', '', $content) ?? $content;
            $content = preg_replace('/\r?\n?```$/', '', $content) ?? $content;
            $content = trim($content);
        }

        return json_decode($content, true);
    }

    private function normalizePayload(mixed $decoded): ?array
    {
        if (! is_array($decoded)) {
            return null;
        }

        $summary = $decoded['summary'] ?? null;

        if (! is_string($summary) || trim($summary) === '') {
            return null;
        }

        $stringLists = [];

        foreach (['key_points', 'decisions_made', 'compliance_flags', 'follow_up_risks'] as $field) {
            $list = $this->normalizeStringList($decoded, $field);

            if ($list === null) {
                return null;
            }

            $stringLists[$field] = $list;
        }

        $actionItems = $this->normalizeActionItems($decoded);
        $participants = $this->normalizeParticipants($decoded);

        if ($actionItems === null || $participants === null) {
            return null;
        }

        $sentiment = $decoded['sentiment_overall'] ?? null;

        if ($sentiment !== null && ! in_array($sentiment, ['positive', 'neutral', 'negative'], true)) {
            return null;
        }

        $nextBestStep = $decoded['next_best_step'] ?? null;

        if ($nextBestStep !== null && ! is_string($nextBestStep)) {
            return null;
        }

        $confidence = $decoded['confidence'] ?? null;

        if ($confidence !== null && (! is_int($confidence) && ! is_float($confidence))) {
            return null;
        }

        return [
            'summary' => $summary,
            'participants' => $participants,
            'key_points' => $stringLists['key_points'],
            'decisions_made' => $stringLists['decisions_made'],
            'action_items' => $actionItems,
            'follow_up_risks' => $stringLists['follow_up_risks'],
            'sentiment_overall' => $sentiment,
            'compliance_flags' => $stringLists['compliance_flags'],
            'next_best_step' => $nextBestStep,
            'confidence' => $confidence,
        ];
    }

    /**
     * @return array<int, string>|null
     */
    private function normalizeStringList(array $decoded, string $field): ?array
    {
        if (! array_key_exists($field, $decoded)) {
            return [];
        }

        $value = $decoded[$field];

        if (! is_array($value) || ! array_is_list($value)) {
            return null;
        }

        foreach ($value as $item) {
            if (! is_string($item)) {
                return null;
            }
        }

        return $value;
    }

    private function normalizeActionItems(array $decoded): ?array
    {
        if (! array_key_exists('action_items', $decoded)) {
            return [];
        }

        $items = $decoded['action_items'];

        if (! is_array($items) || ! array_is_list($items)) {
            return null;
        }

        $normalized = [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                return null;
            }

            $owner = $item['owner'] ?? null;

            if ($owner !== null && ! is_string($owner)) {
                return null;
            }

            $description = $item['description'] ?? null;

            if (! is_string($description) || trim($description) === '') {
                return null;
            }

            $due = $item['due'] ?? null;

            if ($due !== null && ! is_string($due)) {
                return null;
            }

            $normalized[] = [
                'owner' => $owner,
                'description' => $description,
                'due' => $due,
            ];
        }

        return $normalized;
    }

    private function normalizeParticipants(array $decoded): ?array
    {
        if (! array_key_exists('participants', $decoded)) {
            return [];
        }

        $participants = $decoded['participants'];

        if (! is_array($participants) || ! array_is_list($participants)) {
            return null;
        }

        $normalized = [];

        foreach ($participants as $participant) {
            if (! is_array($participant)) {
                return null;
            }

            $label = $participant['label'] ?? null;

            if (! is_string($label) || trim($label) === '') {
                return null;
            }

            $roleGuess = $participant['role_guess'] ?? null;

            if ($roleGuess !== null && ! in_array($roleGuess, ['agent', 'customer', 'other'], true)) {
                return null;
            }

            $nameGuess = $participant['name_guess'] ?? null;

            if ($nameGuess !== null && ! is_string($nameGuess)) {
                return null;
            }

            $normalized[] = [
                'label' => $label,
                'role_guess' => $roleGuess,
                'name_guess' => $nameGuess,
            ];
        }

        return $normalized;
    }

    private function failed(string $reason, string $message): array
    {
        return [
            'status' => 'failed',
            'reason' => $reason,
            'message' => $message,
        ];
    }

    private function logOutcome(int $lines, int $charsOmitted, string $status, ?string $reason = null): void
    {
        $context = [
            'lines' => $lines,
            'chars_omitted' => $charsOmitted,
            'status' => $status,
        ];

        if ($reason !== null) {
            $context['reason'] = $reason;
        }

        Log::info('Groq summary', $context);
    }
}
