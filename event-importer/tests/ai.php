<?php
/**
 * AI layer checks with mocked HTTP (no paid requests). Included from tests/run.php ($check, $dt in scope).
 */

use EventImporter\AI\AiClient;
use EventImporter\AI\AiException;
use EventImporter\AI\AiRequest;
use EventImporter\AI\AnthropicProvider;
use EventImporter\AI\ContentGenerator;
use EventImporter\AI\CopyGuard;
use EventImporter\AI\OpenAiProvider;
use EventImporter\AI\ProviderRegistry;
use EventImporter\AI\UsageTracker;
use EventImporter\Database\RunRepository;
use EventImporter\Logging\Logger;
use EventImporter\Normalization\NormalizedEvent;
use EventImporter\Settings\Settings;

if (!isset($check)) {
    exit(1);
}

// ---- HTTP mock: queued responses, captured requests
$queue    = [];
$captured = [];
$mock     = static function ($pre, $args, $url) use (&$queue, &$captured) {
    $captured[] = ['url' => $url, 'args' => $args];
    return array_shift($queue) ?? new WP_Error('mock', 'no queued response');
};
$reply = static fn (int $code, $body, array $headers = []): array => [
    'headers' => array_change_key_case($headers), 'body' => is_string($body) ? $body : (string) wp_json_encode($body),
    'response' => ['code' => $code, 'message' => ''], 'cookies' => [], 'filename' => null,
];
add_filter('pre_http_request', $mock, 10, 3);

// ---- isolate settings and usage counters
$usageBackup = get_option(UsageTracker::OPTION, null);
$aiSettings  = ['provider' => 'anthropic', 'model' => 'claude-opus-5-5', 'api_key' => 'test-key', 'effort' => 'medium', 'refusal_fallback' => true,
    'timeout' => 30, 'max_retries' => 2, 'max_tokens' => 16000];
$settingsFilter = static fn () => ['ai' => $aiSettings, 'publishing' => ['languages' => ['en', 'es', 'ru']]];
add_filter('pre_option_' . Settings::OPTION, $settingsFilter);

$texts = static fn (string $suffix = ''): array => [
    'en' => ['title' => 'Puppet festival in Alicante' . $suffix, 'excerpt' => 'A week of puppet shows for all ages.',
        'description' => str_repeat('Companies from several countries bring their shows to the city. ', 4) . "\n\nTickets and times are on the programme."],
    'es' => ['title' => 'Festival de títeres en Alicante', 'excerpt' => 'Una semana de funciones de títeres para todas las edades.',
        'description' => str_repeat('Compañías de varios países presentan sus espectáculos en la ciudad. ', 4)],
    'ru' => ['title' => 'Фестиваль кукольного театра в Аликанте', 'excerpt' => 'Неделя кукольных спектаклей для всех возрастов.',
        'description' => str_repeat('Труппы из разных стран показывают свои спектакли в городе. ', 4)],
];
$anthropicOk = static fn (array $data, int $in = 1200, int $out = 900): array => [
    'id' => 'msg_test', 'type' => 'message', 'model' => 'claude-opus-5-5', 'stop_reason' => 'end_turn',
    'content' => [['type' => 'thinking', 'thinking' => '', 'signature' => 'x'], ['type' => 'text', 'text' => wp_json_encode($data)]],
    'usage' => ['input_tokens' => $in, 'output_tokens' => $out, 'cache_read_input_tokens' => 800, 'cache_creation_input_tokens' => 0],
];

$settings  = new Settings();
$logger    = new Logger();
$usage     = new UsageTracker();
$client    = new AiClient($settings, new ProviderRegistry(), $usage, new RunRepository(), $logger);
$generator = new ContentGenerator($client, $settings);
$request   = new AiRequest('system', 'user', 'event_texts', $generator->schema(['en']), 1000);
$config    = ['api_key' => 'k', 'model' => 'claude-opus-5-5', 'timeout' => 30, 'effort' => 'medium', 'refusal_fallback' => true];
$anthropic = new AnthropicProvider();

