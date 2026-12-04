<?php

declare(strict_types=1);

namespace App\Service\Inference;

use App\Domain\Money\MicroCredits;
use App\Domain\Pricing\CostCalculator;
use App\Domain\Pricing\InferenceType;
use App\Domain\Pricing\ModelCatalog;
use App\Domain\Pricing\ModelDefinition;
use App\Domain\Pricing\TokenEstimator;
use App\Domain\Wallet\WalletType;
use App\EventListener\RequestIdListener;
use App\Http\ApiException;
use App\Infrastructure\Ovh\OvhClientInterface;
use App\Infrastructure\Ovh\UpstreamUnavailableException;
use App\Security\ApiKeyUser;
use App\Service\RateLimit\RateLimitService;
use App\Service\Wallet\Dto\UsageData;
use App\Service\Wallet\WalletService;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Request → rate limits → estimate → reservation → OVH → settlement (or release on failure).
 */
final class InferenceProxy
{
    public function __construct(
        private readonly ModelCatalog $catalog,
        private readonly CostCalculator $calculator,
        private readonly TokenEstimator $estimator,
        private readonly WalletService $wallets,
        private readonly RateLimitService $rateLimits,
        private readonly OvhClientInterface $ovh,
        private readonly LoggerInterface $inferenceLogger,
        private readonly int $maxBodyBytes,
    ) {
    }

