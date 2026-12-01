<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Domain\Wallet\WalletType;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\MockHttp;
use Symfony\Component\HttpClient\Response\MockResponse;

final class InferenceTest extends ApiTestCase
{
    /** @return array<string, mixed> */
    private function lastUsage(string $customerId): array
    {
        $row = static::getContainer()->get('doctrine.dbal.default_connection')->fetchAssociative('SELECT * FROM usage_record WHERE customer_id = ? ORDER BY id DESC LIMIT 1', [$customerId]);
        self::assertIsArray($row);

        return $row;
    }

    public function testOneTopupFundsBothEmbeddingsAndChat(): void
    {
        $c = $this->createCustomer();
        $this->topup($c['customer']->id, WalletType::Prosearch, '1');
        MockHttp::queue('ovh', MockHttp::json(['data' => [['embedding' => [0.1]]], 'usage' => ['prompt_tokens' => 1000, 'total_tokens' => 1000]]));
        MockHttp::queue('ovh', MockHttp::json(['choices' => [], 'usage' => ['prompt_tokens' => 73, 'completion_tokens' => 110, 'total_tokens' => 183]]));

        $this->api('POST', '/v1/embeddings', ['model' => 'Qwen3-Embedding-8B', 'input' => 'hello'], $c['key']);
        self::assertSame(200, $this->httpStatus());
        self::assertSame('0.999800', $this->header('X-Credits-Remaining'));

        $this->api('POST', '/v1/chat/completions', ['model' => 'gpt-oss-120b', 'messages' => [['role' => 'user', 'content' => 'hi']]], $c['key']);
        self::assertSame(200, $this->httpStatus());
        self::assertSame('0.999700', $this->header('X-Credits-Remaining'));
        self::assertSame(999_700, $this->wallet($c['customer']->id)['balance']);
    }

    public function testEmbeddingsAreProxiedAndBilledFromProsearchWallet(): void
    {
        $c = $this->createCustomer();
        $this->topup($c['customer']->id, WalletType::Prosearch, '1');
        MockHttp::queue('ovh', MockHttp::json([
            'object' => 'list',
            'data' => [['object' => 'embedding', 'index' => 0, 'embedding' => [0.1, -0.2, 0.0]], ['object' => 'embedding', 'index' => 1, 'embedding' => [0.3, 0.4, 0.5]]],
            'model' => 'Qwen3-Embedding-8B',
            'usage' => ['prompt_tokens' => 1000, 'total_tokens' => 1000],
        ], 200, ['inference-id' => 'inf_123']));

        $res = $this->api('POST', '/v1/embeddings', ['model' => 'Qwen3-Embedding-8B', 'input' => ['hello', 'world']], $c['key']);
        self::assertSame(200, $this->httpStatus());
        self::assertCount(2, $res['data']);
        self::assertEquals([0.3, 0.4, 0.5], $res['data'][1]['embedding']);

        $req = MockHttp::$requests['ovh'][0];
        self::assertStringEndsWith('/v1/embeddings', $req['url']);
        self::assertSame(['hello', 'world'], $req['body']['input']);
        self::assertContains('Authorization: Bearer ovh-test-token', $req['headers']);

        // 1000 tokens × 0.20 €/1M = 200 µC
        $usage = $this->lastUsage($c['customer']->id);
        self::assertSame(200, (int) $usage['cost']);
        self::assertSame(100, (int) $usage['upstream_cost']);
        self::assertSame('embedding', $usage['wallet_type']);
        self::assertSame('inf_123', $usage['upstream_request_id']);
        self::assertSame(1_000_000 - 200, $this->wallet($c['customer']->id)['balance']);
        self::assertSame(0, $this->wallet($c['customer']->id)['reserved']);
        self::assertSame('0.999800', $this->header('X-Credits-Remaining'));
        self::assertNotNull($this->header('X-Request-Id'));
        self::assertNotNull($this->header('X-RateLimit-Limit'));
    }

    public function testChatCompletionNonStreaming(): void
    {
        $c = $this->createCustomer();
        $this->topup($c['customer']->id, WalletType::Prosearch, '5');
        MockHttp::queue('ovh', MockHttp::json([
            'id' => 'chatcmpl-1', 'object' => 'chat.completion', 'model' => 'gpt-oss-120b',
            'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'Hi!'], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 73, 'completion_tokens' => 110, 'total_tokens' => 183],
        ]));
        $res = $this->api('POST', '/v1/chat/completions', ['model' => 'gpt-oss-120b', 'messages' => [['role' => 'user', 'content' => 'hi']]], $c['key']);
        self::assertSame(200, $this->httpStatus());
        self::assertSame('Hi!', $res['choices'][0]['message']['content']);
        // default max_tokens is enforced upstream
        self::assertSame(4096, MockHttp::$requests['ovh'][0]['body']['max_tokens']);
        $usage = $this->lastUsage($c['customer']->id);
        self::assertSame(100, (int) $usage['cost']); // 73×0.16 + 110×0.80 = 99.68 → 100
        self::assertSame('success', $usage['status']);
        self::assertSame(5_000_000 - 100, $this->wallet($c['customer']->id)['balance']);
    }

