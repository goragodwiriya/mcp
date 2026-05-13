<?php
/**
 * Unit-ish test — Article AI service profile handling and manual prompt mode
 */
declare (strict_types = 1);

require_once dirname(__DIR__).'/admin/_article_ai.php';

$pass = 0;
$fail = 0;

function assert_true_article_ai(string $label, bool $condition, string $details = ''): void
{
    global $pass, $fail;
    if ($condition) {
        echo "  PASS: $label\n";
        $pass++;
        return;
    }

    echo "  FAIL: $label";
    if ($details !== '') {
        echo "\n     $details";
    }
    echo "\n";
    $fail++;
}

putenv('TEST_GROQ_KEY=test-secret');

$service = new ArticleAiService([
    'default_profile' => 'manual',
    'profiles' => [
        'groq-free' => [
            'label' => 'Groq',
            'provider' => 'openai_compatible',
            'endpoint' => 'https://api.groq.com/openai/v1/chat/completions',
            'api_key_env' => 'TEST_GROQ_KEY',
            'model' => 'llama-3.3-70b-versatile',
            'free_tier' => true,
        ],
        'ollama-local' => [
            'label' => 'Ollama Local',
            'provider' => 'ollama',
            'model' => 'llama3.1',
            'base_url' => 'http://127.0.0.1:11434',
            'free_tier' => true,
        ],
    ],
]);

echo "\n=== [1] list profiles ===\n";
$profiles = $service->listProfiles();
$manual = $profiles[0] ?? [];
assert_true_article_ai('manual profile is first', ($manual['key'] ?? '') === 'manual');
assert_true_article_ai('groq profile is configured from env', (bool) array_values(array_filter($profiles, static fn(array $profile): bool => ($profile['key'] ?? '') === 'groq-free'))[0]['configured']);
assert_true_article_ai('ollama profile is treated as configured', (bool) array_values(array_filter($profiles, static fn(array $profile): bool => ($profile['key'] ?? '') === 'ollama-local'))[0]['configured']);

echo "\n=== [2] manual prompt packet ===\n";
$manualResult = $service->rewrite('manual', "# Article: async\n\n[[Python async basics]]", 'Rewrite in Thai and keep wikilinks.');
assert_true_article_ai('manual rewrite succeeds', (bool) ($manualResult['ok'] ?? false), var_export($manualResult, true));
assert_true_article_ai('manual mode flagged', ($manualResult['mode'] ?? '') === 'manual');
assert_true_article_ai('prompt packet contains instruction', str_contains((string) ($manualResult['prompt_packet'] ?? ''), 'Rewrite in Thai and keep wikilinks.'));
assert_true_article_ai('prompt packet contains article markdown', str_contains((string) ($manualResult['prompt_packet'] ?? ''), '[[Python async basics]]'));

echo "\n=== [3] unknown profile fails ===\n";
$missing = $service->rewrite('missing-profile', '# x');
assert_true_article_ai('missing profile returns error', !($missing['ok'] ?? false) && str_contains((string) ($missing['error'] ?? ''), 'ไม่พบ AI profile'));

echo "\n".str_repeat('-', 45)."\n";
echo "ผลการทดสอบ: ผ่าน $pass | ล้มเหลว $fail | รวม ".($pass + $fail)."\n";
echo str_repeat('-', 45)."\n";
exit($fail > 0 ? 1 : 0);