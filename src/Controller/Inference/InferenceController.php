<?php

declare(strict_types=1);

namespace App\Controller\Inference;

use App\Controller\AbstractApiController;
use App\Domain\Pricing\ModelCatalog;
use App\Domain\Wallet\WalletType;
use App\Service\Inference\InferenceProxy;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * OpenAI-compatible endpoints (usable with official SDKs via base_url).
 */
final class InferenceController extends AbstractApiController
{
    public function __construct(private readonly InferenceProxy $proxy, private readonly ModelCatalog $catalog)
    {
    }

    #[Route('/v1/models', methods: ['GET'])]
    public function models(): JsonResponse
    {
        $this->apiUser();
        $data = [];
        foreach ($this->catalog->all() as $model) {
            $data[] = [
                'id' => $model->id,
                'object' => 'model',
                'created' => 1735689600,
                'owned_by' => $model->ownedBy,
                'type' => WalletType::Text === $model->wallet ? 'chat' : 'embedding',
                'wallet' => $model->wallet->value,
                'pricing' => [
                    'currency' => $this->catalog->currency(),
                    'unit' => '1M tokens',
                    'input' => $model->sellInputPer1m,
                    'output' => WalletType::Text === $model->wallet ? $model->sellOutputPer1m : null,
                    'tax' => 'net (excl. VAT)',
                ],
                'default_max_tokens' => WalletType::Text === $model->wallet ? $model->defaultMaxTokens : null,
            ];
        }

        return $this->ok(['object' => 'list', 'data' => $data]);
    }

    #[Route('/v1/models/{id}', methods: ['GET'], requirements: ['id' => '.+'])]
    public function model(string $id): JsonResponse
    {
        $models = json_decode((string) $this->models()->getContent(), true);
        foreach ($models['data'] as $model) {
            if ($model['id'] === $id) {
                return $this->ok($model);
            }
        }

        return $this->ok(['error' => ['message' => \sprintf("The model '%s' does not exist", $id), 'type' => 'invalid_request_error', 'param' => 'model', 'code' => 'model_not_found']], 404);
    }

    #[Route('/v1/chat/completions', methods: ['POST'])]
    public function chat(Request $request): Response
    {
        return $this->proxy->handle($request, $this->apiUser(), WalletType::Text);
    }

    #[Route('/v1/embeddings', methods: ['POST'])]
    public function embeddings(Request $request): Response
    {
        return $this->proxy->handle($request, $this->apiUser(), WalletType::Embedding);
    }
}
