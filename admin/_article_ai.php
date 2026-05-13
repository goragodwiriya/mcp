<?php
/**
 * Admin — Optional AI rewrite service for generated articles
 */
declare (strict_types = 1);

class ArticleAiService
{
    private array $profiles;
    private string $defaultProfile;

    public function __construct(private array $config = [])
    {
        $this->profiles = $this->normalizeProfiles((array) ($config['profiles'] ?? []));
        $defaultProfile = trim((string) ($config['default_profile'] ?? 'manual'));
        $this->defaultProfile = array_key_exists($defaultProfile, $this->profiles) ? $defaultProfile : 'manual';
    }

    public function getDefaultProfileKey(): string
    {
        return $this->defaultProfile;
    }

    public function listProfiles(): array
    {
        return array_values($this->profiles);
    }

    public function rewrite(string $profileKey, string $markdown, string $instructions = ''): array
    {
        $profileKey = trim($profileKey) !== '' ? trim($profileKey) : $this->defaultProfile;
        $profile = $this->profiles[$profileKey] ?? null;
        if ($profile === null) {
            return [
                'ok' => false,
                'mode' => 'error',
                'error' => "ไม่พบ AI profile '$profileKey'"
            ];
        }

        $prompt = $this->buildPromptPacket($profile, $markdown, $instructions);
        if ($profile['provider'] === 'manual') {
            return [
                'ok' => true,
                'mode' => 'manual',
                'profile' => $profile,
                'content' => '',
                'prompt_packet' => $prompt['packet'],
                'system_prompt' => $prompt['system'],
                'user_prompt' => $prompt['user'],
            ];
        }

        if (!$profile['configured']) {
            return [
                'ok' => false,
                'mode' => 'error',
                'profile' => $profile,
                'error' => "AI profile '{$profile['label']}' ยังไม่พร้อม — ตั้งค่า secret/API key ก่อน"
            ];
        }

        if (!function_exists('curl_init')) {
            return [
                'ok' => false,
                'mode' => 'error',
                'profile' => $profile,
                'error' => 'PHP cURL extension ยังไม่พร้อม จึงเรียก external AI ไม่ได้'
            ];
        }

        $request = $this->buildRequest($profile, $prompt['system'], $prompt['user']);
        $response = $this->sendRequest($request['url'], $request['headers'], $request['body'], (int) $profile['timeout_seconds']);
        if (!$response['ok']) {
            return [
                'ok' => false,
                'mode' => 'error',
                'profile' => $profile,
                'prompt_packet' => $prompt['packet'],
                'error' => $response['error']
            ];
        }

        $content = $this->extractResponseText($profile, $response['json']);
        if ($content === '') {
            return [
                'ok' => false,
                'mode' => 'error',
                'profile' => $profile,
                'prompt_packet' => $prompt['packet'],
                'error' => 'AI ตอบกลับมาแต่ไม่พบข้อความบทความใน response'
            ];
        }

        return [
            'ok' => true,
            'mode' => 'provider',
            'profile' => $profile,
            'content' => trim($content),
            'prompt_packet' => $prompt['packet'],
            'system_prompt' => $prompt['system'],
            'user_prompt' => $prompt['user'],
        ];
    }

    private function normalizeProfiles(array $profiles): array
    {
        $normalized = [];

        $normalized['manual'] = [
            'key' => 'manual',
            'label' => 'Manual Prompt Pack',
            'provider' => 'manual',
            'model' => 'copy/paste',
            'configured' => true,
            'free_tier' => true,
            'notes' => 'สร้าง prompt packet เพื่อเอาไปใช้กับ AI เว็บหรือ client ภายนอก',
            'timeout_seconds' => 30,
        ];

        foreach ($profiles as $key => $profile) {
            $provider = trim((string) ($profile['provider'] ?? 'openai_compatible'));
            $secret = $this->resolveSecret($profile);
            $configured = $provider === 'ollama' || $provider === 'manual' || $secret !== '';
            $normalized[$key] = [
                'key' => (string) $key,
                'label' => trim((string) ($profile['label'] ?? $key)),
                'provider' => $provider,
                'model' => trim((string) ($profile['model'] ?? '')),
                'endpoint' => trim((string) ($profile['endpoint'] ?? '')),
                'base_url' => trim((string) ($profile['base_url'] ?? '')),
                'api_key' => $secret,
                'configured' => $configured,
                'free_tier' => !empty($profile['free_tier']),
                'notes' => trim((string) ($profile['notes'] ?? '')),
                'timeout_seconds' => max(5, (int) ($profile['timeout_seconds'] ?? 45)),
                'temperature' => (float) ($profile['temperature'] ?? 0.2),
                'max_tokens' => max(512, (int) ($profile['max_tokens'] ?? 2500)),
                'extra_headers' => is_array($profile['extra_headers'] ?? null) ? $profile['extra_headers'] : [],
                'anthropic_version' => trim((string) ($profile['anthropic_version'] ?? '2023-06-01')),
            ];
        }

        return $normalized;
    }

