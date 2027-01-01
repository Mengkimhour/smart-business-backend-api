<?php

namespace App\Logging;

use Illuminate\Log\Logger;
use Monolog\LogRecord;

/** Removes passwords, tokens and hashes from every log line, also from SQL errors that print their values. */
class RedactSecrets
{
    private const KEYS = '/pass(word)?|secret|token|authorization|api[_-]?key|app[_-]?key|cookie/i';

    private const PATTERNS = [
        '/\$2[aby]\$\d{2}\$[.\/A-Za-z0-9]{53}/' => '[hash]',
        '/(Bearer\s+)[^\s"\',]+/i' => '$1[hidden]',
        '/\b\d+\|[A-Za-z0-9]{40,}\b/' => '[token]',
        '/((?:password|secret|token|api[_-]?key)["\']?\s*(?:=>|=|:)\s*["\']?)[^\s"\',&)]+/i' => '$1[hidden]',
        '/\b(?=[A-Za-z0-9]*\d)(?=[A-Za-z0-9]*[A-Za-z])[A-Za-z0-9]{40,}\b/' => '[token]',
    ];

    public function __invoke(Logger $logger): void
    {
        foreach ($logger->getHandlers() as $handler) {
            $handler->pushProcessor(fn (LogRecord $record) => $record->with(
                message: self::text($record->message), context: self::values($record->context)
            ));
        }
    }

    public static function text(string $text): string
    {
        return (string) preg_replace(array_keys(self::PATTERNS), array_values(self::PATTERNS), $text);
    }

    private static function values(array $context): array
    {
        foreach ($context as $key => $value) {
            $context[$key] = match (true) {
                is_string($key) && is_scalar($value) && preg_match(self::KEYS, $key) === 1 => '[hidden]',
                is_string($value) => self::text($value),
                is_array($value) => self::values($value),
                // The message of an exception can hold SQL values. Its place in the code stays.
                $value instanceof \Throwable => [
                    'exception' => $value::class, 'message' => self::text($value->getMessage()), 'code' => $value->getCode(),
                    'at' => $value->getFile().':'.$value->getLine(),
                    'trace' => array_slice(explode("\n", $value->getTraceAsString()), 0, 15),
                ],
                default => $value,
            };
        }

        return $context;
    }
}
