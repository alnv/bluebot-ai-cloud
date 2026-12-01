<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Domain\Pricing\CostBreakdown;
use App\Domain\Wallet\WalletType;
use App\Service\Notification\NotificationService;
use App\Service\Wallet\Dto\UsageData;
use App\Service\Wallet\WalletService;
use App\Tests\Support\Fixtures;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Mime\Email;

final class NotificationServiceTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use Fixtures;

    protected function setUp(): void
    {
        self::bootKernel();
    }

    private function spend(string $customerId, int $amount): void
    {
        $wallets = self::getContainer()->get(WalletService::class);
        $w = $wallets->getWallet($customerId, WalletType::Prosearch);
        $wallets->settle($wallets->reserve($w['id'], $amount, null, 'r'), $w['id'], new UsageData($customerId, null, 'gpt-oss-120b', 'gpt-oss-120b', 'text', 'r', cost: new CostBreakdown($amount, 0, [])));
    }

    /** @return list<string> subjects of queued e-mails */
    private function mails(): array
    {
        /** @var InMemoryTransport $transport */
        $transport = self::getContainer()->get('test.messenger.transport.async');
        $subjects = [];
        foreach ($transport->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof SendEmailMessage && ($email = $message->getMessage()) instanceof Email) {
                $subjects[] = (string) $email->getSubject();
            }
        }

        return $subjects;
    }

    public function testEightyPercentNotificationIsSentOnceAndResetByTopup(): void
    {
        $c = $this->createCustomer();
        $id = $c['customer']->id;
        $this->topup($id, WalletType::Prosearch, '25');
        $walletId = $this->wallet($id)['id'];
        $svc = self::getContainer()->get(NotificationService::class);

        $this->spend($id, 19_999_999); // 5.000001 € left → not yet
        self::assertSame([], $svc->checkWallet($walletId));
        $this->spend($id, 1); // exactly 5 € = 20 % left
        self::assertSame(['threshold'], $svc->checkWallet($walletId));
        $this->spend($id, 1_000_000);
        self::assertSame([], $svc->checkWallet($walletId), 'only once');
        self::assertCount(1, array_filter($this->mails(), static fn (string $s) => str_contains($s, '80 %')));

        // next top-up resets the trigger; base is now balance after top-up (4 + 10 = 14 €)
        $this->topup($id, WalletType::Prosearch, '10');
        self::assertNull($this->wallet($id)['threshold_notified_at']);
        self::assertSame(14_000_000, $this->wallet($id)['balance_after_last_topup']);
        $this->spend($id, 11_000_000); // 3 € left > 2.8 €
        self::assertSame([], $svc->checkWallet($walletId));
        $this->spend($id, 200_000);    // 2.8 € left
        self::assertSame(['threshold'], $svc->checkWallet($walletId));
    }

    public function testZeroBalanceNotification(): void
    {
        $c = $this->createCustomer();
        $id = $c['customer']->id;
        $this->topup($id, WalletType::Prosearch, '1');
        $walletId = $this->wallet($id)['id'];
        $this->spend($id, 1_000_000);
        $svc = self::getContainer()->get(NotificationService::class);
        self::assertSame(['threshold', 'zero'], $svc->checkWallet($walletId));
        self::assertSame([], $svc->checkWallet($walletId));
    }

    public function testCustomThresholdPerCustomer(): void
    {
        $c = $this->createCustomer();
        $c['customer']->notificationThresholdPercent = 50;
        self::getContainer()->get('doctrine')->getManager()->flush();
        $id = $c['customer']->id;
        $this->topup($id, WalletType::Prosearch, '10');
        $this->spend($id, 5_000_000);
        self::assertSame(['threshold'], self::getContainer()->get(NotificationService::class)->checkWallet($this->wallet($id)['id']));
    }

    public function testExpiryRemindersAt30And7DaysOnlyOnceEach(): void
    {
        self::mockTime('2026-01-01 12:00:00');
        $c = $this->createCustomer();
        $id = $c['customer']->id;
        $this->topup($id, WalletType::Prosearch, '10'); // expires 2027-01-01 12:00
        $svc = self::getContainer()->get(NotificationService::class);

        self::mockTime('2026-12-01 11:59:00'); // 31 days before
        self::assertSame(0, $svc->sendExpiryReminders());
        self::mockTime('2026-12-02 12:00:00'); // 30 days before
        self::assertSame(1, $svc->sendExpiryReminders());
        self::assertSame(0, $svc->sendExpiryReminders(), 'not twice');
        self::mockTime('2026-12-20 12:00:00');
        self::assertSame(0, $svc->sendExpiryReminders());
        self::mockTime('2026-12-25 12:00:00'); // 7 days before
        self::assertSame(1, $svc->sendExpiryReminders());
        self::assertSame(0, $svc->sendExpiryReminders());

        $subjects = array_values(array_filter($this->mails(), static fn (string $s) => str_contains($s, 'verfällt')));
        self::assertCount(2, $subjects);
        self::assertStringContainsString('30 Tagen', $subjects[0]);
        self::assertStringContainsString('7 Tagen', $subjects[1]);
    }

    public function testEmptyLotsGetNoReminder(): void
    {
        self::mockTime('2026-01-01 12:00:00');
        $c = $this->createCustomer();
        $this->topup($c['customer']->id, WalletType::Prosearch, '1');
        $this->spend($c['customer']->id, 1_000_000);
        self::mockTime('2026-12-30 12:00:00');
        self::assertSame(0, self::getContainer()->get(NotificationService::class)->sendExpiryReminders());
    }
}
