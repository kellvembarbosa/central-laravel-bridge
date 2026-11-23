<?php

namespace Central\Bridge\Tests;

use Central\Bridge\Bridge;
use Central\Bridge\BridgeError;
use Central\Bridge\Signature;
use Central\Bridge\Tests\Fixtures\FullHandlers;
use Central\Bridge\Tests\Fixtures\PartialHandlers;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

class BridgeTest extends TestCase
{
    private const HEALTH = '/central-api/v1/health';

    /* ------------------------- ordem das verificações ------------------------- */

    public function test_disabled_answers_404_before_anything_else(): void
    {
        config(['central-bridge.enabled' => false, 'central-bridge.allowed_ips' => '10.0.0.1']);

        $this->assertBridgeError($this->raw('GET', self::HEALTH), 404, 'not_found', 'Recurso não encontrado.');
        $this->assertBridgeError($this->central('GET', self::HEALTH), 404, 'not_found');
    }

    public function test_ip_not_allowed_answers_403_before_the_signature(): void
    {
        config(['central-bridge.allowed_ips' => '10.0.0.1, 10.0.0.2']);

        $this->assertBridgeError($this->raw('GET', self::HEALTH), 403, 'ip_not_allowed', 'Endereço IP não autorizado.');
        $this->assertBridgeError($this->central('GET', self::HEALTH), 403, 'ip_not_allowed');
    }

    public function test_allowed_ip_passes(): void
    {
        config(['central-bridge.allowed_ips' => ['10.0.0.1', '::ffff:127.0.0.1']]);
        $this->central('GET', self::HEALTH)->assertOk();

        config(['central-bridge.allowed_ips' => '10.0.0.1,127.0.0.1']);
        $this->central('GET', self::HEALTH)->assertOk();
    }

    public function test_missing_credentials_answer_401_unauthorized(): void
    {
        $message = 'Requisição sem autenticação válida da Central.';
        $sig = Signature::sign(self::TOKEN, 'GET', self::HEALTH, self::NOW, '');

        $this->assertBridgeError($this->raw('GET', self::HEALTH), 401, 'unauthorized', $message);
        $this->assertBridgeError($this->raw('GET', self::HEALTH, '', ['X-Central-Signature' => $sig]), 401, 'unauthorized');
        $this->assertBridgeError($this->raw('GET', self::HEALTH, '', ['X-Central-Timestamp' => (string) self::NOW]), 401, 'unauthorized');
        $this->assertBridgeError($this->central('GET', self::HEALTH, '', ['X-Central-Timestamp' => 'agora']), 401, 'unauthorized');

        config(['central-bridge.token' => null]);
        $this->assertBridgeError($this->central('GET', self::HEALTH), 401, 'unauthorized');
    }

    public function test_clock_skew_answers_401_before_the_signature_check(): void
    {
        $old = (string) (self::NOW - 301);
        $response = $this->raw('GET', self::HEALTH, '', ['X-Central-Timestamp' => $old, 'X-Central-Signature' => 'not-even-hex']);
        $this->assertBridgeError($response, 401, 'timestamp_skew', 'Requisição expirada: o relógio difere em mais de 5 minutos.');

        Carbon::setTestNow(Carbon::createFromTimestamp(self::NOW + 300));
        $this->central('GET', self::HEALTH)->assertOk();
        Carbon::setTestNow(Carbon::createFromTimestamp(self::NOW + 301));
        $this->assertBridgeError($this->central('GET', self::HEALTH), 401, 'timestamp_skew');
    }