    public function testStreamingWithUsageChunkUsesRealUsageAndHidesUsageChunk(): void
    {
        $c = $this->createCustomer();
        $this->topup($c['customer']->id, WalletType::Prosearch, '5');
        $fixture = (string) file_get_contents(__DIR__.'/../Fixtures/ovh_stream_gpt-oss-120b.txt');
        // split into small network chunks to exercise the SSE buffer
        MockHttp::queue('ovh', new MockResponse(str_split($fixture, 37), ['response_headers' => ['content-type' => 'text/event-stream', 'inference-id' => 'inf_stream']]));

        $this->api('POST', '/v1/chat/completions', ['model' => 'gpt-oss-120b', 'stream' => true, 'max_tokens' => 300, 'messages' => [['role' => 'user', 'content' => 'Say hi in 3 words']]], $c['key']);
        self::assertSame(200, $this->httpStatus());
        self::assertStringStartsWith('text/event-stream', (string) $this->header('Content-Type'));
        $out = (string) $this->client->getInternalResponse()->getContent();
        self::assertStringContainsString('data: [DONE]', $out);
        self::assertStringNotContainsString('"usage"', $out, 'client did not request include_usage');
        self::assertSame(substr_count($fixture, 'data: ') - 1, substr_count($out, 'data: '));
        self::assertTrue(MockHttp::$requests['ovh'][0]['body']['stream_options']['include_usage'], 'forced upstream');

        $usage = $this->lastUsage($c['customer']->id);
        self::assertSame(73, (int) $usage['prompt_tokens']);
        self::assertSame(110, (int) $usage['completion_tokens']);
        self::assertSame(0, (int) $usage['usage_estimated']);
        self::assertSame(100, (int) $usage['cost']);
        self::assertSame('inf_stream', $usage['upstream_request_id']);
        self::assertSame(0, $this->wallet($c['customer']->id)['reserved']);
    }

    public function testStreamingForwardsUsageWhenClientAsksForIt(): void
    {
        $c = $this->createCustomer();
        $this->topup($c['customer']->id, WalletType::Prosearch, '5');
        MockHttp::queue('ovh', new MockResponse((string) file_get_contents(__DIR__.'/../Fixtures/ovh_stream_gpt-oss-120b.txt'), ['response_headers' => ['content-type' => 'text/event-stream']]));
        $this->api('POST', '/v1/chat/completions', ['model' => 'gpt-oss-120b', 'stream' => true, 'stream_options' => ['include_usage' => true], 'messages' => [['role' => 'user', 'content' => 'x']]], $c['key']);
        self::assertStringContainsString('"usage"', (string) $this->client->getInternalResponse()->getContent());
    }

    public function testStreamingWithoutUsageIsEstimated(): void
    {
        $c = $this->createCustomer();
        $this->topup($c['customer']->id, WalletType::Prosearch, '5');
        $chunks = [];
        foreach (['Hello', ' world', ', how are you?'] as $piece) {
            $chunks[] = 'data: '.json_encode(['id' => 'c1', 'object' => 'chat.completion.chunk', 'model' => 'gpt-oss-120b', 'choices' => [['index' => 0, 'delta' => ['content' => $piece]]]])."\n\n";
        }
        $chunks[] = "data: [DONE]\n\n";
        MockHttp::queue('ovh', new MockResponse($chunks, ['response_headers' => ['content-type' => 'text/event-stream']]));

        $this->api('POST', '/v1/chat/completions', ['model' => 'gpt-oss-120b', 'stream' => true, 'messages' => [['role' => 'user', 'content' => 'abcdefghi']]], $c['key']);
        self::assertSame(200, $this->httpStatus());
        $usage = $this->lastUsage($c['customer']->id);
        self::assertSame(1, (int) $usage['usage_estimated']);
        self::assertSame(9, (int) $usage['completion_tokens']); // 25 chars / 3 → 9
        self::assertGreaterThan(0, (int) $usage['prompt_tokens']);
        self::assertGreaterThan(0, (int) $usage['cost']);
    }

    public function testUpstream429IsPassedThroughWithoutCharge(): void
    {
        $c = $this->createCustomer();
        $this->topup($c['customer']->id, WalletType::Prosearch, '5');
        MockHttp::queue('ovh', MockHttp::json(['error' => ['message' => 'Too many requests']], 429, ['retry-after' => '42']));
        $res = $this->api('POST', '/v1/chat/completions', ['model' => 'gpt-oss-120b', 'messages' => [['role' => 'user', 'content' => 'hi']]], $c['key']);
        self::assertSame(429, $this->httpStatus());
        self::assertSame('42', $this->header('Retry-After'));
        self::assertSame('rate_limit_error', $res['error']['type']);
        $w = $this->wallet($c['customer']->id);
        self::assertSame(5_000_000, $w['balance']);
        self::assertSame(0, $w['reserved']);
        self::assertSame('upstream_rate_limited', $this->lastUsage($c['customer']->id)['status']);
    }

