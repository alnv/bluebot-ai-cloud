<?php

declare(strict_types=1);

namespace App\Controller\Account;

use App\Controller\AbstractApiController;
use App\Http\JsonInput;
use App\Service\Account\ApiKeyService;
use App\Service\Account\CustomerProfile;
use App\Service\Account\RegistrationService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Public endpoints. Responses are identical whether or not an address is registered (no enumeration).
 */
#[Route('/api/v1')]
final class RegistrationController extends AbstractApiController
{
    private const ACCEPTED = 'If the data is valid, we have sent an e-mail with further instructions.';

    public function __construct(private readonly RegistrationService $registration, private readonly CustomerProfile $profile)
    {
    }

    #[Route('/register', methods: ['POST'])]
    public function register(Request $request): JsonResponse
    {
        $this->registration->register(JsonInput::fromRequest($request), (string) $request->getClientIp());

        return $this->ok(['status' => 'accepted', 'message' => self::ACCEPTED], 202);
    }

    #[Route('/register/verify', methods: ['POST'])]
    public function verify(Request $request): JsonResponse
    {
        $in = JsonInput::fromRequest($request);
        $token = $in->string('token', true, 200);
        $in->assertValid();
        $result = $this->registration->verify((string) $token);

        return $this->ok([
            'status' => 'active',
            'customer' => $this->profile->toArray($result['customer']),
            'api_key' => ApiKeyService::toArray($result['key'], $result['plain']),
        ], 201);
    }

    #[Route('/register/resend', methods: ['POST'])]
    public function resend(Request $request): JsonResponse
    {
        $in = JsonInput::fromRequest($request);
        $email = $in->email('email');
        $in->assertValid();
        $this->registration->resend((string) $email);

        return $this->ok(['status' => 'accepted', 'message' => self::ACCEPTED], 202);
    }

    #[Route('/recover', methods: ['POST'])]
    public function recover(Request $request): JsonResponse
    {
        $in = JsonInput::fromRequest($request);
        $email = $in->email('email');
        $in->assertValid();
        $this->registration->recover((string) $email);

        return $this->ok(['status' => 'accepted', 'message' => self::ACCEPTED], 202);
    }

    #[Route('/recover/confirm', methods: ['POST'])]
    public function confirmRecover(Request $request): JsonResponse
    {
        $in = JsonInput::fromRequest($request);
        $token = $in->string('token', true, 200);
        $name = $in->string('name', false, 100);
        $in->assertValid();
        $result = $this->registration->confirmRecover((string) $token, $name);

        return $this->ok(['api_key' => ApiKeyService::toArray($result['key'], $result['plain'])], 201);
    }
}