    public function test_bad_signature_answers_401_signature_invalid(): void
    {
        $other = Signature::sign('outro-token', 'GET', self::HEALTH, self::NOW, '');
        $this->assertBridgeError(
            $this->central('GET', self::HEALTH, '', ['X-Central-Signature' => $other]),
            401, 'signature_invalid', 'Assinatura da Central inválida.',
        );

        // Corpo adulterado depois de assinado.
        $sig = Signature::sign(self::TOKEN, 'POST', '/central-api/v1/users/42/suspend', self::NOW, '{"reason":"Fraude"}');
        $response = $this->write('/central-api/v1/users/42/suspend', '{"reason":"outro"}', 'k', ['X-Central-Signature' => $sig]);
        $this->assertBridgeError($response, 401, 'signature_invalid');

        // A query faz parte do caminho assinado.
        $sig = Signature::sign(self::TOKEN, 'GET', '/central-api/v1/users?q=ana', self::NOW, '');
        $this->assertBridgeError($this->central('GET', '/central-api/v1/users?q=bob', '', ['X-Central-Signature' => $sig]), 401, 'signature_invalid');

        $this->assertSame([], FullHandlers::$calls);
    }

    public function test_uppercase_signature_and_signature_vectors_pass_over_http(): void
    {
        $upper = strtoupper(Signature::sign(self::TOKEN, 'GET', self::HEALTH, self::NOW, ''));
        $this->central('GET', self::HEALTH, '', ['X-Central-Signature' => $upper])->assertOk();

        foreach (self::vectors('signature.json')['cases'] as $case) {
            if ($case['expect'] !== 'valid' || ! in_array($case['name'], ['get_health', 'get_with_query'], true)) {
                continue;
            }
            $this->raw('GET', $case['path'], '', [
                'X-Central-Timestamp' => (string) $case['timestamp'],
                'X-Central-Signature' => $case['signature'],
            ])->assertOk();
        }
        $this->assertSame(['ana@x.com', 2, 25], FullHandlers::callsTo('searchUsers')[0][1]);
    }

    public function test_unknown_path_or_method_is_404_only_after_verification(): void
    {
        $this->assertBridgeError($this->raw('GET', '/central-api/v1/nope'), 401, 'unauthorized');
        $this->assertBridgeError($this->central('GET', '/central-api/v1/nope/deeper'), 404, 'not_found', 'Recurso não encontrado.');
        $this->assertBridgeError($this->central('GET', '/central-api/v1'), 404, 'not_found');
        $this->assertBridgeError($this->central('POST', self::HEALTH), 404, 'not_found');
        $this->assertBridgeError($this->central('DELETE', '/central-api/v1/users/42'), 404, 'not_found');
    }

    public function test_routes_leave_the_web_group_and_echo_the_request_id(): void
    {
        $response = $this->central('GET', self::HEALTH, '', ['X-Central-Request-Id' => 'req-123']);

        $response->assertOk()->assertHeader('X-Central-Request-Id', 'req-123');
        $this->assertSame([], $response->headers->getCookies(), 'sem sessão/cookie de CSRF');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('application/json', $response->headers->get('Content-Type'));

        $bad = $this->central('GET', self::HEALTH, '', ['X-Central-Request-Id' => 'tem espaço']);
        $this->assertFalse($bad->headers->has('X-Central-Request-Id'));
    }

    /* ------------------------------ health ------------------------------ */

    public function test_health_announces_every_capability(): void
    {
        $this->assertSame('1.1.0', Bridge::VERSION);
        $this->central('GET', self::HEALTH)->assertOk()->assertExactJson([
            'version' => '1.1.0',
            'product' => 'demo',
            'capabilities' => [
                'payment_owner', 'subscriptions', 'users_search', 'user_detail', 'change_plan',
                'password_reset', 'suspend', 'metrics', 'invoices', 'payment_events', 'payment_notices',
            ],
        ]);
    }

    public function test_health_announces_only_what_the_handler_class_implements(): void
    {
        config(['central-bridge.handlers' => PartialHandlers::class]);
        $this->central('GET', self::HEALTH)->assertOk()->assertJsonPath('capabilities', ['users_search']);

        config(['central-bridge.handlers' => null]);
        $this->central('GET', self::HEALTH)->assertOk()->assertJsonPath('capabilities', []);
    }

    /* --------------------------- leituras (GET) --------------------------- */

