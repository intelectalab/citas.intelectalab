<?php

namespace App\Support\Payments;

use Illuminate\Http\Request;

interface PaymentProvider
{
    public function key(): string;

    public function simulated(): bool;

    public function checkout(object $link): array;

    public function status(string $externalId): ?array;

    public function refund(object $payment, float $amount, ?string $key = null): array;

    public function refunded(object $payment): ?float;

    public function repeatsRefundsSafely(): bool;

    public function parse(Request $request): ?array;

    public function test(): array;
}
