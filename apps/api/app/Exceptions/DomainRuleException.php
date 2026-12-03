<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

class DomainRuleException extends HttpException
{
    public const STATUS = [
        'CONFLICT' => 409,
        'INVALID_TRANSITION' => 409,
        'SLOT_TAKEN' => 409,
        'OUTSIDE_SCHEDULE' => 409,
        'RULE_VIOLATION' => 409,
        'RECORD_REQUIRED' => 409,
        'INSUFFICIENT_STOCK' => 409,
        'INSUFFICIENT_BALANCE' => 409,
        'CASH_CLOSED' => 409,
        'IDEMPOTENCY_MISMATCH' => 409,
        'PLAN_LIMIT' => 402,
        'TENANT_SUSPENDED' => 423,
        'MODULE_DISABLED' => 403,
        'PROVIDER_ERROR' => 502,
    ];

    public function __construct(public readonly string $errorCode, string $message, public readonly ?string $rule = null, public readonly array $extra = [])
    {
        parent::__construct(self::STATUS[$errorCode] ?? 409, $message);
    }

    public static function rule(string $rule, string $message): self
    {
        return new self('RULE_VIOLATION', $message, $rule);
    }

    public function render(): JsonResponse
    {
        return response()->json(array_filter(['message' => $this->getMessage(), 'code' => $this->errorCode, 'rule' => $this->rule]) + $this->extra, $this->getStatusCode());
    }
}
