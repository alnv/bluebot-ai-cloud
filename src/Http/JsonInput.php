<?php

declare(strict_types=1);

namespace App\Http;

use Symfony\Component\HttpFoundation\Request;

/**
 * Minimal typed access to a JSON request body with violation collection (RFC 7807 "violations").
 */
final class JsonInput
{
    /** @var array<string, list<string>> */
    private array $violations = [];

    /** @param array<string, mixed> $data */
    private function __construct(private readonly array $data)
    {
    }

    public static function fromRequest(Request $request, bool $allowEmpty = false): self
    {
        $content = $request->getContent();
        if ('' === trim($content)) {
            if ($allowEmpty) {
                return new self([]);
            }
            throw ApiException::badRequest('The request body must be a JSON object.', 'invalid_json');
        }
        try {
            $data = json_decode($content, true, 32, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw ApiException::badRequest('The request body is not valid JSON.', 'invalid_json');
        }
        if (!\is_array($data) || ([] !== $data && array_is_list($data))) {
            throw ApiException::badRequest('The request body must be a JSON object.', 'invalid_json');
        }

        return new self($data);
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self($data);
    }

    public function has(string $key): bool
    {
        return \array_key_exists($key, $this->data);
    }

    public function string(string $key, bool $required = true, int $max = 255, int $min = 1): ?string
    {
        $value = $this->data[$key] ?? null;
        if (null === $value || '' === $value) {
            if ($required) {
                $this->add($key, 'This value is required.');
            }

            return null;
        }
        if (!\is_string($value)) {
            $this->add($key, 'This value must be a string.');

            return null;
        }
        $value = trim($value);
        $len = mb_strlen($value);
        if ($len < $min || $len > $max) {
            $this->add($key, \sprintf('This value must be between %d and %d characters long.', $min, $max));

            return null;
        }

        return $value;
    }

    public function email(string $key, bool $required = true): ?string
    {
        $value = $this->string($key, $required, 254, 3);
        if (null !== $value && false === filter_var($value, \FILTER_VALIDATE_EMAIL)) {
            $this->add($key, 'This value is not a valid e-mail address.');

            return null;
        }

        return null !== $value ? mb_strtolower($value) : null;
    }

    /** @param list<string> $choices */
    public function choice(string $key, array $choices, bool $required = true): ?string
    {
        $value = $this->string($key, $required, 100);
        if (null !== $value && !\in_array($value, $choices, true)) {
            $this->add($key, \sprintf('This value must be one of: %s.', implode(', ', $choices)));

            return null;
        }

        return $value;
    }

    public function bool(string $key, bool $required = true): ?bool
    {
        $value = $this->data[$key] ?? null;
        if (null === $value) {
            if ($required) {
                $this->add($key, 'This value is required.');
            }

            return null;
        }
        if (!\is_bool($value)) {
            $this->add($key, 'This value must be a boolean.');

            return null;
        }

        return $value;
    }

    public function int(string $key, bool $required = true, int $min = \PHP_INT_MIN, int $max = \PHP_INT_MAX): ?int
    {
        $value = $this->data[$key] ?? null;
        if (null === $value) {
            if ($required) {
                $this->add($key, 'This value is required.');
            }

            return null;
        }
        if (!\is_int($value) || $value < $min || $value > $max) {
            $this->add($key, \sprintf('This value must be an integer between %d and %d.', $min, $max));

            return null;
        }

        return $value;
    }

    public function dateTime(string $key, bool $required = false): ?\DateTimeImmutable
    {
        $value = $this->string($key, $required, 40);
        if (null === $value) {
            return null;
        }
        $dt = \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $value) ?: \DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s.uP', $value);
        if (false === $dt) {
            $this->add($key, 'This value must be an RFC 3339 date-time.');

            return null;
        }

        return $dt->setTimezone(new \DateTimeZone('UTC'));
    }

    /** @return list<string>|null */
    public function stringList(string $key, bool $required = true): ?array
    {
        $value = $this->data[$key] ?? null;
        if (null === $value) {
            if ($required) {
                $this->add($key, 'This value is required.');
            }

            return null;
        }
        if (!\is_array($value) || !array_is_list($value) || [] !== array_filter($value, static fn ($v) => !\is_string($v))) {
            $this->add($key, 'This value must be an array of strings.');

            return null;
        }

        /** @var list<string> $value */
        return $value;
    }

    /** @return array<string, mixed>|null */
    public function object(string $key, bool $required = true): ?array
    {
        $value = $this->data[$key] ?? null;
        if (null === $value) {
            if ($required) {
                $this->add($key, 'This value is required.');
            }

            return null;
        }
        if (!\is_array($value) || ([] !== $value && array_is_list($value))) {
            $this->add($key, 'This value must be an object.');

            return null;
        }

        return $value;
    }

    public function add(string $key, string $message): void
    {
        $this->violations[$key][] = $message;
    }

    public function isValid(): bool
    {
        return [] === $this->violations;
    }

    /** @throws ApiException 422 if any violation was collected */
    public function assertValid(): void
    {
        if ([] !== $this->violations) {
            throw ApiException::validation($this->violations);
        }
    }
}
