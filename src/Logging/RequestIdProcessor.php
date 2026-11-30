<?php

declare(strict_types=1);

namespace App\Logging;

use App\EventListener\RequestIdListener;
use Monolog\Attribute\AsMonologProcessor;
use Monolog\LogRecord;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Adds the request id to every log record and scrubs anything that looks like a secret.
 */
#[AsMonologProcessor]
final class RequestIdProcessor
{
    public function __construct(private readonly RequestStack $requestStack)
    {
    }

    public function __invoke(LogRecord $record): LogRecord
    {
        $request = $this->requestStack->getMainRequest();
        $extra = $record->extra;
        if (null !== $request && \is_string($id = $request->attributes->get(RequestIdListener::ATTRIBUTE))) {
            $extra['request_id'] = $id;
        }

        $message = self::scrub($record->message);
        $context = $record->context;
        array_walk_recursive($context, static function (mixed &$v): void {
            if (\is_string($v)) {
                $v = self::scrub($v);
            }
        });

        return $record->with(message: $message, context: $context, extra: $extra);
    }

    public static function scrub(string $value): string
    {
        return (string) preg_replace(
            ['/(Bearer\s+)[A-Za-z0-9._\-]+/i', '/\b(sk_(?:live|test)_)[A-Za-z0-9]{6,}/', '/\b(pdl_[a-z]+_)[A-Za-z0-9_]{6,}/'],
            ['$1***', '$1***', '$1***'],
            $value,
        );
    }
}