    public function handle(Request $request, ApiKeyUser $user, InferenceType $endpoint): Response
    {
        $requestId = (string) $request->attributes->get(RequestIdListener::ATTRIBUTE, 'req_'.bin2hex(random_bytes(12)));
        $payload = $this->decode($request);

        $modelId = $payload['model'] ?? null;
        if (!\is_string($modelId) || '' === $modelId) {
            throw ApiException::badRequest('You must provide a model parameter.', 'missing_model', 'model');
        }
        $model = $this->catalog->get($modelId);
        if (null === $model) {
            throw new ApiException(404, 'model_not_found', \sprintf("The model '%s' does not exist or you do not have access to it.", $modelId), 'invalid_request_error', param: 'model');
        }
        if ($model->type !== $endpoint) {
            throw ApiException::badRequest(\sprintf("The model '%s' is not supported by this endpoint.", $modelId), 'model_not_supported', 'model');
        }
        if (!$user->hasScope($endpoint->scope())) {
            throw ApiException::forbidden(\sprintf('This API key lacks the scope "%s".', $endpoint->scope()), 'insufficient_scope');
        }

        // Per-key limit first, then the shared upstream limit (so one customer cannot drain the shared budget with rejected calls).
        $keyLimit = $this->rateLimits->consumeApiKey($user->apiKeyId);
        $rlHeaders = self::rateLimitHeaders($keyLimit);
        if (!$keyLimit->isAccepted()) {
            throw new ApiException(429, 'rate_limit_exceeded', 'Rate limit reached for this API key. Please retry later.', 'rate_limit_error', $rlHeaders + ['Retry-After' => (string) max(1, $keyLimit->getRetryAfter()->getTimestamp() - time())]);
        }
        $global = $this->rateLimits->consumeUpstream($model);
        if (!$global->isAccepted()) {
            throw new ApiException(429, 'capacity_exceeded', 'The service is currently at capacity for this model. Please retry shortly.', 'rate_limit_error', $rlHeaders + ['Retry-After' => (string) max(1, $global->getRetryAfter()->getTimestamp() - time())]);
        }

        // Estimate the maximum cost and reserve it.
        if (InferenceType::Text === $endpoint) {
            $maxKey = \array_key_exists('max_completion_tokens', $payload) ? 'max_completion_tokens' : 'max_tokens';
            $max = $payload[$maxKey] ?? null;
            if (null === $max) {
                $max = $model->defaultMaxTokens;
            } elseif (!\is_int($max) || $max < 1) {
                throw ApiException::badRequest(\sprintf('%s must be a positive integer.', $maxKey), 'invalid_max_tokens', $maxKey);
            } elseif ($model->maxMaxTokens > 0 && $max > $model->maxMaxTokens) {
                throw ApiException::badRequest(\sprintf('%s must not exceed %d for this model.', $maxKey, $model->maxMaxTokens), 'invalid_max_tokens', $maxKey);
            }
            $payload[$maxKey] = $max;
            if (!\is_array($payload['messages'] ?? null) || [] === $payload['messages']) {
                throw ApiException::badRequest('messages must be a non-empty array.', 'invalid_messages', 'messages');
            }
            $promptEstimate = $this->estimator->estimateChatPrompt($payload);
            $reserve = $this->calculator->maxCost($model, $promptEstimate, $max);
        } else {
            if (!isset($payload['input'])) {
                throw ApiException::badRequest('You must provide an input parameter.', 'missing_input', 'input');
            }
            $promptEstimate = $this->estimator->estimateEmbeddingInput($payload['input']);
            if ($promptEstimate < 1) {
                throw ApiException::badRequest('input must be a non-empty string or array.', 'invalid_input', 'input');
            }
            $reserve = $this->calculator->maxCost($model, $promptEstimate, 0);
        }

        $wallet = $this->wallets->getWallet($user->customerId, WalletType::Prosearch);
        $reservationId = $this->wallets->reserve($wallet['id'], max(1, $reserve), $user->apiKeyId, $requestId);
        if (null === $reservationId) {
            throw new ApiException(402, 'insufficient_quota', 'Insufficient credit in your ProSearch wallet. Top up via POST /api/v1/topups.', 'insufficient_quota', $rlHeaders);
        }
        $availableAfterReserve = $wallet['balance'] - $wallet['reserved'] - max(1, $reserve);

        $stream = InferenceType::Text === $endpoint && true === ($payload['stream'] ?? false);
        $clientWantsUsage = false;
        if ($stream) {
            $options = \is_array($payload['stream_options'] ?? null) ? $payload['stream_options'] : [];
            $clientWantsUsage = true === ($options['include_usage'] ?? false);
            $options['include_usage'] = true; // always needed for billing
            $payload['stream_options'] = $options;
        }
        $payload['model'] = $model->upstream;

        $usage = new UsageData(
            customerId: $user->customerId,
            apiKeyId: $user->apiKeyId,
            model: $model->id,
            upstreamModel: $model->upstream,
            walletType: $endpoint->value,
            requestId: $requestId,
            stream: $stream,
            notificationThresholdPercent: $user->notificationThresholdPercent,
            notifyOnZero: $user->notifyOnZero,
        );
        $ctx = new ProxyContext($model, $usage, $reservationId, $wallet['id'], $promptEstimate, hrtime(true));

        $path = InferenceType::Text === $endpoint ? 'chat/completions' : 'embeddings';
        try {
            $upstream = $this->ovh->post($path, $payload, $stream);
        } catch (UpstreamUnavailableException $e) {
            $this->fail($ctx, $e->timeout ? 'upstream_timeout' : 'upstream_unavailable', null);
            throw new ApiException($e->timeout ? 504 : 502, $e->timeout ? 'upstream_timeout' : 'upstream_unavailable', 'The model backend is temporarily unavailable. You have not been charged. Please retry.', 'api_error', $rlHeaders);
        }

        $status = $upstream->getStatusCode();
        if (200 !== $status) {
            $this->handleUpstreamError($ctx, $upstream, $status, $rlHeaders);
        }

        $ctx->upstreamHeaderId = self::upstreamId($upstream);
        if ($stream) {
            return $this->streamResponse($ctx, $upstream, $clientWantsUsage, $rlHeaders, $availableAfterReserve);
        }

        return $this->bufferedResponse($ctx, $upstream, $rlHeaders);
    }