    public function testUpstream5xxAndConnectionErrorsAreNotCharged(): void
    {
        $c = $this->createCustomer();
        $this->topup($c['customer']->id, WalletType::Prosearch, '5');
        MockHttp::queue('ovh', MockHttp::json(['error' => 'boom'], 503));
        $res = $this->api('POST', '/v1/chat/completions', ['model' => 'gpt-oss-120b', 'messages' => [['role' => 'user', 'content' => 'hi']]], $c['key']);
        self::assertSame(502, $this->httpStatus());
        self::assertSame('upstream_error', $res['error']['code']);

        // connection failures are retried (2 retries) and then reported as 502
        $fail = static fn () => new MockResponse('', ['error' => 'Could not resolve host']);
        MockHttp::queue('ovh', $fail, $fail, $fail);
        $this->api('POST', '/v1/chat/completions', ['model' => 'gpt-oss-120b', 'messages' => [['role' => 'user', 'content' => 'hi']]], $c['key']);
        self::assertSame(502, $this->httpStatus());
        self::assertCount(4, MockHttp::$requests['ovh']);

        self::assertSame(5_000_000, $this->wallet($c['customer']->id)['balance']);
        self::assertSame(0, $this->wallet($c['customer']->id)['reserved']);
    }

    public function testInsufficientCreditReturns402InOpenAiFormat(): void
    {
        $c = $this->createCustomer();
        $this->topup($c['customer']->id, WalletType::Prosearch, '0.0001'); // 100 µC < max cost of 4096 output tokens
        $res = $this->api('POST', '/v1/chat/completions', ['model' => 'gpt-oss-120b', 'messages' => [['role' => 'user', 'content' => 'hi']]], $c['key']);
        self::assertSame(402, $this->httpStatus());
        self::assertSame(['message', 'type', 'param', 'code'], array_keys($res['error']));
        self::assertSame('insufficient_quota', $res['error']['code']);
        self::assertSame([], MockHttp::$requests['ovh'], 'upstream not called');

    }

    public function testValidationAndAuthErrors(): void
    {
        $c = $this->createCustomer(['inference:embedding']);
        $this->topup($c['customer']->id, WalletType::Prosearch, '1');

        $this->api('POST', '/v1/chat/completions', ['model' => 'gpt-oss-120b', 'messages' => [['role' => 'user', 'content' => 'x']]], $c['key']);
        self::assertSame(403, $this->httpStatus(), 'missing scope inference:text');

        $res = $this->api('POST', '/v1/embeddings', ['model' => 'nope', 'input' => 'x'], $c['key']);
        self::assertSame(404, $this->httpStatus());
        self::assertSame('model_not_found', $res['error']['code']);

        $res = $this->api('POST', '/v1/embeddings', ['model' => 'gpt-oss-120b', 'input' => 'x'], $c['key']);
        self::assertSame(400, $this->httpStatus());
        self::assertSame('model_not_supported', $res['error']['code']);

        $this->api('POST', '/v1/embeddings', '{not json', $c['key']);
        self::assertSame(400, $this->httpStatus());

        $res = $this->api('POST', '/v1/embeddings', ['model' => 'Qwen3-Embedding-8B', 'input' => 'x'], 'sk_live_invalid');
        self::assertSame(401, $this->httpStatus());
        self::assertSame('invalid_api_key', $res['error']['code']);

        $full = $this->createCustomer();
        $this->topup($full['customer']->id, WalletType::Prosearch, '1');
        $res = $this->api('POST', '/v1/chat/completions', ['model' => 'gpt-oss-120b', 'max_tokens' => 999999, 'messages' => [['role' => 'user', 'content' => 'x']]], $full['key']);
        self::assertSame(400, $this->httpStatus());
        self::assertSame('max_tokens', $res['error']['param']);
    }

    public function testModelsListIncludesSellPrices(): void
    {
        $c = $this->createCustomer();
        $res = $this->api('GET', '/v1/models', null, $c['key']);
        self::assertSame(200, $this->httpStatus());
        $byId = array_column($res['data'], null, 'id');
        self::assertSame('prosearch', $byId['gpt-oss-120b']['wallet']);
        self::assertSame('prosearch', $byId['Qwen3-Embedding-8B']['wallet']);
        self::assertSame('0.16', $byId['gpt-oss-120b']['pricing']['input']);
        self::assertSame('0.8', $byId['gpt-oss-120b']['pricing']['output']);
        self::assertSame('0.2', $byId['Qwen3-Embedding-8B']['pricing']['input']);
    }

    public function testRevokedKeyIsRejected(): void
    {
        $c = $this->createCustomer();
        $this->api('DELETE', '/api/v1/keys/'.$c['key_id'], null, $c['key']);
        self::assertSame(200, $this->httpStatus());
        $this->api('GET', '/v1/models', null, $c['key']);
        self::assertSame(401, $this->httpStatus());
    }
}
