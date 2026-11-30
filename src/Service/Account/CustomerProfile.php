<?php

declare(strict_types=1);

namespace App\Service\Account;

use App\Domain\Money\MicroCredits;
use App\Entity\Customer;
use App\Http\JsonInput;

/**
 * Reads/validates/serializes customer master data (B2C/B2B).
 */
final class CustomerProfile
{
    /**
     * @return array<string, mixed> validated fields present in the input
     */
    public function readProfile(JsonInput $in, bool $creating, ?Customer $current = null): array
    {
        $data = [];
        if ($creating || $in->has('customer_type')) {
            $data['customer_type'] = $in->choice('customer_type', [Customer::TYPE_CONSUMER, Customer::TYPE_BUSINESS], $creating);
        }
        if ($creating || $in->has('name')) {
            $data['name'] = $in->string('name', $creating, 200);
        }
        foreach (['company_name' => 200, 'vat_id' => 32] as $field => $max) {
            if ($in->has($field)) {
                $data[$field] = $in->string($field, false, $max);
            }
        }
        if (isset($data['vat_id'])) {
            $data['vat_id'] = strtoupper((string) preg_replace('/[\s.\-]/', '', (string) $data['vat_id']));
            if (!preg_match('/^[A-Z]{2}[A-Z0-9]{2,13}$/', $data['vat_id'])) {
                $in->add('vat_id', 'This value is not a valid VAT ID (e.g. DE123456789).');
            }
        }
        if ($in->has('billing_address')) {
            $address = $in->object('billing_address', false);
            if (null !== $address) {
                $clean = [];
                foreach (['line1' => 200, 'line2' => 200, 'postal_code' => 20, 'city' => 100, 'region' => 100, 'country_code' => 2] as $f => $max) {
                    if (isset($address[$f]) && \is_string($address[$f]) && '' !== trim($address[$f])) {
                        $clean[$f] = mb_substr(trim($address[$f]), 0, $max);
                    }
                }
                if (!isset($clean['country_code']) || !preg_match('/^[A-Z]{2}$/', strtoupper($clean['country_code']))) {
                    $in->add('billing_address.country_code', 'An ISO 3166-1 alpha-2 country code is required.');
                } else {
                    $clean['country_code'] = strtoupper($clean['country_code']);
                }
                $data['billing_address'] = $clean;
            } else {
                $data['billing_address'] = null;
            }
        }

        $type = $data['customer_type'] ?? $current?->customerType;
        $company = \array_key_exists('company_name', $data) ? $data['company_name'] : $current?->companyName;
        if (Customer::TYPE_BUSINESS === $type && (null === $company || '' === $company)) {
            $in->add('company_name', 'Business customers must provide a company name.');
        }

        return $data;
    }

    /** @param array<string, mixed> $data */
    public function apply(Customer $customer, array $data): void
    {
        if (isset($data['customer_type'])) {
            $customer->customerType = (string) $data['customer_type'];
        }
        if (isset($data['name'])) {
            $customer->name = (string) $data['name'];
        }
        if (\array_key_exists('company_name', $data)) {
            $customer->companyName = null !== $data['company_name'] ? (string) $data['company_name'] : null;
        }
        if (\array_key_exists('vat_id', $data)) {
            $customer->vatId = null !== $data['vat_id'] && '' !== $data['vat_id'] ? (string) $data['vat_id'] : null;
        }
        if (\array_key_exists('billing_address', $data)) {
            /** @var array<string, string>|null $address */
            $address = $data['billing_address'];
            $customer->billingAddress = $address;
        }
        if (Customer::TYPE_CONSUMER === $customer->customerType) {
            $customer->companyName = null;
            $customer->vatId = null;
        }
    }

    /**
     * @param array<string, array{balance: int, reserved: int}> $wallets
     *
     * @return array<string, mixed>
     */
    public function toArray(Customer $c, array $wallets = []): array
    {
        $data = [
            'id' => $c->id,
            'object' => 'customer',
            'email' => $c->email,
            'status' => $c->status,
            'customer_type' => $c->customerType,
            'name' => $c->name,
            'company_name' => $c->companyName,
            'vat_id' => $c->vatId,
            'billing_address' => $c->billingAddress,
            'terms_version' => $c->termsVersion,
            'terms_accepted_at' => $c->termsAcceptedAt->format(\DATE_ATOM),
            'privacy_version' => $c->privacyVersion,
            'privacy_accepted_at' => $c->privacyAcceptedAt->format(\DATE_ATOM),
            'created_at' => $c->createdAt->format(\DATE_ATOM),
            'verified_at' => $c->verifiedAt?->format(\DATE_ATOM),
            'data_processing_notice' => 'Requests are processed by OVHcloud AI Endpoints (EU). Prompt and completion contents are not stored by this service.',
        ];
        foreach ($wallets as $type => $w) {
            $data['wallets'][$type] = [
                'balance' => MicroCredits::toDecimal($w['balance']),
                'available' => MicroCredits::toDecimal($w['balance'] - $w['reserved']),
            ];
        }

        return $data;
    }
}