    public function test_payment_owner(): void
    {
        $this->central('GET', '/central-api/v1/payments/woovi/pay_1/owner')->assertOk()->assertExactJson([
            'owned' => true, 'user_ref' => '42', 'kind' => 'order', 'local_status' => 'paid',
        ]);
        $this->assertSame(['woovi', 'pay_1'], FullHandlers::callsTo('paymentOwner')[0][1]);
    }

    public function test_invoice_request_keeps_only_taker_document(): void
    {
        $this->central('GET', '/central-api/v1/payments/asaas/pay_9/invoice-request')->assertOk()->assertExactJson([
            'requested' => true,
            'request_ref' => 'req_1',
            'email' => 'ana@cliente.test',
            'service_description' => 'Plano Pro',
            'taker' => ['document' => '12345678000195', 'name' => 'ACME'],
        ]);
        $this->assertSame(['asaas', 'pay_9'], FullHandlers::callsTo('invoiceRequest')[0][1]);
    }

    public function test_subscriptions_page(): void
    {
        $this->central('GET', '/central-api/v1/subscriptions?status=active&page=3')->assertOk()->assertExactJson([
            'data' => [[
                'ref' => 'sub_1',
                'user_ref' => '42',
                'provider' => 'asaas',
                'provider_subscription_id' => 'sub_abc',
                'status' => 'active',
                'plan' => 'pro',
                'amount_cents' => 2990,
                'currency' => 'BRL',
                'interval' => 'month',
                'current_period_end' => '2026-12-17T12:00:00.000+00:00',
            ]],
            'page' => 3,
            'per_page' => 25,
            'has_more' => true,
        ]);
        $this->assertSame(['active', 3, 25], FullHandlers::callsTo('subscriptions')[0][1]);

        $this->central('GET', '/central-api/v1/subscriptions')->assertOk()->assertJsonPath('page', 1);
        $this->assertSame([null, 1, 25], FullHandlers::callsTo('subscriptions')[1][1]);
    }

    public function test_subscriptions_validation(): void
    {
        $this->assertBridgeError(
            $this->central('GET', '/central-api/v1/subscriptions?status=bogus'), 422, 'validation_failed',
            'Dados inválidos: "status" deve ser um de trialing, active, past_due, canceled, expired, paused.',
        );
        foreach (['0', 'abc', '-1', '1.5'] as $page) {
            $this->assertBridgeError(
                $this->central('GET', "/central-api/v1/subscriptions?page={$page}"), 422, 'validation_failed',
                'Dados inválidos: "page" deve ser um inteiro maior ou igual a 1.',
            );
        }
        $this->assertSame([], FullHandlers::$calls);
    }

    public function test_search_users_sanitizes_the_response(): void
    {
        $response = $this->central('GET', '/central-api/v1/users?q=ana%40x.com&page=2');

        $response->assertOk()->assertExactJson([
            'data' => [[
                'ref' => '42',
                'email' => 'ana@cliente.test',
                'name' => 'Ana',
                'plan' => 'pro',
                'suspended' => false,
                'created_at' => '2026-01-01T00:00:00.000+00:00',
                'last_seen_at' => null,
            ]],
            'page' => 2,
            'per_page' => 25,
            'has_more' => false,
        ]);
        $this->assertSame(['ana@x.com', 2, 25], FullHandlers::callsTo('searchUsers')[0][1]);

        $this->assertBridgeError(
            $this->central('GET', '/central-api/v1/users?q='.str_repeat('a', 192)), 422, 'validation_failed',
            'Dados inválidos: "q" aceita no máximo 191 caracteres.',
        );
    }

    public function test_find_user_detail_and_unknown_user(): void
    {
        $response = $this->central('GET', '/central-api/v1/users/42')->assertOk();

        $response->assertJsonPath('ref', '42')
            ->assertJsonPath('limits', ['projects' => 10, 'seats' => null])
            ->assertJsonPath('subscriptions.0.provider_subscription_id', 'sub_abc')
            ->assertJsonPath('recent_events', [['type' => 'login', 'at' => '2026-11-01T10:00:00.000+00:00', 'description' => null]]);
        $this->assertStringContainsString('"usage":{}', $response->getContent());
        $this->assertStringNotContainsString('nunca-sai', $response->getContent());

        $this->assertBridgeError($this->central('GET', '/central-api/v1/users/missing'), 404, 'not_found', 'Usuário não encontrado.');
    }