    private function resolveSecret(array $profile): string
    {
        if (!empty($profile['api_key'])) {
            return trim((string) $profile['api_key']);
        }

        $envName = trim((string) ($profile['api_key_env'] ?? ''));
        if ($envName === '') {
            return '';
        }

        $value = getenv($envName);
        return $value === false ? '' : trim((string) $value);
    }

    private function buildPromptPacket(array $profile, string $markdown, string $instructions): array
    {
        $system = 'Rewrite Markdown articles for publication. Preserve factual claims, wikilinks like [[Topic]], source references, and technical meaning. Do not invent facts, tools, APIs, or examples that are not in the source article.';
        $user = "Rewrite the following Markdown article into a polished publishable article. Keep headings, bullet intent, and source-node traceability.\n\n";
        if (trim($instructions) !== '') {
            $user .= "Extra instructions:\n".trim($instructions)."\n\n";
        }
        $user .= "Article Markdown:\n\n".$markdown;

        $packet = "Provider: {$profile['label']}\n";
        $packet .= "Model: ".($profile['model'] !== '' ? $profile['model'] : 'default')."\n\n";
        $packet .= "[System Prompt]\n{$system}\n\n";
        $packet .= "[User Prompt]\n{$user}\n";

        return [
            'system' => $system,
            'user' => $user,
            'packet' => $packet,
        ];
    }

    private function buildRequest(array $profile, string $systemPrompt, string $userPrompt): array
    {
        return match ($profile['provider']) {
            'anthropic' => $this->buildAnthropicRequest($profile, $systemPrompt, $userPrompt),
            'google_gemini' => $this->buildGeminiRequest($profile, $systemPrompt, $userPrompt),
            'ollama' => $this->buildOllamaRequest($profile, $systemPrompt, $userPrompt),
            default => $this->buildOpenAiCompatibleRequest($profile, $systemPrompt, $userPrompt),
        };
    }

