<?php

declare(strict_types=1);

namespace App\Controller\Billing;

use App\Controller\AbstractApiController;
use App\Domain\Security\Scope;
use App\Http\ApiException;
use App\Service\Billing\BillingQueries;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/v1/usage')]
final class UsageController extends AbstractApiController
{
    public function __construct(private readonly BillingQueries $queries)
    {
    }

    #[Route('', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $this->requireScope(Scope::BillingRead->value);
        $groupBy = $request->query->get('group_by');
        if (null !== $groupBy && !\in_array($groupBy, ['day', 'month', 'model', 'api_key'], true)) {
            throw ApiException::badRequest('group_by must be one of: day, month, model, api_key.', 'invalid_group_by', 'group_by');
        }
        $filters = [
            'from' => $this->queryDate($request, 'from'),
            'to' => $this->queryDate($request, 'to', true),
            'model' => $request->query->get('model') ? (string) $request->query->get('model') : null,
            'api_key_id' => $request->query->get('api_key_id') ? (string) $request->query->get('api_key_id') : null,
        ];
        $customerId = $this->customer()->id;
        if (null !== $groupBy) {
            return $this->ok($this->queries->usageAggregate($customerId, (string) $groupBy, $filters));
        }

        return $this->ok($this->queries->usageList(
            $customerId,
            $filters,
            $request->query->get('starting_after') ? (string) $request->query->get('starting_after') : null,
            $this->queryLimit($request),
        ));
    }

    #[Route('/{id}', methods: ['GET'])]
    public function show(string $id): JsonResponse
    {
        $this->requireScope(Scope::BillingRead->value);
        $record = $this->queries->usageRecord($this->customer()->id, $id);
        if (null === $record) {
            throw ApiException::notFound('Usage record not found.');
        }

        return $this->ok($record);
    }
}
