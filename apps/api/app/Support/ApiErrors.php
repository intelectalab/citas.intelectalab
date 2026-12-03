<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class ApiErrors
{
    public const HEADER = 'X-Request-Id';

    public const ATTRIBUTE = 'request_id';

    public const CODES = [
        'VALIDATION', 'UNAUTHENTICATED', 'MFA_REQUIRED', 'FORBIDDEN', 'OUT_OF_SCOPE', 'MODULE_DISABLED', 'NOT_FOUND', 'CONFLICT',
        'INVALID_TRANSITION', 'SLOT_TAKEN', 'OUTSIDE_SCHEDULE', 'RULE_VIOLATION', 'RECORD_REQUIRED', 'INSUFFICIENT_STOCK',
        'INSUFFICIENT_BALANCE', 'CASH_CLOSED', 'IDEMPOTENCY_MISMATCH', 'PLAN_LIMIT', 'TENANT_SUSPENDED', 'RATE_LIMITED',
        'PROVIDER_ERROR', 'BAD_REQUEST', 'GONE', 'TOO_LARGE', 'SERVER_ERROR', 'UNAVAILABLE',
    ];

    public const BY_STATUS = [
        400 => 'BAD_REQUEST',
        401 => 'UNAUTHENTICATED',
        402 => 'PLAN_LIMIT',
        403 => 'FORBIDDEN',
        404 => 'NOT_FOUND',
        405 => 'BAD_REQUEST',
        409 => 'CONFLICT',
        410 => 'GONE',
        413 => 'TOO_LARGE',
        419 => 'UNAUTHENTICATED',
        422 => 'VALIDATION',
        423 => 'TENANT_SUSPENDED',
        429 => 'RATE_LIMITED',
        502 => 'PROVIDER_ERROR',
        503 => 'UNAVAILABLE',
    ];

    public static function requestId(?Request $request = null): ?string
    {
        $request ??= app()->bound('request') ? request() : null;
        $id = $request?->attributes->get(self::ATTRIBUTE);

        return is_string($id) ? $id : null;
    }

    public static function assignId(Request $request): string
    {
        $incoming = (string) $request->headers->get(self::HEADER, '');
        $id = preg_match('/^[A-Za-z0-9._:-]{8,100}$/', $incoming) ? $incoming : (string) Str::uuid();
        $request->attributes->set(self::ATTRIBUTE, $id);

        return $id;
    }

    public static function codeFor(int $status, ?string $current = null): string
    {
        if ($current && in_array($current, self::CODES, true)) {
            return $current;
        }

        return self::BY_STATUS[$status] ?? ($status >= 500 ? 'SERVER_ERROR' : 'BAD_REQUEST');
    }

    public static function envelope(Response $response, ?string $requestId): Response
    {
        $status = $response->getStatusCode();

        if (! $response instanceof JsonResponse || $status < 400) {
            return $response;
        }

        $data = $response->getData(true);
        $data = is_array($data) ? $data : ['message' => is_string($data) ? $data : ''];
        $current = isset($data['code']) && is_string($data['code']) ? $data['code'] : null;
        $message = isset($data['message']) && is_string($data['message']) && $data['message'] !== ''
            ? $data['message']
            : (ErrorMessages::BY_STATUS[$status] ?? ($status >= 500 ? ErrorMessages::BY_STATUS[500] : ErrorMessages::OTHER_CLIENT_ERROR));

        $error = ['code' => self::codeFor($status, $current), 'message' => $message];

        if ($current && $current !== $error['code']) {
            $error['reason'] = $current;
        }

        if (isset($data['errors']) && is_array($data['errors'])) {
            $error['errors'] = $data['errors'];
        }

        if (isset($data['rule']) && is_string($data['rule'])) {
            $error['rule'] = $data['rule'];
        }

        if ($requestId) {
            $error['request_id'] = $requestId;
        }

        $data['message'] = $message;
        $data['error'] = $error;

        return $response->setData($data);
    }
}
