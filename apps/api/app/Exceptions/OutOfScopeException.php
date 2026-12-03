<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

class OutOfScopeException extends HttpException
{
    public const CODE = 'OUT_OF_SCOPE';

    public function __construct(string $message)
    {
        parent::__construct(403, $message);
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'code' => self::CODE], 403);
    }
}
