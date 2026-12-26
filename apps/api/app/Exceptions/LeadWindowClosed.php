<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

class LeadWindowClosed extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('No te ha escrito en las últimas 24 horas. WhatsApp solo deja escribirle con una plantilla aprobada: elige una.');
    }

    public function report(): bool
    {
        return true;
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'code' => 'WINDOW_CLOSED', 'errors' => ['template' => [$this->getMessage()]]], 422);
    }
}
