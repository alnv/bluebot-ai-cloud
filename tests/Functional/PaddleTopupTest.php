<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Domain\Wallet\WalletType;
use App\Entity\Customer;
use App\Entity\Topup;
use App\Infrastructure\Paddle\PaddleSignatureVerifier;
use App\Message\ProcessPaddleEvent;
use App\Service\Billing\PaddleEventProcessor;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\MockHttp;
use Symfony\Component\Uid\Uuid;

final class PaddleTopupTest extends ApiTestCase
{
    private const SECRET = 'pdl_ntfset_test_secret';

    /** @return array{topup_id: string, txn: string, key: string, customer_id: string} */
    private function createTopup(string $package = 'prosearch_25', ?string $wallet = null): array
    {
        $c = $this->createCustomer(null, Customer::TYPE_BUSINESS);
        $txn = 'txn_'.strtolower(substr(Uuid::v4()->toBase58(), 0, 20));
        MockHttp::queue('paddle',
            MockHttp::json(['data' => ['id' => 'ctm_test123']], 201),
            MockHttp::json(['data' => ['id' => 'biz_test123']], 201),
            MockHttp::json(['data' => ['id' => $txn, 'status' => 'draft', 'checkout' => ['url' => 'http://localhost:8010/checkout?_ptxn='.$txn]]], 201),
        );
        $body = ['package_id' => $package];
        if (null !== $wallet) {
            $body['wallet'] = $wallet;
        }
        $res = $this->api('POST', '/api/v1/topups', $body, $c['key'], ['Idempotency-Key' => 'k-'.$txn]);
        self::assertSame(201, $this->httpStatus(), json_encode($res) ?: '');

        return ['topup_id' => $res['id'], 'txn' => $txn, 'key' => $c['key'], 'customer_id' => $c['customer']->id];
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function webhook(string $type, array $data, ?string $eventId = null, ?string $signature = null): array
    {
        $body = (string) json_encode([
            'event_id' => $eventId ?? 'evt_'.Uuid::v4()->toBase58(),
            'event_type' => $type,
            'occurred_at' => '2026-11-25T10:00:00.000000Z',
            'notification_id' => 'ntf_1',
            'data' => $data,
        ]);
        $this->api('POST', '/webhooks/paddle', $body, null, ['Paddle-Signature' => $signature ?? PaddleSignatureVerifier::sign($body, self::SECRET, time())]);
        $result = json_decode((string) $this->client->getResponse()->getContent(), true);
        // simulate the async worker
        foreach ($this->dispatched(ProcessPaddleEvent::class) as $message) {
            \assert($message instanceof ProcessPaddleEvent);
            static::getContainer()->get(PaddleEventProcessor::class)->process($message->eventId);
        }

        return \is_array($result) ? $result : [];
    }

    /**
     * @param array<string, string> $customData
     *
     * @return array<string, mixed>
     */
    private function completed(string $txn, string $priceId = 'pri_prosearch_25', string $subtotal = '2500', array $customData = []): array
    {
        return [
            'id' => $txn,
            'status' => 'completed',
            'customer_id' => 'ctm_test123',
            'currency_code' => 'EUR',
            'custom_data' => $customData,
            'items' => [['price' => ['id' => $priceId], 'quantity' => 1]],
            'details' => ['totals' => ['subtotal' => $subtotal, 'tax' => '475', 'total' => (string) ((int) $subtotal + 475)]],
        ];
    }

    public function testCreateTopupReturnsCheckoutUrlAndSendsCorrectDataToPaddle(): void
    {
        $t = $this->createTopup();
        $requests = MockHttp::$requests['paddle'];
        self::assertSame('https://sandbox-api.paddle.com/customers', $requests[0]['url']);
        self::assertStringEndsWith('/customers/ctm_test123/businesses', $requests[1]['url']);
        self::assertSame(['name' => 'Test GmbH', 'tax_identifier' => 'DE123456789'], $requests[1]['body']);
        $txnBody = $requests[2]['body'];
        self::assertSame([['price_id' => 'pri_prosearch_25', 'quantity' => 1]], $txnBody['items']);
        self::assertSame('EUR', $txnBody['currency_code']);
        self::assertSame('biz_test123', $txnBody['business_id']);
        self::assertSame(['customer_id' => $t['customer_id'], 'wallet_type' => 'prosearch', 'package_id' => 'prosearch_25', 'topup_id' => $t['topup_id']], $txnBody['custom_data']);
        self::assertSame('http://localhost:8010/checkout', $txnBody['checkout']['url']);
        self::assertContains('Paddle-Version: 1', $requests[2]['headers']);

        $res = $this->api('GET', '/api/v1/topups/'.$t['topup_id'], null, $t['key']);
        self::assertSame('pending', $res['status']);
        self::assertSame('prosearch', $res['wallet']);
        self::assertSame('prosearch_25', $res['package_id']);
        self::assertStringContainsString('_ptxn='.$t['txn'], $res['checkout_url']);
    }

    public function testListLeavesOutPendingTopupsUnlessAskedFor(): void
    {
        $t = $this->createTopup('prosearch_10', 'prosearch');

        self::assertSame([], $this->api('GET', '/api/v1/topups', null, $t['key'])['data']);

        $pending = $this->api('GET', '/api/v1/topups?status=pending', null, $t['key'])['data'];
        self::assertCount(1, $pending);
        self::assertSame($t['topup_id'], $pending[0]['id']);
    }

    public function testLegacyCheckoutAliasesUseCanonicalPackageAndWallet(): void
    {
        $t = $this->createTopup('embedding_50', 'embedding');
        $requests = MockHttp::$requests['paddle'];
        self::assertSame([['price_id' => 'pri_prosearch_50', 'quantity' => 1]], $requests[2]['body']['items']);
        self::assertSame('prosearch', $requests[2]['body']['custom_data']['wallet_type']);
        self::assertSame('prosearch_50', $requests[2]['body']['custom_data']['package_id']);

        $topup = $this->api('GET', '/api/v1/topups/'.$t['topup_id'], null, $t['key']);
        self::assertSame('prosearch', $topup['wallet']);
        self::assertSame('prosearch_50', $topup['package_id']);
    }

    public function testIdempotencyKeyReplaysWithoutSecondTransaction(): void
    {
        $c = $this->createCustomer();
        MockHttp::queue('paddle', MockHttp::json(['data' => ['id' => 'ctm_x']], 201), MockHttp::json(['data' => ['id' => 'txn_x1', 'checkout' => ['url' => 'u']]], 201));
        $first = $this->api('POST', '/api/v1/topups', ['package_id' => 'embedding_10'], $c['key'], ['Idempotency-Key' => 'same']);
        $second = $this->api('POST', '/api/v1/topups', ['package_id' => 'embedding_10'], $c['key'], ['Idempotency-Key' => 'same']);
        self::assertSame($first, $second);
        self::assertSame('true', $this->header('Idempotent-Replayed'));
        self::assertCount(2, MockHttp::$requests['paddle'], 'no second Paddle transaction');

        $this->api('POST', '/api/v1/topups', ['package_id' => 'embedding_25'], $c['key'], ['Idempotency-Key' => 'same']);
        self::assertSame(422, $this->httpStatus(), 'same key, different body');
    }

    public function testOnlyConfiguredPackagesAreAccepted(): void
    {
        $c = $this->createCustomer();
        foreach (['text_13', 'text_100', 'embedding_100', 'prosearch_100'] as $package) {
            $res = $this->api('POST', '/api/v1/topups', ['package_id' => $package], $c['key']);
            self::assertSame(422, $this->httpStatus());
            self::assertArrayHasKey('package_id', $res['violations']);
        }
        $res = $this->api('POST', '/api/v1/topups', ['package_id' => 'prosearch_10', 'wallet' => 'other'], $c['key']);
        self::assertSame(422, $this->httpStatus());
        self::assertArrayHasKey('wallet', $res['violations']);
        $res = $this->api('GET', '/api/v1/topup-packages', null, $c['key']);
        self::assertSame(['prosearch_10', 'prosearch_25', 'prosearch_50'], array_column($res['data'], 'id'));
        self::assertSame(['prosearch', 'prosearch', 'prosearch'], array_column($res['data'], 'wallet'));
    }

    public function testHistoricalCheckoutUsesSnapshotForCompletionAndRefund(): void
    {
        $c = $this->createCustomer();
        $topup = new Topup($c['customer'], 'embedding', 'embedding_100', 100_000_000, 'pri_retired_embedding_100', new \DateTimeImmutable());
        $topup->paddleTransactionId = 'txn_'.Uuid::v4()->toBase58();
        $em = static::getContainer()->get('doctrine')->getManager();
        $em->persist($topup);
        $em->flush();

        $customerId = $c['customer']->id;
        $txn = $topup->paddleTransactionId;
        foreach ([['pri_prosearch_50', '10000', 'embedding'], ['pri_retired_embedding_100', '5000', 'embedding'], ['pri_retired_embedding_100', '10000', 'prosearch']] as [$price, $amount, $wallet]) {
            $this->webhook('transaction.completed', $this->completed($txn, $price, $amount, ['wallet_type' => $wallet, 'topup_id' => $topup->id]));
            self::assertSame(0, $this->wallet($customerId, WalletType::Prosearch)['balance']);
        }
        $result = $this->webhook('transaction.completed', $this->completed($txn, 'pri_retired_embedding_100', '10000', ['wallet_type' => 'embedding', 'topup_id' => $topup->id]));
        self::assertSame(200, $this->httpStatus(), json_encode($result) ?: '');
        self::assertSame(100_000_000, $this->wallet($customerId, WalletType::Prosearch)['balance']);

        $this->webhook('adjustment.updated', ['id' => 'adj_legacy', 'action' => 'refund', 'transaction_id' => $txn, 'status' => 'approved', 'totals' => ['subtotal' => '10000']]);
        $wallet = $this->wallet($customerId, WalletType::Prosearch);
        self::assertSame(0, $wallet['balance']);
        $response = $this->api('GET', '/api/v1/topups/'.$topup->id, null, $c['key']);
        self::assertSame('refunded', $response['status']);
        self::assertSame('prosearch', $response['wallet']);
        self::assertSame('embedding_100', $response['package_id']);
        $this->assertWalletConsistent($wallet['id']);
    }

    public function testCompletedWebhookCreditsOnceEvenWhenDeliveredTwice(): void
    {
        $t = $this->createTopup();
        $eventId = 'evt_'.Uuid::v4()->toBase58();
        $res = $this->webhook('transaction.completed', $this->completed($t['txn'], customData: ['topup_id' => $t['topup_id']]), $eventId);
        self::assertSame(200, $this->httpStatus());
        self::assertFalse($res['duplicate']);
        self::assertSame(25_000_000, $this->wallet($t['customer_id'])['balance']);
        self::assertSame(25_000_000, $this->wallet($t['customer_id'])['balance_after_last_topup']);

        $res = $this->webhook('transaction.completed', $this->completed($t['txn']), $eventId);
        self::assertSame(200, $this->httpStatus());
        self::assertTrue($res['duplicate']);
        // a different event for the same transaction must not credit again either
        $this->webhook('transaction.completed', $this->completed($t['txn']));
        self::assertSame(25_000_000, $this->wallet($t['customer_id'])['balance']);

        $topup = $this->api('GET', '/api/v1/topups/'.$t['topup_id'], null, $t['key']);
        self::assertSame('completed', $topup['status']);
        self::assertNull($topup['checkout_url']);
        $lots = $this->api('GET', '/api/v1/wallets/prosearch/lots', null, $t['key']);
        self::assertCount(1, $lots['data']);
        self::assertSame('25.000000', $lots['data'][0]['original_amount']);
        $this->assertWalletConsistent($this->wallet($t['customer_id'])['id']);
    }

    public function testManipulatedPriceOrAmountIsRejected(): void
    {
        $t = $this->createTopup();
        $this->webhook('transaction.completed', $this->completed($t['txn'], 'pri_prosearch_50', '5000'));
        $this->webhook('transaction.completed', $this->completed($t['txn'], 'pri_prosearch_25', '100'));
        $this->webhook('transaction.completed', $this->completed($t['txn'], 'pri_unknown'));
        $this->webhook('transaction.completed', $this->completed('txn_unknown000000000000000'));
        $this->webhook('transaction.completed', ['currency_code' => 'USD'] + $this->completed($t['txn']));
        $this->webhook('transaction.completed', ['items' => [['price' => ['id' => 'pri_prosearch_25'], 'quantity' => 2]]] + $this->completed($t['txn']));
        self::assertSame(0, $this->wallet($t['customer_id'])['balance']);
        $errors = static::getContainer()->get('doctrine.dbal.default_connection')->fetchFirstColumn('SELECT error FROM paddle_event WHERE error IS NOT NULL');
        self::assertGreaterThanOrEqual(6, \count($errors));
    }

    public function testInvalidSignatureIsRejected(): void
    {
        $this->webhook('transaction.completed', ['id' => 'txn_x'], null, 'ts='.time().';h1=deadbeef');
        self::assertSame(401, $this->httpStatus());
        $this->webhook('transaction.completed', ['id' => 'txn_x'], null, '');
        self::assertSame(401, $this->httpStatus());
    }

    public function testRefundAndChargebackAreBookedAgainstTheLot(): void
    {
        $t = $this->createTopup();
        $this->webhook('transaction.completed', $this->completed($t['txn']));
        $adj = ['id' => 'adj_1', 'action' => 'refund', 'type' => 'partial', 'transaction_id' => $t['txn'], 'status' => 'pending_approval', 'totals' => ['subtotal' => '1000', 'tax' => '190', 'total' => '1190']];

        $this->webhook('adjustment.created', $adj);
        self::assertSame(25_000_000, $this->wallet($t['customer_id'])['balance'], 'pending refunds are not booked');

        $this->webhook('adjustment.updated', ['status' => 'approved'] + $adj);
        $this->webhook('adjustment.updated', ['status' => 'approved'] + $adj); // different event, same adjustment
        self::assertSame(15_000_000, $this->wallet($t['customer_id'])['balance']);
        self::assertSame('partially_refunded', $this->api('GET', '/api/v1/topups/'.$t['topup_id'], null, $t['key'])['status']);

        // chargeback of the rest after credit has been used → negative balance blocks requests
        $wallets = static::getContainer()->get(\App\Service\Wallet\WalletService::class);
        $w = $this->wallet($t['customer_id']);
        $wallets->settle($wallets->reserve($w['id'], 14_000_000, null, 'r'), $w['id'], new \App\Service\Wallet\Dto\UsageData($t['customer_id'], null, 'gpt-oss-120b', 'gpt-oss-120b', 'text', 'r', cost: new \App\Domain\Pricing\CostBreakdown(14_000_000, 0, [])));
        $this->webhook('adjustment.created', ['id' => 'adj_2', 'action' => 'chargeback', 'transaction_id' => $t['txn'], 'status' => 'approved', 'totals' => ['subtotal' => '2500']]);
        self::assertSame(1_000_000 - 15_000_000, $this->wallet($t['customer_id'])['balance'], 'only the not yet refunded 15 € are charged back');
        self::assertSame('refunded', $this->api('GET', '/api/v1/topups/'.$t['topup_id'], null, $t['key'])['status']);
        $this->api('POST', '/v1/chat/completions', ['model' => 'gpt-oss-120b', 'messages' => [['role' => 'user', 'content' => 'x']]], $t['key']);
        self::assertSame(402, $this->httpStatus());

        $ledger = $this->api('GET', '/api/v1/wallets/prosearch/ledger', null, $t['key']);
        self::assertSame(['chargeback', 'usage', 'refund', 'topup'], array_column($ledger['data'], 'type'));
        $this->assertWalletConsistent($w['id']);
    }

    public function testInvoiceLinkComesFromPaddle(): void
    {
        $t = $this->createTopup();
        $this->api('GET', '/api/v1/topups/'.$t['topup_id'].'/invoice', null, $t['key']);
        self::assertSame(409, $this->httpStatus(), 'pending top-up has no invoice');

        $this->webhook('transaction.completed', $this->completed($t['txn']));
        MockHttp::queue('paddle', MockHttp::json(['data' => ['url' => 'https://paddle-invoice.example/x.pdf']]));
        $res = $this->api('GET', '/api/v1/topups/'.$t['topup_id'].'/invoice', null, $t['key']);
        self::assertSame(200, $this->httpStatus());
        self::assertSame('https://paddle-invoice.example/x.pdf', $res['url']);
        $last = array_pop(MockHttp::$requests['paddle']);
        self::assertNotNull($last);
        self::assertStringEndsWith('/transactions/'.$t['txn'].'/invoice', $last['url']);
    }

    public function testTopupWithoutBillingScopeIsForbidden(): void
    {
        $c = $this->createCustomer(['inference:text', 'billing:read']);
        $this->api('POST', '/api/v1/topups', ['package_id' => 'text_10'], $c['key']);
        self::assertSame(403, $this->httpStatus());
    }

    public function testCheckoutPageLoadsPaddleJs(): void
    {
        $this->client->request('GET', '/checkout?_ptxn=txn_1');
        self::assertSame(200, $this->httpStatus());
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('https://cdn.paddle.com/paddle/v2/paddle.js', $html);
        self::assertStringContainsString("Paddle.Environment.set('sandbox')", $html);
        self::assertStringContainsString('"test_client_token"', $html);
    }
}
