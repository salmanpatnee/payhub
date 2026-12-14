<?php

namespace App\Services\Paddle;

/**
 * A failed Paddle call, reduced to what PayHub needs. Never carries Paddle's text to a client:
 * callers show fixed messages and log `errorCode` for operators only.
 */
class PaddleException extends \RuntimeException
{
    public const NETWORK = 'network';

    public const API = 'api';

    public const UNREADABLE = 'unreadable';

    public function __construct(
        public readonly string $reason,
        public readonly ?string $errorCode = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct("Paddle call failed ({$reason}".($errorCode ? ": {$errorCode}" : '').')', 0, $previous);
    }

    public function isNetwork(): bool
    {
        return $this->reason === self::NETWORK;
    }

    /** Paddle refused because the transaction is already paid, billed or completed (cannot be cancelled). */
    public function isNotCancellable(): bool
    {
        return $this->reason === self::API && in_array($this->errorCode, [
            'transaction_immutable', 'transaction_status_not_cancelable', 'transaction_cannot_be_canceled',
            'transaction_invalid_status_change', 'invalid_field', 'conflict',
        ], true);
    }

    /** Paddle refused because the transaction is already cancelled (for example by the expiry sweep): nothing is left to cancel. */
    public function isAlreadyCancelled(): bool
    {
        return $this->reason === self::API && $this->errorCode === 'transaction_already_canceled';
    }
}
