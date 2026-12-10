<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Content\ContentRepository;
use App\Domain\Money\MicroCredits;
use App\Entity\Customer;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\File;
use Twig\Environment;

/**
 * Transactional e-mails as HTML (design of the website) plus a plain-text part.
 * Templates: templates/email/<name>.html.twig and <name>.txt.twig.
 * Customers use the service through a CMS extension: the mails point to the wallet there, not to the API.
 * Sent asynchronously (SendEmailMessage is routed to the async transport).
 */
final class AppMailer
{
    private const LOGO_CID = 'logo@bluebot-ai-cloud';

    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly Environment $twig,
        private readonly ContentRepository $content,
        private readonly string $appName,
        private readonly string $mailFrom,
        private readonly string $publicUrl,
    ) {
    }

    public function sendVerification(string $to, string $name, string $token, int $ttlHours): void
    {
        $this->send($to, 'Ihr Bestätigungscode für '.$this->appName, 'verification', [
            'name' => $name,
            'token' => $token,
            'ttl_hours' => $ttlHours,
        ]);
    }

    public function sendRecover(string $to, string $name, string $token, int $ttlHours): void
    {
        $this->send($to, 'Ihr Code zum Verbinden Ihres Kontos', 'recover', [
            'name' => $name,
            'token' => $token,
            'ttl_hours' => $ttlHours,
        ]);
    }

    /** $walletType is kept for the callers: there is one wallet only, so the mail does not name it. */
    public function sendThreshold(Customer $customer, string $walletType, int $balance, int $percent): void
    {
        $this->send($this->recipient($customer), \sprintf('%d %% Ihres Guthabens verbraucht', $percent), 'threshold', [
            'name' => $customer->name,
            'percent' => $percent,
            'balance' => self::eur($balance),
        ]);
    }

    public function sendZero(Customer $customer, string $walletType): void
    {
        $this->send($this->recipient($customer), 'Ihr Guthaben ist aufgebraucht', 'zero', [
            'name' => $customer->name,
        ]);
    }

    public function sendTest(Customer $customer): void
    {
        $this->send($this->recipient($customer), 'Testbenachrichtigung', 'test', [
            'name' => $customer->name,
        ]);
    }

    /** German money format with two decimals, e.g. 1234567890 micro → "1.234,57 €". */
    public static function eur(int $micro): string
    {
        return number_format((float) MicroCredits::toDecimal($micro), 2, ',', '.')."\u{a0}€";
    }

    private function recipient(Customer $customer): string
    {
        return $customer->notificationEmail ?? $customer->email;
    }

    /** @param array<string, mixed> $context */
    private function send(string $to, string $subject, string $template, array $context): void
    {
        $context += [
            'subject' => $subject,
            'app_name' => $this->appName,
            'public_url' => rtrim($this->publicUrl, '/'),
            'support_email' => $this->content->get('site')['contact']['email'] ?? Address::create($this->mailFrom)->getAddress(),
            'logo_src' => 'cid:'.self::LOGO_CID,
        ];

        $this->mailer->send((new Email())
            ->from(Address::create($this->mailFrom))
            ->to($to)
            ->subject($subject)
            ->text($this->twig->render('email/'.$template.'.txt.twig', $context))
            ->html($this->twig->render('email/'.$template.'.html.twig', $context))
            ->addPart((new DataPart(new File(\dirname(__DIR__, 3).'/templates/email/logo.png'), 'logo.png', 'image/png'))->asInline()->setContentId(self::LOGO_CID)));
    }
}