    public function test_metrics(): void
    {
        $response = $this->central('GET', '/central-api/v1/metrics?from=2026-11-01&to=2026-11-02')->assertOk();

        $this->assertSame(
            '{"data":[{"date":"2026-11-01","metrics":{"signups":3}},{"date":"2026-11-02","metrics":{}}]}',
            $response->getContent(),
        );
        $this->assertSame(['2026-11-01', '2026-11-02'], FullHandlers::callsTo('metrics')[0][1]);

        foreach (['', '?from=2026-11-01', '?from=2026-11-02&to=2026-11-01', '?from=2026-02-30&to=2026-03-01', '?from=01/11/2026&to=2026-11-02'] as $query) {
            $this->assertBridgeError(
                $this->central('GET', '/central-api/v1/metrics'.$query), 422, 'validation_failed',
                'Dados inválidos: informe "from" e "to" no formato YYYY-MM-DD, com from <= to.',
            );
        }
    }

    /* --------------------------- escritas (POST) --------------------------- */

    public function test_change_plan(): void
    {
        $body = ['plan' => 'pro', 'until' => '2027-01-31', 'reason' => 'Cortesia'];
        $this->write('/central-api/v1/users/42/plan', $body)->assertOk()->assertExactJson(['ok' => true]);
        $this->assertSame(['42', $body, self::ACTOR], FullHandlers::callsTo('changePlan')[0][1]);

        $this->write('/central-api/v1/users/42/plan', ['plan' => 'free', 'reason' => 'Fim'], 'k2')->assertOk();
        $this->assertNull(FullHandlers::callsTo('changePlan')[1][1][1]['until']);
    }

    public function test_change_plan_validation_and_unknown_user(): void
    {
        $cases = [
            ['{"reason":"x"}', 'Dados inválidos: o campo "plan" é obrigatório.'],
            ['{"plan":"pro","reason":"  "}', 'Dados inválidos: o campo "reason" é obrigatório.'],
            [json_encode(['plan' => str_repeat('p', 65), 'reason' => 'x']), 'Dados inválidos: o campo "plan" aceita no máximo 64 caracteres.'],
            [json_encode(['plan' => 'pro', 'reason' => str_repeat('r', 501)]), 'Dados inválidos: o campo "reason" aceita no máximo 500 caracteres.'],
            ['{"plan":"pro","reason":"x","until":"31/01/2027"}', 'Dados inválidos: o campo "until" deve ser uma data YYYY-MM-DD ou null.'],
            ['{"plan":', 'Dados inválidos: o corpo não é um JSON válido.'],
            ['[1,2]', 'Dados inválidos: o corpo deve ser um objeto JSON.'],
        ];
        foreach ($cases as $i => [$body, $message]) {
            $this->assertBridgeError($this->write('/central-api/v1/users/42/plan', $body, "v{$i}"), 422, 'validation_failed', $message);
        }
        $this->assertSame([], FullHandlers::callsTo('changePlan'));

        $response = $this->write('/central-api/v1/users/missing/plan', ['plan' => 'pro', 'reason' => 'x'], 'nf');
        $this->assertBridgeError($response, 404, 'not_found', 'Usuário não encontrado.');
    }

    public function test_password_reset(): void
    {
        $this->write('/central-api/v1/users/42/password-reset')->assertOk()
            ->assertExactJson(['ok' => true, 'message' => 'E-mail de redefinição enviado.']);
        $this->assertSame(['42', self::ACTOR], FullHandlers::callsTo('sendPasswordReset')[0][1]);
    }