// ---- Anthropic: success + request shape
$queue    = [$reply(200, $anthropicOk(['en' => ['title' => 't', 'excerpt' => 'e', 'description' => 'd']]))];
$captured = [];
$response = $anthropic->complete($request, $config);
$sent     = json_decode((string) $captured[0]['args']['body'], true);
$headers  = $captured[0]['args']['headers'];
$check('anthropic: parses text block after thinking block', $response->data['en']['title'] ?? null, 't');
$check('anthropic: usage', [$response->inputTokens, $response->outputTokens, $response->cacheReadTokens], [1200, 900, 800]);
$check('anthropic: endpoint + version header', [$captured[0]['url'], $headers['anthropic-version'] ?? null], ['https://api.anthropic.com/v1/messages', '2026-10-21']);
$check('anthropic: structured output + effort', [$sent['output_config']['format']['type'] ?? null, $sent['output_config']['effort'] ?? null], ['json_schema', 'medium']);
$check('anthropic: refusal fallback for opus', [$sent['fallbacks'] ?? null, $headers['anthropic-beta'] ?? null], ['default', 'server-side-fallback-2026-07-01']);
$check('anthropic: no sampling params, cached system', [isset($sent['temperature']), $sent['system'][0]['cache_control']['type'] ?? null], [false, 'ephemeral']);

$queue    = [$reply(200, $anthropicOk(['en' => []]))];
$captured = [];
$anthropic->complete($request, ['model' => 'claude-haiku-5-5'] + $config);
$sent = json_decode((string) $captured[0]['args']['body'], true);
$check('anthropic: no fallbacks for haiku', [isset($sent['fallbacks']), isset($captured[0]['args']['headers']['anthropic-beta'])], [false, false]);

// ---- Anthropic: errors
$error = static function (callable $fn): ?AiException {
    try {
        $fn();
    } catch (AiException $e) {
        return $e;
    }
    return null;
};
$queue = [$reply(529, ['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']])];
$e = $error(fn () => $anthropic->complete($request, $config));
$check('anthropic: 529 is retryable', [$e?->retryable, $e?->httpStatus], [true, 529]);

$queue = [$reply(429, ['type' => 'error', 'error' => ['type' => 'rate_limit_error', 'message' => 'cap', 'details' => ['error_code' => 'enforced_spend_limit_reached']]])];
$e = $error(fn () => $anthropic->complete($request, $config));
$check('anthropic: spend cap 429 is not retryable', [$e?->retryable, $e?->errorType], [false, 'spend_limit']);

$queue = [$reply(429, ['type' => 'error', 'error' => ['type' => 'rate_limit_error', 'message' => 'slow down']], ['retry-after' => '7'])];
$e = $error(fn () => $anthropic->complete($request, $config));
$check('anthropic: 429 retry-after', [$e?->retryable, $e?->retryAfter], [true, 7]);

$queue = [$reply(500, ['type' => 'error', 'error' => ['type' => 'api_error', 'message' => 'x']], ['x-should-retry' => 'false'])];
$e = $error(fn () => $anthropic->complete($request, $config));
$check('anthropic: x-should-retry false wins', $e?->retryable, false);

$queue = [$reply(401, ['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key']])];
$e = $error(fn () => $anthropic->complete($request, $config));
$check('anthropic: 401 not retryable', [$e?->retryable, $e?->errorType], [false, 'authentication_error']);

$queue = [$reply(200, ['id' => 'm', 'stop_reason' => 'refusal', 'stop_details' => ['type' => 'refusal', 'category' => 'cyber'], 'content' => [], 'usage' => ['input_tokens' => 10, 'output_tokens' => 0]])];
$e = $error(fn () => $anthropic->complete($request, $config));
$check('anthropic: refusal not retryable', [$e?->retryable, $e?->errorType], [false, 'refusal']);

$queue = [$reply(200, ['id' => 'm', 'stop_reason' => 'max_tokens', 'content' => [['type' => 'text', 'text' => '{"en":']], 'usage' => ['input_tokens' => 10, 'output_tokens' => 1000]])];
$e = $error(fn () => $anthropic->complete($request, $config));
$check('anthropic: max_tokens retryable, tokens kept', [$e?->retryable, $e?->outputTokens], [true, 1000]);

// ---- AiClient: retries 529 then succeeds, counts usage
update_option(UsageTracker::OPTION, [], false);
$queue = [
    $reply(529, ['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']], ['retry-after' => '0']),
    $reply(200, $anthropicOk(['en' => ['title' => 'ok', 'excerpt' => 'e', 'description' => 'd']])),
];
$response = $client->complete($request);
$month    = $usage->months()[gmdate('Y-m')] ?? [];
$check('client: retried after 529', $response->data['en']['title'] ?? null, 'ok');
$check('client: usage counts both attempts', [$month['requests'] ?? 0, $month['errors'] ?? 0, $month['input'] ?? 0], [2, 1, 1200]);