    /** @param array<string, string> $rlHeaders */
    private function bufferedResponse(ProxyContext $ctx, ResponseInterface $upstream, array $rlHeaders): Response
    {
        try {
            $body = $upstream->getContent(false);
        } catch (TransportExceptionInterface $e) {
            $this->fail($ctx, 'upstream_unavailable', 200);
            throw new ApiException(502, 'upstream_unavailable', 'The model backend connection failed. You have not been charged.', 'api_error', $rlHeaders);
        }
        try {
            $data = json_decode($body, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $data = null;
        }
        if (!\is_array($data)) {
            $this->fail($ctx, 'upstream_invalid_response', 200);
            throw new ApiException(502, 'upstream_invalid_response', 'The model backend returned an invalid response. You have not been charged.', 'api_error', $rlHeaders);
        }

        $u = $ctx->usage;
        $u->upstreamRequestId = self::upstreamId($upstream) ?? (isset($data['id']) && \is_string($data['id']) ? $data['id'] : null);
        $prompt = $data['usage']['prompt_tokens'] ?? null;
        $completion = $data['usage']['completion_tokens'] ?? (InferenceType::Embedding->value === $u->walletType ? 0 : null);
        if (\is_int($prompt) && \is_int($completion)) {
            $u->promptTokens = $prompt;
            $u->completionTokens = $completion;
        } else {
            // Upstream did not report usage – conservative estimate, flagged in the usage record.
            $u->usageEstimated = true;
            $u->promptTokens = \is_int($prompt) ? $prompt : $ctx->promptEstimate;
            $u->completionTokens = \is_int($completion) ? $completion : $this->estimator->tokensForChars($this->countChoiceChars($data));
        }
        $available = $this->settle($ctx, 'success', 200);

        if ($ctx->model->upstream !== $ctx->model->id) {
            $data['model'] = $ctx->model->id;
            $body = (string) json_encode($data, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION);
        }

        return new Response($body, 200, ['Content-Type' => 'application/json'] + $rlHeaders + self::creditHeaders($available));
    }

    /** @param array<string, string> $rlHeaders */
    private function streamResponse(ProxyContext $ctx, ResponseInterface $upstream, bool $clientWantsUsage, array $rlHeaders, int $availableAfterReserve): StreamedResponse
    {
        $response = new StreamedResponse(function () use ($ctx, $upstream, $clientWantsUsage): void {
            ignore_user_abort(true); // settlement must run even if the client disconnects
            $state = new StreamState();
            $buffer = '';
            $outcome = 'success';
            try {
                foreach ($this->ovh->stream($upstream) as $chunk) {
                    if ($chunk->isTimeout()) {
                        $outcome = 'upstream_stream_error';
                        break;
                    }
                    $buffer .= $chunk->getContent();
                    while (preg_match('/\r?\n\r?\n/', $buffer, $m, \PREG_OFFSET_CAPTURE)) {
                        $pos = $m[0][1];
                        $event = substr($buffer, 0, $pos);
                        $buffer = substr($buffer, $pos + \strlen($m[0][0]));
                        $this->emit($this->processEvent($event, $state, $ctx->model, $clientWantsUsage));
                        if (connection_aborted()) {
                            $outcome = 'client_aborted';
                            break 2;
                        }
                    }
                }
                if ('success' === $outcome && '' !== trim($buffer)) {
                    $this->emit($this->processEvent($buffer, $state, $ctx->model, $clientWantsUsage));
                }
            } catch (TransportExceptionInterface $e) {
                $outcome = 'upstream_stream_error';
                $this->inferenceLogger->warning('Upstream stream failed: {message}', ['message' => $e->getMessage()]);
            } finally {
                if ('client_aborted' === $outcome) {
                    $upstream->cancel();
                }
                $this->finishStream($ctx, $state, $outcome);
            }
        }, 200, [
            'Content-Type' => 'text/event-stream; charset=utf-8',
            'Cache-Control' => 'no-cache',
            'X-Accel-Buffering' => 'no',
        ] + $rlHeaders + self::creditHeaders($availableAfterReserve));

        return $response;
    }

    private function finishStream(ProxyContext $ctx, StreamState $state, string $outcome): void
    {
        $u = $ctx->usage;
        $u->upstreamRequestId = $ctx->upstreamHeaderId ?? $state->upstreamId;
        if ('upstream_stream_error' === $outcome && null === $state->usage) {
            // Failed upstream requests are not billed.
            $this->fail($ctx, 'upstream_stream_error', 200);

            return;
        }
        if (null !== $state->usage) {
            $u->promptTokens = $state->usage['prompt_tokens'];
            $u->completionTokens = $state->usage['completion_tokens'];
        } else {
            // Client aborted or usage chunk missing: estimate from the streamed text (documented in README).
            $u->usageEstimated = true;
            $u->promptTokens = $ctx->promptEstimate;
            $u->completionTokens = $this->estimator->tokensForChars($state->completionChars);
        }
        $this->settle($ctx, 'client_aborted' === $outcome ? 'client_aborted' : 'success', 200);
    }

    /** Returns the SSE block to forward, or null to drop it. */
    private function processEvent(string $event, StreamState $state, ModelDefinition $model, bool $clientWantsUsage): ?string
    {
        $lines = preg_split('/\r?\n/', $event) ?: [];
        $out = [];
        foreach ($lines as $line) {
            if (!str_starts_with($line, 'data:')) {
                $out[] = $line; // comments, "event:", "id:" – forwarded unchanged
                continue;
            }
            $data = ltrim(substr($line, 5));
            if ('[DONE]' === $data) {
                $out[] = 'data: [DONE]';
                continue;
            }
            try {
                $json = json_decode($data, true, 512, \JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $out[] = $line;
                continue;
            }
            if (!\is_array($json)) {
                $out[] = $line;
                continue;
            }
            if (isset($json['id']) && \is_string($json['id'])) {
                $state->upstreamId ??= $json['id'];
            }
            $choices = \is_array($json['choices'] ?? null) ? $json['choices'] : [];
            foreach ($choices as $choice) {
                $delta = \is_array($choice['delta'] ?? null) ? $choice['delta'] : [];
                $state->completionChars += $this->countDeltaChars($delta);
            }
            $modified = false;
            if (\is_array($json['usage'] ?? null) && isset($json['usage']['prompt_tokens'])) {
                $state->usage = [
                    'prompt_tokens' => (int) $json['usage']['prompt_tokens'],
                    'completion_tokens' => (int) ($json['usage']['completion_tokens'] ?? 0),
                ];
                if (!$clientWantsUsage) {
                    if ([] === $choices) {
                        continue; // usage-only chunk the client did not ask for
                    }
                    unset($json['usage']);
                    $modified = true;
                }
            }
            if ($model->upstream !== $model->id && isset($json['model'])) {
                $json['model'] = $model->id;
                $modified = true;
            }
            $out[] = $modified ? 'data: '.json_encode($json, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION) : 'data: '.$data;
        }
        $out = array_values(array_filter($out, static fn (string $l): bool => '' !== $l));

        return [] === $out ? null : implode("\n", $out);
    }

    private function emit(?string $block): void
    {
        if (null === $block) {
            return;
        }
        echo $block, "\n\n";
        if (\PHP_SAPI !== 'cli' && ob_get_level() > 0) {
            @ob_flush();
        }
        flush();
    }

    /** @param array<string, mixed> $delta */
    private function countDeltaChars(array $delta): int
    {
        $chars = 0;
        foreach (['content', 'reasoning_content', 'reasoning', 'refusal'] as $key) {
            if (isset($delta[$key]) && \is_string($delta[$key])) {
                $chars += mb_strlen($delta[$key], 'UTF-8');
            }
        }
        if (\is_array($delta['tool_calls'] ?? null)) {
            $chars += mb_strlen((string) json_encode($delta['tool_calls']), 'UTF-8');
        }

        return $chars;
    }

    /** @param array<string, mixed> $data */
    private function countChoiceChars(array $data): int
    {
        $chars = 0;
        foreach (\is_array($data['choices'] ?? null) ? $data['choices'] : [] as $choice) {
            if (\is_array($choice['message'] ?? null)) {
                $chars += $this->countDeltaChars($choice['message']);
            }
        }

        return $chars;
    }

    /**
     * @param array<string, string> $rlHeaders
     *
     * @return never
     */
    private function handleUpstreamError(ProxyContext $ctx, ResponseInterface $upstream, int $status, array $rlHeaders): void
    {
        $body = '';
        try {
            $body = $upstream->getContent(false);
        } catch (TransportExceptionInterface) {
        }
        $decoded = json_decode($body, true);
        $upstreamMessage = \is_array($decoded) ? ($decoded['error']['message'] ?? $decoded['message'] ?? $decoded['detail'] ?? null) : null;
        $upstreamMessage = \is_string($upstreamMessage) ? mb_substr($upstreamMessage, 0, 500) : null;

        if (429 === $status) {
            $this->fail($ctx, 'upstream_rate_limited', $status);
            $retry = $upstream->getHeaders(false)['retry-after'][0] ?? '10';
            $retry = ctype_digit($retry) ? (string) min(3600, max(1, (int) $retry)) : '10';
            throw new ApiException(429, 'rate_limit_exceeded', 'The model backend is rate limited. You have not been charged. Please retry later.', 'rate_limit_error', $rlHeaders + ['Retry-After' => $retry]);
        }
        if (401 === $status || 403 === $status) {
            $this->fail($ctx, 'upstream_auth_error', $status);
            $this->inferenceLogger->critical('Upstream rejected our credentials (HTTP {status}). Check OVH_AI_ENDPOINTS_ACCESS_TOKEN.', ['status' => $status]);
            throw new ApiException(502, 'upstream_error', 'The model backend is temporarily unavailable. You have not been charged.', 'api_error', $rlHeaders);
        }
        if ($status >= 400 && $status < 500) {
            $this->fail($ctx, 'upstream_rejected', $status);
            throw new ApiException(400, 'upstream_invalid_request', $upstreamMessage ?? 'The request was rejected by the model backend.', 'invalid_request_error', $rlHeaders);
        }
        $this->fail($ctx, 'upstream_error', $status);
        $this->inferenceLogger->error('Upstream error HTTP {status}.', ['status' => $status]);
        throw new ApiException(502, 'upstream_error', 'The model backend returned an error. You have not been charged. Please retry.', 'api_error', $rlHeaders);
    }

    private function settle(ProxyContext $ctx, string $status, int $upstreamStatus): int
    {
        $u = $ctx->usage;
        $u->status = $status;
        $u->upstreamStatus = $upstreamStatus;
        $u->latencyMs = (int) ((hrtime(true) - $ctx->startedNs) / 1_000_000);
        $u->cost = $this->calculator->calculate($ctx->model, $u->promptTokens, $u->completionTokens);
        try {
            return $this->wallets->settle($ctx->reservationId, $ctx->walletId, $u)->available;
        } catch (\Throwable $e) {
            // The reservation stays held and will be released by the orphan job; never break the customer response.
            $this->inferenceLogger->critical('Settlement failed: {message}', ['message' => $e->getMessage(), 'reservation_id' => $ctx->reservationId]);

            return 0;
        }
    }

    private function fail(ProxyContext $ctx, string $status, ?int $upstreamStatus): void
    {
        $u = $ctx->usage;
        $u->status = $status;
        $u->upstreamStatus = $upstreamStatus;
        $u->latencyMs = (int) ((hrtime(true) - $ctx->startedNs) / 1_000_000);
        $u->cost = null;
        $u->promptTokens = 0;
        $u->completionTokens = 0;
        try {
            $this->wallets->release($ctx->reservationId);
            $this->wallets->recordUncharged($u);
        } catch (\Throwable $e) {
            $this->inferenceLogger->critical('Releasing reservation failed: {message}', ['message' => $e->getMessage(), 'reservation_id' => $ctx->reservationId]);
        }
    }

    /** @return array<string, mixed> */
    private function decode(Request $request): array
    {
        $content = $request->getContent();
        if ('' === $content) {
            throw ApiException::badRequest('The request body must be a JSON object.', 'invalid_json');
        }
        if (\strlen($content) > $this->maxBodyBytes) {
            throw new ApiException(413, 'payload_too_large', \sprintf('Request body exceeds the limit of %d bytes.', $this->maxBodyBytes));
        }
        try {
            $data = json_decode($content, true, 64, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw ApiException::badRequest('The request body is not valid JSON.', 'invalid_json');
        }
        if (!\is_array($data) || array_is_list($data)) {
            throw ApiException::badRequest('The request body must be a JSON object.', 'invalid_json');
        }

        return $data;
    }

    private static function upstreamId(ResponseInterface $upstream): ?string
    {
        $headers = $upstream->getHeaders(false);

        return $headers['inference-id'][0] ?? $headers['x-request-id'][0] ?? null;
    }

    /** @return array<string, string> */
    private static function rateLimitHeaders(RateLimit $limit): array
    {
        return [
            'X-RateLimit-Limit' => (string) $limit->getLimit(),
            'X-RateLimit-Remaining' => (string) $limit->getRemainingTokens(),
            'X-RateLimit-Reset' => (string) $limit->getRetryAfter()->getTimestamp(),
        ];
    }

    /** @return array<string, string> */
    private static function creditHeaders(int $availableMicro): array
    {
        return ['X-Credits-Remaining' => MicroCredits::toDecimal($availableMicro)];
    }
}