    public function test_suspend_and_unsuspend(): void
    {
        $this->write('/central-api/v1/users/42/suspend', ['reason' => 'Fraude confirmada'], 's1')->assertOk()->assertExactJson(['ok' => true]);
        $this->write('/central-api/v1/users/42/unsuspend', ['reason' => 'Engano'], 's2')->assertOk()->assertExactJson(['ok' => true]);

        $this->assertSame(['42', 'Fraude confirmada', self::ACTOR], FullHandlers::callsTo('suspend')[0][1]);
        $this->assertSame(['42', 'Engano', self::ACTOR], FullHandlers::callsTo('unsuspend')[0][1]);

        $this->assertBridgeError($this->write('/central-api/v1/users/42/suspend', '', 's3'), 422, 'validation_failed', 'Dados inválidos: o campo "reason" é obrigatório.');
    }

    public function test_receive_invoice(): void
    {
        $wire = [
            'invoice_id' => 7, 'request_ref' => 'req_1', 'provider' => 'woovi', 'payment_id' => 'pay_1',
            'status' => 'issued', 'number' => 15, 'access_key' => 'NFS123', 'issued_at' => '2026-11-17T12:00:00.000+00:00',
            'pdf_url' => 'https://central.test/i/7.pdf', 'xml_url' => null, 'message' => null, 'view_url' => 'https://central.test/i/7',
        ];
        $this->write('/central-api/v1/invoices', $wire)->assertOk()->assertExactJson(['ok' => true]);

        $this->assertSame([[
            'invoiceId' => '7', 'requestRef' => 'req_1', 'provider' => 'woovi', 'paymentId' => 'pay_1',
            'status' => 'issued', 'number' => '15', 'accessKey' => 'NFS123', 'issuedAt' => '2026-11-17T12:00:00.000+00:00',
            'pdfUrl' => 'https://central.test/i/7.pdf', 'xmlUrl' => null, 'message' => null, 'viewUrl' => 'https://central.test/i/7',
        ], self::ACTOR], FullHandlers::callsTo('receiveInvoice')[0][1]);

        unset($wire['view_url']);
        $this->write('/central-api/v1/invoices', $wire, 'k2')->assertOk();
        $this->assertArrayNotHasKey('viewUrl', FullHandlers::callsTo('receiveInvoice')[1][1][0]);

        $this->assertBridgeError(
            $this->write('/central-api/v1/invoices', ['status' => 'pending'] + $wire, 'k3'), 422, 'validation_failed',
            'Dados inválidos: o campo "status" deve ser "issued" ou "canceled".',
        );
        $this->assertBridgeError(
            $this->write('/central-api/v1/invoices', ['number' => ['x']] + $wire, 'k4'), 422, 'validation_failed',
            'Dados inválidos: o campo "number" deve ser texto.',
        );
    }

    public static function routes(): array
    {
        return [
            'paymentOwner' => ['GET', '/central-api/v1/payments/woovi/p1/owner', ''],
            'invoiceRequest' => ['GET', '/central-api/v1/payments/woovi/p1/invoice-request', ''],
            'subscriptions' => ['GET', '/central-api/v1/subscriptions', ''],
            'searchUsers' => ['GET', '/central-api/v1/users', ''],
            'findUser' => ['GET', '/central-api/v1/users/42', ''],
            'metrics' => ['GET', '/central-api/v1/metrics?from=2026-11-01&to=2026-11-02', ''],
            'changePlan' => ['POST', '/central-api/v1/users/42/plan', '{"plan":"pro","reason":"x"}'],
            'sendPasswordReset' => ['POST', '/central-api/v1/users/42/password-reset', ''],
            'suspend' => ['POST', '/central-api/v1/users/42/suspend', '{"reason":"x"}'],
            'unsuspend' => ['POST', '/central-api/v1/users/42/unsuspend', '{"reason":"x"}'],
            'receiveInvoice' => ['POST', '/central-api/v1/invoices', '{"status":"issued"}'],
            'paymentEvent' => ['POST', '/central-api/v1/payment-events', '{}'],
            'paymentNotice' => ['POST', '/central-api/v1/payment-notices', '{}'],
        ];
    }

