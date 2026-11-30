<?php

declare(strict_types=1);

namespace App\Controller\Account;

use App\Controller\AbstractApiController;
use App\Domain\Security\Scope;
use App\Entity\ApiKey;
use App\Http\ApiException;
use App\Http\JsonInput;
use App\Service\Account\ApiKeyService;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/v1/keys')]
final class KeyController extends AbstractApiController
{
    public function __construct(private readonly ApiKeyService $keys, private readonly ClockInterface $clock)
    {
    }

    #[Route('', methods: ['GET'])]
    public function list(): JsonResponse
    {
        $this->requireScope(Scope::KeysManage->value);
        $keys = $this->em->getRepository(ApiKey::class)->findBy(['customer' => $this->customer()], ['createdAt' => 'DESC']);

        return $this->ok(['object' => 'list', 'data' => array_map(static fn (ApiKey $k) => ApiKeyService::toArray($k), $keys)]);
    }

    #[Route('', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $user = $this->requireScope(Scope::KeysManage->value);
        $in = JsonInput::fromRequest($request, true);
        $name = $in->string('name', false, 100) ?? 'API key';
        $scopes = $in->stringList('scopes', false);
        $expiresAt = $in->dateTime('expires_at');
        if (null !== $scopes) {
            $invalid = array_diff($scopes, Scope::all());
            if ([] !== $invalid || [] === $scopes) {
                $in->add('scopes', \sprintf('Allowed scopes: %s.', implode(', ', Scope::all())));
            }
            // A key cannot grant more than the key that creates it.
            if ([] !== array_diff($scopes, $user->scopes)) {
                $in->add('scopes', 'A key cannot be granted scopes that the requesting key does not have.');
            }
            $scopes = array_values(array_unique($scopes));
        }
        if (null !== $expiresAt && $expiresAt <= $this->clock->now()) {
            $in->add('expires_at', 'The expiry date must be in the future.');
        }
        $in->assertValid();
        [$key, $plain] = $this->keys->create($this->customer(), $name, $scopes ?? $user->scopes, $expiresAt);

        return $this->ok(ApiKeyService::toArray($key, $plain), 201);
    }

    #[Route('/{id}', methods: ['DELETE'])]
    public function revoke(string $id): JsonResponse
    {
        $this->requireScope(Scope::KeysManage->value);
        $key = $this->em->getRepository(ApiKey::class)->findOneBy(['id' => $id, 'customer' => $this->customer()]);
        if (null === $key) {
            throw ApiException::notFound('API key not found.');
        }
        $key->revokedAt ??= $this->clock->now();
        $this->em->flush();

        return $this->ok(ApiKeyService::toArray($key));
    }
}
