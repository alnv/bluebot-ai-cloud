<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Domain\Money\MicroCredits;
use App\Entity\Customer;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Plain-text transactional e-mails. Sent asynchronously (SendEmailMessage is routed to the async transport).
 */
final class AppMailer
{
    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly string $appName,
        private readonly string $mailFrom,
        private readonly string $publicUrl,
    ) {
    }

    public function sendVerification(string $to, string $name, string $token, int $ttlHours): void
    {
        $this->send($to, 'Bitte bestätigen Sie Ihre E-Mail-Adresse', <<<TXT
            Hallo {$name},

            vielen Dank für Ihre Registrierung bei {$this->appName}.

            Ihr Bestätigungscode (gültig {$ttlHours} Stunden):

            {$token}

            Bestätigen Sie Ihr Konto per API – Ihr erster API-Key wird dabei genau einmal angezeigt:

            curl -X POST {$this->publicUrl}/api/v1/register/verify \\
              -H 'Content-Type: application/json' \\
              -d '{"token": "{$token}"}'

            Falls Sie sich nicht registriert haben, ignorieren Sie diese E-Mail.
            TXT);
    }

    public function sendAlreadyRegistered(string $to): void
    {
        $this->send($to, 'Registrierungsversuch für Ihr Konto', <<<TXT
            Hallo,

            für diese E-Mail-Adresse existiert bereits ein Konto bei {$this->appName}.

            Wenn Sie Ihren API-Key verloren haben, können Sie einen neuen anfordern:

            curl -X POST {$this->publicUrl}/api/v1/recover -H 'Content-Type: application/json' -d '{"email": "{$to}"}'

            Falls Sie das nicht waren, ignorieren Sie diese E-Mail.
            TXT);
    }

    public function sendRecover(string $to, string $name, string $token, int $ttlHours): void
    {
        $this->send($to, 'Neuen API-Key anfordern', <<<TXT
            Hallo {$name},

            Sie haben einen neuen API-Key angefordert. Ihr Code (gültig {$ttlHours} Stunde(n)):

            {$token}

            curl -X POST {$this->publicUrl}/api/v1/recover/confirm \\
              -H 'Content-Type: application/json' \\
              -d '{"token": "{$token}"}'

            Bestehende Keys bleiben gültig, bis Sie sie widerrufen (DELETE /api/v1/keys/{id}).
            Falls Sie das nicht waren, ignorieren Sie diese E-Mail.
            TXT);
    }

    public function sendThreshold(Customer $customer, string $walletType, int $balance, int $percent): void
    {
        $eur = MicroCredits::toDecimal($balance);
        $this->send($this->recipient($customer), \sprintf('%d %% Ihres %s-Guthabens verbraucht', $percent, $walletType), <<<TXT
            Hallo {$customer->name},

            Sie haben {$percent} % des Guthabens Ihres Wallets "{$walletType}" seit der letzten Aufladung verbraucht.
            Aktuelles Guthaben: {$eur} EUR.

            Jetzt aufladen: POST {$this->publicUrl}/api/v1/topups
            TXT);
    }

    public function sendZero(Customer $customer, string $walletType): void
    {
        $this->send($this->recipient($customer), \sprintf('Ihr %s-Guthaben ist aufgebraucht', $walletType), <<<TXT
            Hallo {$customer->name},

            das Guthaben Ihres Wallets "{$walletType}" ist aufgebraucht. Anfragen werden mit HTTP 402 abgelehnt, bis Sie aufladen.

            Jetzt aufladen: POST {$this->publicUrl}/api/v1/topups
            TXT);
    }

    public function sendExpiryReminder(Customer $customer, string $walletType, int $amount, \DateTimeImmutable $expiresAt, int $days): void
    {
        $eur = MicroCredits::toDecimal($amount);
        $date = $expiresAt->format('d.m.Y H:i').' UTC';
        $this->send($this->recipient($customer), \sprintf('Guthaben verfällt in %d Tagen', $days), <<<TXT
            Hallo {$customer->name},

            {$eur} EUR Guthaben in Ihrem Wallet "{$walletType}" verfallen am {$date}.
            Details: GET {$this->publicUrl}/api/v1/wallets/{$walletType}/lots
            TXT);
    }

    public function sendTest(Customer $customer): void
    {
        $this->send($this->recipient($customer), 'Testbenachrichtigung', "Hallo {$customer->name},\n\ndies ist eine Testbenachrichtigung von {$this->appName}.\n");
    }

    private function recipient(Customer $customer): string
    {
        return $customer->notificationEmail ?? $customer->email;
    }

    private function send(string $to, string $subject, string $text): void
    {
        $this->mailer->send((new Email())
            ->from(Address::create($this->mailFrom))
            ->to($to)
            ->subject(\sprintf('[%s] %s', $this->appName, $subject))
            ->text($text));
    }
}
