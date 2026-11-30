<?php

declare(strict_types=1);

namespace App\Controller\Account;

use App\Controller\AbstractApiController;
use App\Domain\Security\Scope;
use App\Domain\Wallet\WalletType;
use App\Http\ApiException;
use App\Http\JsonInput;
use App\Security\ApiKeyGenerator;
use App\Security\SecretBox;
use App\Service\Account\AccountService;
use App\Service\Account\CustomerProfile;
use App\Service\Notification\NotificationService;
use App\Service\Wallet\WalletService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/v1')]
final class AccountController extends AbstractApiController
{
    public function __construct(
        private readonly CustomerProfile $profile,
        private readonly AccountService $accounts,
        private readonly WalletService $wallets,
        private readonly NotificationService $notifications,
        private readonly SecretBox $secretBox,
        private readonly string $publicUrl,
    ) {
    }

    #[Route('/account', methods: ['GET'])]
    public function show(): JsonResponse
    {
        $this->requireScope(Scope::BillingRead->value);
        $customer = $this->customer();

        return $this->ok($this->profile->toArray($customer, $this->walletSummary($customer->id)));
    }

    #[Route('/account', methods: ['PATCH'])]
    public function update(Request $request): JsonResponse
    {
        $this->requireScope(Scope::BillingWrite->value);
        $customer = $this->customer();
        $in = JsonInput::fromRequest($request);
        if ($in->has('email')) {
            $in->add('email', 'The e-mail address cannot be changed via the API. Please contact support.');
        }
        $data = $this->profile->readProfile($in, false, $customer);
        $in->assertValid();
        $this->profile->apply($customer, $data);
        $this->em->flush();

        return $this->ok($this->profile->toArray($customer, $this->walletSummary($customer->id)));
    }

    #[Route('/account', methods: ['DELETE'])]
    public function delete(Request $request): JsonResponse
    {
        $this->requireScope(Scope::BillingWrite->value);
        $this->requireScope(Scope::KeysManage->value);
        $customer = $this->customer();
        $in = JsonInput::fromRequest($request, true);
        if (true !== $in->bool('confirm', false)) {
            throw ApiException::badRequest('Send {"confirm": true} to delete the account. Remaining credit is forfeited and all API keys are revoked.', 'confirmation_required', 'confirm');
        }
        $this->accounts->delete($customer);

        return $this->ok([
            'status' => 'deleted',
            'message' => 'Your personal data has been deleted and all API keys were revoked. Booking records are kept pseudonymized for statutory retention periods.',
        ], 202);
    }

    #[Route('/notification-settings', methods: ['GET'])]
    public function notificationSettings(): JsonResponse
    {
        $this->requireScope(Scope::BillingRead->value);

        return $this->ok($this->settingsArray($this->customer()));
    }

    #[Route('/notification-settings', methods: ['PUT'])]
    public function updateNotificationSettings(Request $request): JsonResponse
    {
        $this->requireScope(Scope::BillingWrite->value);
        $customer = $this->customer();
        $in = JsonInput::fromRequest($request);
        $threshold = $in->int('threshold_percent', false, 1, 99);
        $notifyOnZero = $in->bool('notify_on_zero', false);
        $email = $in->has('email') ? $in->email('email', false) : false;
        $webhookUrl = $in->has('webhook_url') ? $in->string('webhook_url', false, 500) : false;
        $secret = $in->string('webhook_secret', false, 200, 16);
        if (\is_string($webhookUrl) && !$this->isAllowedWebhookUrl($webhookUrl)) {
            $in->add('webhook_url', 'The webhook URL must be an absolute https:// URL.');
        }
        $in->assertValid();

        if (null !== $threshold) {
            $customer->notificationThresholdPercent = $threshold;
        }
        if (null !== $notifyOnZero) {
            $customer->notifyOnZero = $notifyOnZero;
        }
        if (false !== $email) {
            $customer->notificationEmail = $email;
        }
        $newSecret = null;
        if (false !== $webhookUrl) {
            $customer->webhookUrl = $webhookUrl;
            if (null === $webhookUrl) {
                $customer->webhookSecretEncrypted = null;
            } elseif (null === $customer->webhookSecretEncrypted || null !== $secret) {
                $newSecret = $secret ?? 'whsec_'.ApiKeyGenerator::randomString(40);
                $customer->webhookSecretEncrypted = $this->secretBox->encrypt($newSecret);
            }
        } elseif (null !== $secret && null !== $customer->webhookUrl) {
            $newSecret = $secret;
            $customer->webhookSecretEncrypted = $this->secretBox->encrypt($secret);
        }
        $this->em->flush();

        $data = $this->settingsArray($customer);
        if (null !== $newSecret && null === $secret) {
            $data['webhook_secret'] = $newSecret;
            $data['notice'] = 'Store the webhook secret securely. It is shown only once.';
        }

        return $this->ok($data);
    }

    #[Route('/notification-settings/test', methods: ['POST'])]
    public function testNotification(): JsonResponse
    {
        $this->requireScope(Scope::BillingWrite->value);
        $this->notifications->sendTest($this->customer());

        return $this->ok(['status' => 'queued'], 202);
    }

    /** @return array<string, mixed> */
    private function settingsArray(\App\Entity\Customer $c): array
    {
        return [
            'object' => 'notification_settings',
            'threshold_percent' => $c->notificationThresholdPercent,
            'notify_on_zero' => $c->notifyOnZero,
            'email' => $c->notificationEmail ?? $c->email,
            'webhook_url' => $c->webhookUrl,
            'webhook_secret_set' => null !== $c->webhookSecretEncrypted,
            'webhook_signature' => 'X-Bluebot-Signature: t=<unix>,v1=<hex HMAC-SHA256(secret, "<t>.<raw body>")>',
        ];
    }

    private function isAllowedWebhookUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (!\is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return false;
        }

        // http is only accepted while the service itself runs on http (local development).
        return 'https' === $parts['scheme'] || ('http' === $parts['scheme'] && str_starts_with($this->publicUrl, 'http://'));
    }

    /** @return array<string, array{balance: int, reserved: int}> */
    private function walletSummary(string $customerId): array
    {
        $out = [];
        foreach (WalletType::cases() as $type) {
            $w = $this->wallets->getWallet($customerId, $type);
            $out[$type->value] = ['balance' => $w['balance'], 'reserved' => $w['reserved']];
        }

        return $out;
    }
}
