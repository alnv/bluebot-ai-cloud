<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Domain\Wallet\WalletType;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\MockHttp;
use Symfony\Component\Uid\Uuid;

final class AccountAdminTest extends ApiTestCase
{
    private const ADMIN = 'adm_test_token_0123456789';

    public function testAdminCreatesCustomerAdjustsSuspendsAndReports(): void
    {
        $email = 'a'.Uuid::v4()->toBase58().'@example.com';
        $res = $this->api('POST', '/admin/v1/customers', ['email' => $email, 'customer_type' => 'consumer', 'name' => 'Admin Created'], self::ADMIN);
        self::assertSame(201, $this->httpStatus());
        $id = $res['customer']['id'];
        $key = $res['api_key']['key'];

        $this->api('POST', '/admin/v1/customers', ['email' => $email, 'customer_type' => 'consumer', 'name' => 'x'], self::ADMIN);
        self::assertSame(409, $this->httpStatus());

        $adj = $this->api('POST', "/admin/v1/customers/$id/adjustments", ['wallet' => 'text', 'amount' => '5.00', 'reason' => 'Goodwill'], self::ADMIN, ['Idempotency-Key' => 'adj-'.$id]);
        self::assertSame(201, $this->httpStatus());
        self::assertSame('5.000000', $adj['balance_after']);
        $this->api('POST', "/admin/v1/customers/$id/adjustments", ['wallet' => 'text', 'amount' => '5.00', 'reason' => 'Goodwill'], self::ADMIN, ['Idempotency-Key' => 'adj-'.$id]);
        self::assertSame(5_000_000, $this->wallet($id)['balance'], 'idempotent');
        $this->api('POST', "/admin/v1/customers/$id/adjustments", ['wallet' => 'text', 'amount' => '-1.5', 'reason' => 'Correction'], self::ADMIN);
        self::assertSame(3_500_000, $this->wallet($id)['balance']);

        $this->api('POST', "/admin/v1/customers/$id/suspend", ['reason' => 'abuse'], self::ADMIN);
        self::assertSame(200, $this->httpStatus());
        $res = $this->api('GET', '/v1/models', null, $key);
        self::assertSame(403, $this->httpStatus());
        self::assertSame('account_suspended', $res['error']['code']);
        $this->api('POST', "/admin/v1/customers/$id/unsuspend", null, self::ADMIN);
        $this->api('GET', '/v1/models', null, $key);
        self::assertSame(200, $this->httpStatus());

        // usage → margin report
        MockHttp::queue('ovh', MockHttp::json(['id' => 'c', 'model' => 'gpt-oss-120b', 'choices' => [['message' => ['content' => 'x']]], 'usage' => ['prompt_tokens' => 1_000_000, 'completion_tokens' => 1_000_000]]));
        $this->api('POST', '/v1/chat/completions', ['model' => 'gpt-oss-120b', 'max_tokens' => 100, 'messages' => [['role' => 'user', 'content' => 'x']]], $key);
        self::assertSame(200, $this->httpStatus());
        $report = $this->api('GET', '/admin/v1/reports/margin?group_by=model&from='.date('Y-m-d'), null, self::ADMIN);
        $row = array_column($report['data'], null, 'model')['gpt-oss-120b'];
        self::assertGreaterThanOrEqual(1, $row['requests']);

        $detail = $this->api('GET', "/admin/v1/customers/$id", null, self::ADMIN);
        self::assertSame('2.780000', $detail['wallets'][0]['balance']); // 3.5 − 0.72

        $this->api('GET', "/admin/v1/customers/$id", null, 'wrong-token-wrong-token');
        self::assertSame(401, $this->httpStatus());
        $this->api('GET', "/admin/v1/customers/$id", null, $key);
        self::assertSame(401, $this->httpStatus(), 'customer keys are no admin tokens');
    }