$queue = [$reply(400, ['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'bad']])];
$e = $error(fn () => $client->complete($request));
$check('client: 400 not retried', [$e?->httpStatus, count($queue)], [400, 0]);

// ---- OpenAI
$openai = new OpenAiProvider();
$queue  = [$reply(200, ['model' => 'm1', 'choices' => [['finish_reason' => 'stop', 'message' => ['content' => '{"en":{"title":"t","excerpt":"e","description":"d"}}']]],
    'usage' => ['prompt_tokens' => 50, 'completion_tokens' => 20, 'prompt_tokens_details' => ['cached_tokens' => 30]]])];
$captured = [];
$response = $openai->complete($request, ['api_key' => 'k', 'model' => 'm1', 'timeout' => 30]);
$sent     = json_decode((string) $captured[0]['args']['body'], true);
$check('openai: parse + usage', [$response->data['en']['title'] ?? null, $response->inputTokens, $response->cacheReadTokens], ['t', 50, 30]);
$check('openai: strict json_schema', [$sent['response_format']['type'] ?? null, $sent['response_format']['json_schema']['strict'] ?? null], ['json_schema', true]);
$queue = [$reply(429, ['error' => ['code' => 'insufficient_quota', 'message' => 'quota']])];
$e = $error(fn () => $openai->complete($request, ['api_key' => 'k', 'model' => 'm1', 'timeout' => 30]));
$check('openai: insufficient_quota not retryable', $e?->retryable, false);

// ---- validation, copy guard
[, $errors] = $generator->validate($texts(), ['en', 'es', 'ru']);
$check('validate: good answer', $errors, []);
$bad = $texts();
$bad['ru']['title'] = 'Puppet festival';
$bad['ru']['description'] = str_repeat('Not russian at all here. ', 10);
$bad['es']['description'] = 'Corto.';
[, $errors] = $generator->validate($bad, ['en', 'es', 'ru']);
$check('validate: short + non-cyrillic', $errors, ['es: description is too short', 'ru: text is not in Russian']);
[$clean] = $generator->validate(['en' => ['title' => ' <b>Title</b> ', 'excerpt' => 'x', 'description' => "<p>One</p>\n\n\n<p>Two   words</p>"]], ['en']);
$check('validate: strips tags, keeps paragraphs', [$clean['en']['title'], $clean['en']['description']], ['Title', "One\n\nTwo words"]);

$source = 'La Copa del Mundo llega al Castillo de Santa Bárbara con motivo de la exposición itinerante Reyes del Mundo este domingo.';
$check('copy guard: copied', CopyGuard::overlap($source, 'Gran noticia: la Copa del Mundo llega al Castillo de Santa Bárbara con motivo de la exposición itinerante.') > 0.5, true);
$check('copy guard: rewritten', CopyGuard::overlap($source, 'El trofeo del Mundial se podrá ver de cerca en el castillo durante una muestra que recorre varias ciudades.'), 0.0);

// ---- full generation: round 1 copies the source, round 2 is original
$event = new NormalizedEvent('alicanteturismo', '1', 'https://x', 'Festitíteres', 'festititeres',
    'Del 1 al 7 de diciembre la ciudad acoge la 39 edición del Festival Internacional de Títeres, con compañías de toda Europa y funciones en teatros, plazas y barrios para público familiar.',
    $dt('2026-12-01 00:00'), $dt('2026-12-07 23:59:59'), false, false, false, null,
    'Alicante', 'alicante', '', '', null, null, ['Teatro'], [], '', '', 'es');
$copied = $texts();
$copied['es']['description'] = $event->description;
$queue    = [$reply(200, $anthropicOk($copied)), $reply(200, $anthropicOk($texts(' 2026')))];
$captured = [];
$content  = $generator->generate($event);
$secondUser = json_decode((string) $captured[1]['args']['body'], true)['messages'][0]['content'] ?? '';
$check('generate: 2 requests, second with rewrite note', [count($captured), str_contains($secondUser, 'reused whole sentences')], [2, true]);
$check('generate: result', [$content->texts['en']['title'], $content->warnings, $content->inputTokens], ['Puppet festival in Alicante 2026', [], 2400]);
$check('generate: content hash bound to facts', $content->contentHash, $event->contentHash());

// ---- cleanup
remove_filter('pre_http_request', $mock, 10);
remove_filter('pre_option_' . Settings::OPTION, $settingsFilter);
$usageBackup === null ? delete_option(UsageTracker::OPTION) : update_option(UsageTracker::OPTION, $usageBackup, false);
