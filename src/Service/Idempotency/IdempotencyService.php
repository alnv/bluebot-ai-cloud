<?php

declare(strict_types=1);

namespace App\Service\Idempotency;

use App\Http\ApiException;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Uid\Uuid;

/**
 * "Idempotency-Key" header support for write endpoints. Replays return the stored response;
 * a different body with the same key is rejected with 422; concurrent duplicates get 409.
 */
final class IdempotencyService
{
    public function __construct(private readonly Connection $db, private readonly ClockInterface $clock)
    {
    }

    /** @param callable(): JsonResponse $action */
    public function run(Request $request, string $scope, callable $action): JsonResponse
    {
        $key = $request->headers->get('Idempotency-Key');
        if (null === $key || '' === $key) {
            return $action();
        }
        if (\strlen($key) > 255) {
            throw ApiException::badRequest('Idempotency-Key must not exceed 255 characters.', 'invalid_idempotency_key');
        }
        $hash = hash('sha256', $request->getMethod().' '.$request->getPathInfo().' '.$request->getContent());
        $existing = $this->db->fetchAssociative('SELECT * FROM idempotency_record WHERE scope = :s AND idempotency_key = :k', ['s' => $scope, 'k' => $key]);
        if (false !== $existing) {
            return $this->replay($existing, $hash);
        }
        $id = Uuid::v7()->toRfc4122();
        try {
            $this->db->insert('idempotency_record', [
                'id' => $id, 'scope' => $scope, 'idempotency_key' => $key, 'request_hash' => $hash, 'created_at' => $this->clock->now()->format('Y-m-d H:i:s'),
            ]);
        } catch (UniqueConstraintViolationException) {
            $existing = $this->db->fetchAssociative('SELECT * FROM idempotency_record WHERE scope = :s AND idempotency_key = :k', ['s' => $scope, 'k' => $key]);

            return $this->replay($existing ?: [], $hash);
        }

        try {
            $response = $action();
        } catch (\Throwable $e) {
            $this->db->delete('idempotency_record', ['id' => $id]); // allow a retry with the same key

            throw $e;
        }
        $this->db->update('idempotency_record', ['response_status' => $response->getStatusCode(), 'response_body' => $response->getContent()], ['id' => $id]);

        return $response;
    }

    public function purge(int $olderThanHours = 24): int
    {
        return (int) $this->db->executeStatement('DELETE FROM idempotency_record WHERE created_at < :c', ['c' => $this->clock->now()->modify(\sprintf('-%d hours', $olderThanHours))->format('Y-m-d H:i:s')]);
    }

    /** @param array<string, mixed> $record */
    private function replay(array $record, string $hash): JsonResponse
    {
        if (!isset($record['request_hash']) || !hash_equals((string) $record['request_hash'], $hash)) {
            throw new ApiException(422, 'idempotency_key_reused', 'This Idempotency-Key was already used with a different request.');
        }
        if (null === $record['response_status']) {
            throw ApiException::conflict('A request with this Idempotency-Key is still being processed.', 'idempotency_in_progress');
        }
        $response = JsonResponse::fromJsonString((string) $record['response_body'], (int) $record['response_status']);
        $response->headers->set('Idempotent-Replayed', 'true');

        return $response;
    }
}