    public function testAccountUpdateKeysAndUsageReporting(): void
    {
        $c = $this->createCustomer();
        $key = $c['key'];
        $res = $this->api('PATCH', '/api/v1/account', ['customer_type' => 'business', 'company_name' => 'Neu GmbH', 'vat_id' => 'ATU12345678'], $key);
        self::assertSame(200, $this->httpStatus());
        self::assertSame('business', $res['customer_type']);
        self::assertSame('ATU12345678', $res['vat_id']);

        $limited = $this->api('POST', '/api/v1/keys', ['name' => 'read only', 'scopes' => ['billing:read']], $key);
        self::assertSame(201, $this->httpStatus());
        $this->api('GET', '/api/v1/wallets', null, $limited['key']);
        self::assertSame(200, $this->httpStatus());
        $this->api('POST', '/api/v1/keys', ['name' => 'escalate', 'scopes' => ['keys:manage']], $limited['key']);
        self::assertSame(403, $this->httpStatus());
        $this->api('POST', '/v1/embeddings', ['model' => 'Qwen3-Embedding-8B', 'input' => 'x'], $limited['key']);
        self::assertSame(403, $this->httpStatus());

        $this->topup($c['customer']->id, WalletType::Embedding, '1');
        foreach ([100, 200] as $tokens) {
            MockHttp::queue('ovh', MockHttp::json(['data' => [['embedding' => [0.1]]], 'model' => 'Qwen3-Embedding-8B', 'usage' => ['prompt_tokens' => $tokens, 'total_tokens' => $tokens]]));
            $this->api('POST', '/v1/embeddings', ['model' => 'Qwen3-Embedding-8B', 'input' => 'x'], $key);
        }
        $list = $this->api('GET', '/api/v1/usage?limit=1', null, $key);
        self::assertTrue($list['has_more']);
        self::assertSame(200, $list['data'][0]['prompt_tokens']);
        $next = $this->api('GET', '/api/v1/usage?limit=1&starting_after='.$list['next_cursor'], null, $key);
        self::assertSame(100, $next['data'][0]['prompt_tokens']);
        $agg = $this->api('GET', '/api/v1/usage?group_by=model', null, $key);
        self::assertSame(300, $agg['data'][0]['prompt_tokens']);
        self::assertSame('0.000045', $agg['data'][0]['cost']);
        $one = $this->api('GET', '/api/v1/usage/'.$list['data'][0]['id'], null, $key);
        self::assertSame('1.5', $one['prices']['markup_factor']);
        $this->api('GET', '/api/v1/usage/'.$list['data'][0]['id'], null, $this->createCustomer()['key']);
        self::assertSame(404, $this->httpStatus(), 'not visible for other customers');

        $settings = $this->api('PUT', '/api/v1/notification-settings', ['threshold_percent' => 70, 'webhook_url' => 'https://hooks.example.com/bluebot'], $key);
        self::assertSame(70, $settings['threshold_percent']);
        self::assertStringStartsWith('whsec_', $settings['webhook_secret']);
        $settings = $this->api('GET', '/api/v1/notification-settings', null, $key);
        self::assertArrayNotHasKey('webhook_secret', $settings);
        self::assertTrue($settings['webhook_secret_set']);
    }

    public function testAccountDeletionPseudonymizesAndRevokesKeys(): void
    {
        $c = $this->createCustomer();
        $this->topup($c['customer']->id, WalletType::Text, '3');
        $this->api('DELETE', '/api/v1/account', null, $c['key']);
        self::assertSame(400, $this->httpStatus(), 'confirmation required');
        $this->api('DELETE', '/api/v1/account', ['confirm' => true], $c['key']);
        self::assertSame(202, $this->httpStatus());
        $this->api('GET', '/api/v1/account', null, $c['key']);
        self::assertSame(401, $this->httpStatus());

        $db = static::getContainer()->get('doctrine.dbal.default_connection');
        $row = $db->fetchAssociative('SELECT email, name, status FROM customer WHERE id = ?', [$c['customer']->id]);
        self::assertIsArray($row);
        self::assertSame('deleted', $row['status']);
        self::assertStringStartsWith('deleted+', $row['email']);
        self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM ledger_entry l JOIN wallet w ON w.id = l.wallet_id WHERE w.customer_id = ?', [$c['customer']->id]), 'ledger kept');
    }

    public function testHealthAndErrorFormats(): void
    {
        $res = $this->api('GET', '/health');
        self::assertSame('ok', $res['status']);
        $res = $this->api('GET', '/api/v1/does-not-exist', null, $this->createCustomer()['key']);
        self::assertSame(404, $this->httpStatus());
        self::assertSame('application/problem+json', $this->header('Content-Type'));
        $this->api('POST', '/v1/chat/completions', str_repeat('x', 10), null, ['Content-Length' => (string) (5 * 1024 * 1024)]);
        self::assertSame(413, $this->httpStatus());
    }
}