    #[DataProvider('routes')]
    public function test_route_without_its_handler_method_answers_501(string $method, string $uri, string $body): void
    {
        config(['central-bridge.handlers' => null]);

        $response = $method === 'POST' ? $this->write($uri, $body) : $this->central('GET', $uri);

        $this->assertBridgeError($response, 501, 'capability_unsupported', 'Este produto não oferece esta operação.');
    }

    public function test_partial_handlers_serve_what_exists_and_refuse_the_rest(): void
    {
        config(['central-bridge.handlers' => PartialHandlers::class]);

        $this->central('GET', '/central-api/v1/users')->assertOk();
        $this->write('/central-api/v1/users/42/suspend', ['reason' => 'x'], 'a')->assertOk();
        $this->central('GET', '/central-api/v1/payments/woovi/p1/invoice-request')->assertOk()->assertJsonPath('taker', null);
        $this->assertBridgeError($this->write('/central-api/v1/users/42/unsuspend', ['reason' => 'x'], 'b'), 501, 'capability_unsupported');
        $this->assertBridgeError($this->central('GET', '/central-api/v1/metrics?from=2026-11-01&to=2026-11-02'), 501, 'capability_unsupported');
        $this->assertBridgeError($this->central('GET', '/central-api/v1/users/42'), 501, 'capability_unsupported');
    }

    /* ------------------------ ator e idempotência ------------------------ */

    public function test_writes_require_a_valid_actor(): void
    {
        $uri = '/central-api/v1/users/42/suspend';
        $message = 'Informe quem pediu a ação (X-Central-Actor).';

        $this->assertBridgeError($this->central('POST', $uri, ['reason' => 'x'], ['X-Idempotency-Key' => 'k']), 422, 'missing_actor', $message);
        $this->assertBridgeError($this->write($uri, ['reason' => 'x'], 'k', ['X-Central-Actor' => 'nao-e-email']), 422, 'missing_actor', $message);
        $this->assertSame([], FullHandlers::$calls);
    }

    public function test_writes_require_an_idempotency_key(): void
    {
        $uri = '/central-api/v1/users/42/suspend';
        $message = 'Dados inválidos: informe X-Idempotency-Key com 1 a 128 caracteres.';

        $this->assertBridgeError($this->central('POST', $uri, ['reason' => 'x'], ['X-Central-Actor' => self::ACTOR]), 422, 'validation_failed', $message);
        $this->assertBridgeError($this->write($uri, ['reason' => 'x'], str_repeat('k', 129)), 422, 'validation_failed', $message);
        $this->write($uri, ['reason' => 'x'], str_repeat('k', 128))->assertOk();
        $this->assertCount(1, FullHandlers::$calls);
    }

    public function test_same_key_and_body_replays_the_stored_response(): void
    {
        $uri = '/central-api/v1/users/42/password-reset';

        $first = $this->write($uri, '', 'replay-1')->assertOk();
        $this->assertFalse($first->headers->has('X-Idempotency-Replayed'));

        $second = $this->write($uri, '', 'replay-1')->assertOk()->assertHeader('X-Idempotency-Replayed', 'true');
        $this->assertSame($first->getContent(), $second->getContent());
        $this->assertCount(1, FullHandlers::callsTo('sendPasswordReset'));
    }

    public function test_same_key_with_other_content_is_a_conflict(): void
    {
        $this->write('/central-api/v1/users/42/suspend', ['reason' => 'a'], 'c-1')->assertOk();

        $message = 'Esta chave de idempotência já foi usada com outro conteúdo.';
        $this->assertBridgeError($this->write('/central-api/v1/users/42/suspend', ['reason' => 'b'], 'c-1'), 409, 'idempotency_conflict', $message);
        $this->assertBridgeError($this->write('/central-api/v1/users/43/suspend', ['reason' => 'a'], 'c-1'), 409, 'idempotency_conflict', $message);
        $this->assertCount(1, FullHandlers::callsTo('suspend'));
    }

