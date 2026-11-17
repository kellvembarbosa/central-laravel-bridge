<?php

namespace Central\Bridge\Tests\Fixtures;

/** Só busca de usuários, metade de `suspend` e metade de `invoices`. */
class PartialHandlers
{
    public function searchUsers(string $query, int $page, int $perPage): array
    {
        return ['data' => [], 'hasMore' => false];
    }

    public function suspend(string $ref, string $reason, string $actor): void {}

    public function invoiceRequest(string $provider, string $paymentId): array
    {
        return ['requested' => false];
    }

    /** Método não público não conta como capacidade. */
    protected function metrics(string $from, string $to): array
    {
        return [];
    }
}
