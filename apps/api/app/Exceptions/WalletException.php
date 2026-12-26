<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

class WalletException extends RuntimeException
{
    public const OFF = 'WALLET_OFF';

    public const BLOCKED = 'WALLET_BLOCKED';

    public const SHORT = 'WALLET_SHORT';

    public const CHANGED = 'QUOTE_CHANGED';

    public const NO_RATE = 'WALLET_NO_RATE';

    public function __construct(public readonly string $reason, string $message, public readonly ?array $quote = null)
    {
        parent::__construct($message);
    }

    public function report(): bool
    {
        return true;
    }

    public function render(): JsonResponse
    {
        return response()->json(
            ['message' => $this->getMessage(), 'code' => $this->reason] + ($this->quote ? ['quote' => $this->quote] : []),
            $this->reason === self::CHANGED ? 409 : 422,
        );
    }
}
