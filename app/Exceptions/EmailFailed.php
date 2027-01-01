<?php

namespace App\Exceptions;

use Illuminate\Queue\MaxAttemptsExceededException;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

/**
 * Says why an email was not sent, without the original error. The text of a mail library can hold the
 * SMTP user name and the talk with the server, and must not reach the logs or the failed_jobs table.
 */
class EmailFailed extends RuntimeException
{
    /** @param string $reason login, rejected, busy, timeout, connection, unknown or other */
    public function __construct(public readonly string $reason)
    {
        parent::__construct("The mail server did not accept the email ({$reason}).");
    }

    public static function from(Throwable $e): self
    {
        if ($e instanceof self) {
            return $e;
        }
        // TimeoutExceededException is a MaxAttemptsExceededException too
        if ($e instanceof MaxAttemptsExceededException) {
            return new self('timeout');
        }
        if (! $e instanceof TransportExceptionInterface) {
            return new self('other');
        }

        $code = (int) $e->getCode();

        // The whole email was on its way, but no answer came: the mail server may have accepted it.
        if ($code === 0 && preg_match('/< 354\b/', $e->getDebug())) {
            return new self('unknown');
        }

        return new self(match (true) {
            in_array($code, [504, 530, 534, 535, 538], true) => 'login',
            $code >= 500 && $code < 600 => 'rejected',
            $code >= 400 && $code < 500 => 'busy',
            (bool) preg_match('/timed out|timeout/i', $e->getMessage()) => 'timeout',
            default => 'connection',
        });
    }

    /** Nobody knows if the email left. A second try could send it twice, so a person decides. */
    public function isUncertain(): bool
    {
        return $this->reason === 'unknown';
    }

    /** The same email would fail again: a person must first correct the settings or the address. */
    public function isPermanent(): bool
    {
        return in_array($this->reason, ['login', 'rejected'], true);
    }
}
