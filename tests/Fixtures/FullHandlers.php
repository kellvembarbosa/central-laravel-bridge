<?php

namespace Central\Bridge\Tests\Fixtures;

use Central\Bridge\BridgeError;
use Illuminate\Support\Carbon;
use RuntimeException;

/** Implementa todas as capacidades e registra as chamadas. */
class FullHandlers
{
    /** @var list<array{0: string, 1: array}> */
    public static array $calls = [];

    public static bool $failNext = false;

    public static function reset(): void
    {
        self::$calls = [];
        self::$failNext = false;
    }

    public static function callsTo(string $method): array
    {
        return array_values(array_filter(self::$calls, fn ($call) => $call[0] === $method));
    }

    private function record(string $method, array $args): void
    {
        self::$calls[] = [$method, $args];
        if (self::$failNext) {
            self::$failNext = false;
            throw new RuntimeException('segredo interno do produto');
        }
    }

    private function subscription(): array
    {
        return [
            'ref' => 'sub_1',
            'userRef' => 42,
            'provider' => 'asaas',
            'providerSubscriptionId' => 'sub_abc',
            'status' => 'active',
            'plan' => 'pro',
            'amountCents' => 2990,
            'currency' => 'BRL',
            'interval' => 'month',
            'currentPeriodEnd' => Carbon::parse('2026-12-17T12:00:00Z'),
        ];
    }

    private function user(): array
    {
        return [
            'ref' => 42,
            'email' => 'ana@cliente.test',
            'name' => 'Ana',
            'plan' => 'pro',
            'suspended' => false,
            'createdAt' => '2026-01-01T00:00:00.000+00:00',
            'lastSeenAt' => null,
            'passwordHash' => 'nunca-sai',
        ];
    }

    public function paymentOwner(string $provider, string $paymentId): array
    {
        $this->record(__FUNCTION__, func_get_args());

        return ['owned' => true, 'userRef' => 42, 'kind' => 'order', 'localStatus' => 'paid', 'cpf' => '000'];
    }

    public function invoiceRequest(string $provider, string $paymentId): array
    {
        $this->record(__FUNCTION__, func_get_args());

        return [
            'requested' => true,
            'requestRef' => 'req_1',
            'email' => 'ana@cliente.test',
            'serviceDescription' => 'Plano Pro',
            'taker' => ['document' => '12345678000195', 'name' => 'ACME'],
        ];
    }

    public function subscriptions(?string $status, int $page, int $perPage): array
    {
        $this->record(__FUNCTION__, func_get_args());

        return ['data' => [$this->subscription()], 'hasMore' => true];
    }

    public function searchUsers(string $query, int $page, int $perPage): array
    {
        $this->record(__FUNCTION__, func_get_args());

        return ['data' => [$this->user()], 'hasMore' => false];
    }

    public function findUser(string $ref): ?array
    {
        $this->record(__FUNCTION__, func_get_args());
        if ($ref === 'missing') {
            return null;
        }

        return $this->user() + [
            'limits' => ['projects' => 10, 'seats' => null],
            'usage' => [],
            'subscriptions' => [$this->subscription()],
            'recentEvents' => [['type' => 'login', 'at' => '2026-11-01T10:00:00.000+00:00', 'description' => null]],
        ];
    }

    public function changePlan(string $ref, array $change, string $actor): void
    {
        $this->record(__FUNCTION__, func_get_args());
        if ($ref === 'missing') {
            throw BridgeError::notFound();
        }
    }

    public function sendPasswordReset(string $ref, string $actor): void
    {
        $this->record(__FUNCTION__, func_get_args());
    }

    public function suspend(string $ref, string $reason, string $actor): void
    {
        $this->record(__FUNCTION__, func_get_args());
    }

    public function unsuspend(string $ref, string $reason, string $actor): void
    {
        $this->record(__FUNCTION__, func_get_args());
    }

    public function metrics(string $from, string $to): array
    {
        $this->record(__FUNCTION__, func_get_args());

        return [['date' => $from, 'metrics' => ['signups' => 3]], ['date' => $to, 'metrics' => []]];
    }

    public function receiveInvoice(array $delivery, string $actor): void
    {
        $this->record(__FUNCTION__, func_get_args());
    }

    public function paymentEvent(array $event, string $actor): void
    {
        $this->record(__FUNCTION__, func_get_args());
    }

    public function paymentNotice(array $notice, string $actor): void
    {
        $this->record(__FUNCTION__, func_get_args());
    }
}