    public function test_key_still_running_is_a_conflict(): void
    {
        $lock = Cache::lock(Bridge::idempotencyLockKey('busy'), 60);
        $this->assertTrue($lock->get());

        $response = $this->write('/central-api/v1/users/42/suspend', ['reason' => 'a'], 'busy');
        $this->assertBridgeError($response, 409, 'idempotency_conflict', BridgeError::IN_PROGRESS);
        $this->assertSame('Outra requisição com esta chave de idempotência ainda está em andamento.', BridgeError::IN_PROGRESS);
        $this->assertSame([], FullHandlers::$calls);

        $lock->release();
        $this->write('/central-api/v1/users/42/suspend', ['reason' => 'a'], 'busy')->assertOk();
    }

    public function test_4xx_responses_are_stored_and_5xx_are_not(): void
    {
        $uri = '/central-api/v1/users/42/suspend';

        $this->assertBridgeError($this->write($uri, '{}', 'bad'), 422, 'validation_failed');
        $replayed = $this->write($uri, '{}', 'bad')->assertStatus(422)->assertHeader('X-Idempotency-Replayed', 'true');
        $this->assertSame('validation_failed', $replayed->json('error.code'));

        Exceptions::fake();
        FullHandlers::$failNext = true;
        $this->assertBridgeError($this->write($uri, ['reason' => 'a'], 'retry'), 500, 'internal_error');

        $again = $this->write($uri, ['reason' => 'a'], 'retry')->assertOk();
        $this->assertFalse($again->headers->has('X-Idempotency-Replayed'));
        $this->assertCount(2, FullHandlers::callsTo('suspend'));
        $this->assertNull(Cache::get(Bridge::idempotencyLockKey('retry')));
    }

    public function test_the_record_expires_after_24_hours(): void
    {
        $uri = '/central-api/v1/users/42/password-reset';
        $this->write($uri, '', 'ttl')->assertOk();

        Carbon::setTestNow(Carbon::createFromTimestamp(self::NOW + 86399));
        $this->central('POST', $uri, '', $this->at(self::NOW + 86399, $uri, 'ttl'))->assertHeader('X-Idempotency-Replayed', 'true');

        Carbon::setTestNow(Carbon::createFromTimestamp(self::NOW + 86401));
        $late = $this->central('POST', $uri, '', $this->at(self::NOW + 86401, $uri, 'ttl'))->assertOk();
        $this->assertFalse($late->headers->has('X-Idempotency-Replayed'));
        $this->assertCount(2, FullHandlers::callsTo('sendPasswordReset'));
    }

    private function at(int $timestamp, string $uri, string $key): array
    {
        return [
            'X-Central-Timestamp' => (string) $timestamp,
            'X-Central-Signature' => Signature::sign(self::TOKEN, 'POST', $uri, $timestamp, ''),
            'X-Central-Actor' => self::ACTOR,
            'X-Idempotency-Key' => $key,
        ];
    }

    /* ------------------------------ erros ------------------------------ */

    public function test_handler_exception_answers_500_without_detail_and_is_reported(): void
    {
        Exceptions::fake();
        FullHandlers::$failNext = true;

        $response = $this->central('GET', '/central-api/v1/users/42');

        $this->assertBridgeError($response, 500, 'internal_error', 'Erro interno no produto.');
        $this->assertSame(['error' => ['code' => 'internal_error', 'message' => 'Erro interno no produto.']], $response->json());
        $this->assertStringNotContainsString('segredo interno', $response->getContent());
        Exceptions::assertReported(RuntimeException::class);
    }

    public function test_bridge_error_maps_code_to_status_and_message(): void
    {
        foreach (BridgeError::ERRORS as $code => [$status, $message]) {
            $error = new BridgeError($code);
            $this->assertSame([$code, $status, $message], [$error->errorCode, $error->status, $error->getMessage()]);
        }
        $this->assertSame(['error' => ['code' => 'not_found', 'message' => 'Usuário não encontrado.']], BridgeError::notFound()->toBody());
        $this->assertSame(422, BridgeError::validation('x')->status);
        $this->assertSame('internal_error', (new BridgeError('qualquer'))->errorCode);
    }
}
