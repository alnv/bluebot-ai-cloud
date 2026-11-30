<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Customer;
use App\Http\ApiException;
use App\Security\ApiKeyUser;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Service\Attribute\Required;

abstract class AbstractApiController extends AbstractController
{
    protected EntityManagerInterface $em;

    #[Required]
    public function setEntityManager(EntityManagerInterface $em): void
    {
        $this->em = $em;
    }

    protected function apiUser(): ApiKeyUser
    {
        $user = $this->getUser();
        if (!$user instanceof ApiKeyUser) {
            throw new ApiException(401, 'missing_api_key', 'Authentication required.');
        }

        return $user;
    }

    protected function requireScope(string $scope): ApiKeyUser
    {
        $user = $this->apiUser();
        if (!$user->hasScope($scope)) {
            throw ApiException::forbidden(\sprintf('This API key lacks the scope "%s".', $scope), 'insufficient_scope');
        }

        return $user;
    }

    protected function customer(): Customer
    {
        $customer = $this->em->find(Customer::class, $this->apiUser()->customerId);
        if (null === $customer || !$customer->isActive()) {
            throw ApiException::forbidden('This account is not active.', 'account_not_active');
        }

        return $customer;
    }

    /** @param array<mixed> $data */
    protected function ok(array $data, int $status = 200): JsonResponse
    {
        $response = new JsonResponse($data, $status);
        $response->setEncodingOptions(\JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION);

        return $response;
    }

    protected function queryDate(Request $request, string $name, bool $endOfDay = false): ?\DateTimeImmutable
    {
        $value = $request->query->get($name);
        if (null === $value || '' === $value) {
            return null;
        }
        $value = (string) $value;
        try {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
                $dt = new \DateTimeImmutable($value.($endOfDay ? ' 23:59:59' : ' 00:00:00'), new \DateTimeZone('UTC'));
            } else {
                $dt = new \DateTimeImmutable($value);
            }
        } catch (\Exception) {
            throw ApiException::badRequest(\sprintf('Query parameter "%s" must be a date (YYYY-MM-DD) or RFC 3339 date-time.', $name), 'invalid_date', $name);
        }

        return $dt->setTimezone(new \DateTimeZone('UTC'));
    }

    protected function queryLimit(Request $request, int $default = 50, int $max = 100): int
    {
        $limit = $request->query->get('limit');
        if (null === $limit) {
            return $default;
        }
        if (!ctype_digit((string) $limit) || (int) $limit < 1 || (int) $limit > $max) {
            throw ApiException::badRequest(\sprintf('limit must be between 1 and %d.', $max), 'invalid_limit', 'limit');
        }

        return (int) $limit;
    }
}