    private function buildOpenAiCompatibleRequest(array $profile, string $systemPrompt, string $userPrompt): array
    {
        $url = $profile['endpoint'] !== ''
            ? $profile['endpoint']
            : 'https://api.openai.com/v1/chat/completions';
        $headers = [
            'Content-Type: application/json',
            'Authorization: Bearer '.$profile['api_key'],
        ];
        foreach ($profile['extra_headers'] as $name => $value) {
            $headers[] = $name.': '.(string) $value;
        }

        $body = [
            'model' => $profile['model'],
            'temperature' => $profile['temperature'],
            'max_tokens' => $profile['max_tokens'],
            'messages' => [
                ['role' => 'system', 'content' => $systemPrompt],
                ['role' => 'user', 'content' => $userPrompt],
            ],
        ];

        return [
            'url' => $url,
            'headers' => $headers,
            'body' => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
    }

    private function buildAnthropicRequest(array $profile, string $systemPrompt, string $userPrompt): array
    {
        $url = $profile['endpoint'] !== ''
            ? $profile['endpoint']
            : 'https://api.anthropic.com/v1/messages';
        $headers = [
            'Content-Type: application/json',
            'x-api-key: '.$profile['api_key'],
            'anthropic-version: '.$profile['anthropic_version'],
        ];
        foreach ($profile['extra_headers'] as $name => $value) {
            $headers[] = $name.': '.(string) $value;
        }

        $body = [
            'model' => $profile['model'],
            'system' => $systemPrompt,
            'max_tokens' => $profile['max_tokens'],
            'messages' => [
                ['role' => 'user', 'content' => $userPrompt],
            ],
        ];

        return [
            'url' => $url,
            'headers' => $headers,
            'body' => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
    }

    private function buildGeminiRequest(array $profile, string $systemPrompt, string $userPrompt): array
    {
        $model = $profile['model'] !== '' ? $profile['model'] : 'gemini-2.0-flash';
        $endpoint = $profile['endpoint'] !== ''
            ? $profile['endpoint']
            : 'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent';
        $url = sprintf($endpoint, rawurlencode($model));
        $separator = str_contains($url, '?') ? '&' : '?';
        $url .= $separator.'key='.rawurlencode($profile['api_key']);

        $body = [
            'systemInstruction' => [
                'parts' => [
                    ['text' => $systemPrompt],
                ],
            ],
            'contents' => [
                [
                    'parts' => [
                        ['text' => $userPrompt],
                    ],
                ],
            ],
            'generationConfig' => [
                'temperature' => $profile['temperature'],
                'maxOutputTokens' => $profile['max_tokens'],
            ],
        ];

        return [
            'url' => $url,
            'headers' => ['Content-Type: application/json'],
            'body' => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
    }

    private function buildOllamaRequest(array $profile, string $systemPrompt, string $userPrompt): array
    {
        $baseUrl = rtrim($profile['base_url'] !== '' ? $profile['base_url'] : 'http://127.0.0.1:11434', '/');
        $body = [
            'model' => $profile['model'],
            'stream' => false,
            'messages' => [
                ['role' => 'system', 'content' => $systemPrompt],
                ['role' => 'user', 'content' => $userPrompt],
            ],
            'options' => [
                'temperature' => $profile['temperature'],
                'num_predict' => $profile['max_tokens'],
            ],
        ];

        return [
            'url' => $baseUrl.'/api/chat',
            'headers' => ['Content-Type: application/json'],
            'body' => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
    }

    private function sendRequest(string $url, array $headers, string $body, int $timeoutSeconds): array
    {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_TIMEOUT => $timeoutSeconds,
        ]);

        $raw = curl_exec($curl);
        if ($raw === false) {
            $error = curl_error($curl);
            curl_close($curl);
            return ['ok' => false, 'error' => 'AI request failed: '.$error];
        }

        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        $json = json_decode((string) $raw, true);
        if (!is_array($json)) {
            return ['ok' => false, 'error' => 'AI response is not valid JSON'];
        }
        if ($status >= 400) {
            return ['ok' => false, 'error' => $this->extractErrorMessage($json, $status)];
        }

        return ['ok' => true, 'json' => $json];
    }

    private function extractResponseText(array $profile, array $json): string
    {
        return match ($profile['provider']) {
            'anthropic' => $this->extractAnthropicText($json),
            'google_gemini' => $this->extractGeminiText($json),
            'ollama' => trim((string) ($json['message']['content'] ?? '')),
            default => $this->extractOpenAiCompatibleText($json),
        };
    }

    private function extractOpenAiCompatibleText(array $json): string
    {
        $content = $json['choices'][0]['message']['content'] ?? '';
        if (is_string($content)) {
            return trim($content);
        }
        if (!is_array($content)) {
            return '';
        }

        $parts = [];
        foreach ($content as $item) {
            if (is_string($item)) {
                $parts[] = $item;
                continue;
            }
            if (is_array($item) && is_string($item['text'] ?? null)) {
                $parts[] = $item['text'];
            }
        }

        return trim(implode("\n", $parts));
    }

    private function extractAnthropicText(array $json): string
    {
        $parts = [];
        foreach ((array) ($json['content'] ?? []) as $item) {
            if (is_array($item) && ($item['type'] ?? '') === 'text' && is_string($item['text'] ?? null)) {
                $parts[] = $item['text'];
            }
        }

        return trim(implode("\n", $parts));
    }

    private function extractGeminiText(array $json): string
    {
        $parts = [];
        foreach ((array) ($json['candidates'][0]['content']['parts'] ?? []) as $item) {
            if (is_array($item) && is_string($item['text'] ?? null)) {
                $parts[] = $item['text'];
            }
        }

        return trim(implode("\n", $parts));
    }

    private function extractErrorMessage(array $json, int $status): string
    {
        $message = '';
        if (is_string($json['error']['message'] ?? null)) {
            $message = $json['error']['message'];
        } elseif (is_string($json['message'] ?? null)) {
            $message = $json['message'];
        }

        return $message !== '' ? "AI request failed ($status): $message" : "AI request failed with HTTP $status";
    }
}