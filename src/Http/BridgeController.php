<?php

namespace Central\Bridge\Http;

use Central\Bridge\Bridge;
use Central\Bridge\BridgeError;
use Central\Bridge\Sanitizer;
use Central\Bridge\Wire;
use Closure;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Despacha cada rota do contrato (§7) para o handler do produto, converte
 * para o fio, sanitiza e aplica ator + idempotência nas escritas (§3).
 */
class BridgeController
{
    public const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    public function health(): JsonResponse
    {
        return $this->respond(fn () => [
            'version' => Bridge::VERSION,
            'product' => trim((string) config('central-bridge.product')),
            'capabilities' => Bridge::capabilities(),
        ]);
    }

    public function paymentOwner(string $provider, string $paymentId): JsonResponse
    {
        return $this->respond(fn () => Wire::paymentOwner($this->call('paymentOwner', $provider, $paymentId)));
    }

    public function invoiceRequest(string $provider, string $paymentId): JsonResponse
    {
        return $this->respond(
            fn () => Wire::invoiceRequest($this->call('invoiceRequest', $provider, $paymentId)),
            ['taker.document'],
        );
    }

    public function subscriptions(Request $request): JsonResponse
    {
        return $this->respond(function () use ($request) {
            $this->need('subscriptions');
            $query = $this->query($request);
            $status = $query['status'] ?? '';
            if ($status !== '' && ! in_array($status, Wire::SUBSCRIPTION_STATUSES, true)) {
                throw BridgeError::validation('Dados inválidos: "status" deve ser um de '.implode(', ', Wire::SUBSCRIPTION_STATUSES).'.');
            }
            $page = $this->page($query);

            return Wire::page(
                $this->call('subscriptions', $status === '' ? null : $status, $page, Bridge::PER_PAGE),
                $page, Bridge::PER_PAGE, Wire::subscription(...),
            );
        });
    }

    public function searchUsers(Request $request): JsonResponse
    {
        return $this->respond(function () use ($request) {
            $this->need('searchUsers');
            $query = $this->query($request);
            $q = $query['q'] ?? '';
            if (! is_string($q) || mb_strlen($q) > 191) {
                throw BridgeError::validation('Dados inválidos: "q" aceita no máximo 191 caracteres.');
            }
            $page = $this->page($query);

            return Wire::page(
                $this->call('searchUsers', $q, $page, Bridge::PER_PAGE),
                $page, Bridge::PER_PAGE, Wire::userSummary(...),
            );
        });
    }

    public function findUser(string $ref): JsonResponse
    {
        return $this->respond(function () use ($ref) {
            $user = $this->call('findUser', $ref);
            if ($user === null) {
                throw BridgeError::notFound();
            }

            return Wire::userDetail($user);
        });
    }

    public function metrics(Request $request): JsonResponse
    {
        return $this->respond(function () use ($request) {
            $this->need('metrics');
            $query = $this->query($request);
            $from = $query['from'] ?? '';
            $to = $query['to'] ?? '';
            if (! Wire::isValidDate($from) || ! Wire::isValidDate($to) || $from > $to) {
                throw BridgeError::validation('Dados inválidos: informe "from" e "to" no formato YYYY-MM-DD, com from <= to.');
            }

            return Wire::metrics($this->call('metrics', $from, $to));
        });
    }

    public function changePlan(Request $request, string $ref): JsonResponse
    {
        return $this->write($request, function (string $actor) use ($request, $ref) {
            $this->need('changePlan');
            $this->call('changePlan', $ref, Wire::parsePlanChange($request->getContent()), $actor);

            return ['ok' => true];
        });
    }

    public function sendPasswordReset(Request $request, string $ref): JsonResponse
    {
        return $this->write($request, function (string $actor) use ($ref) {
            $this->call('sendPasswordReset', $ref, $actor);

            return ['ok' => true, 'message' => 'E-mail de redefinição enviado.'];
        });
    }

    public function suspend(Request $request, string $ref): JsonResponse
    {
        return $this->write($request, function (string $actor) use ($request, $ref) {
            $this->need('suspend');
            $this->call('suspend', $ref, Wire::parseReason($request->getContent()), $actor);

            return ['ok' => true];
        });
    }

    public function unsuspend(Request $request, string $ref): JsonResponse
    {
        return $this->write($request, function (string $actor) use ($request, $ref) {
            $this->need('unsuspend');
            $this->call('unsuspend', $ref, Wire::parseReason($request->getContent()), $actor);

            return ['ok' => true];
        });
    }

    public function receiveInvoice(Request $request): JsonResponse
    {
        return $this->write($request, function (string $actor) use ($request) {
            $this->need('receiveInvoice');
            $this->call('receiveInvoice', Wire::parseInvoiceDelivery($request->getContent()), $actor);

            return ['ok' => true];
        });
    }

    public function paymentEvent(Request $request): JsonResponse
    {
        return $this->write($request, function (string $actor) use ($request) {
            $this->need('paymentEvent');
            $this->call('paymentEvent', Wire::parsePaymentEvent(Wire::jsonObject($request->getContent())), $actor);

            return ['ok' => true];
        });
    }

    public function paymentNotice(Request $request): JsonResponse
    {
        return $this->write($request, function (string $actor) use ($request) {
            $this->need('paymentNotice');
            $this->call('paymentNotice', Wire::parsePaymentNotice(Wire::jsonObject($request->getContent())), $actor);

            return ['ok' => true];
        });
    }

    public function notFound(): JsonResponse
    {
        return $this->error(new BridgeError('not_found'));
    }

    /* ---------------------------------------------------------------- */

    /** Falha cedo (antes de validar a entrada) quando o produto não tem o método. */
    private function need(string $method): void
    {
        if (! Bridge::supports(Bridge::handlers(), $method)) {
            throw new BridgeError('capability_unsupported');
        }
    }

    private function call(string $method, mixed ...$args): mixed
    {
        $handlers = Bridge::handlers();
        if (! Bridge::supports($handlers, $method)) {
            throw new BridgeError('capability_unsupported');
        }

        return $handlers->{$method}(...$args);
    }

    /** Query string crua, como a Central assinou (sem passar pelos middlewares globais). */
    private function query(Request $request): array
    {
        parse_str((string) parse_url($request->getRequestUri(), PHP_URL_QUERY), $query);

        return $query;
    }

    private function page(array $query): int
    {
        $value = $query['page'] ?? '';
        if ($value === '') {
            return 1;
        }
        if (! is_string($value) || preg_match('/\A\d{1,9}\z/', $value) !== 1 || (int) $value < 1) {
            throw BridgeError::validation('Dados inválidos: "page" deve ser um inteiro maior ou igual a 1.');
        }

        return (int) $value;
    }

    private function error(BridgeError $error): JsonResponse
    {
        return new JsonResponse($error->toBody(), $error->status, [], self::JSON_FLAGS);
    }

    /** Executa, sanitiza a resposta 200 e traduz os erros (§4, §5). */
    private function respond(Closure $run, array $allow = []): JsonResponse
    {
        try {
            return new JsonResponse(Sanitizer::clean($run(), $allow), 200, [], self::JSON_FLAGS);
        } catch (BridgeError $error) {
            return $this->error($error);
        } catch (Throwable $error) {
            app(ExceptionHandler::class)->report($error);

            return $this->error(new BridgeError('internal_error'));
        }
    }

    /**
     * Escrita (§3): ator, chave de idempotência, replay/conflito e trava atômica.
     *
     * @param  Closure(string $actor): array  $run
     */
    private function write(Request $request, Closure $run): JsonResponse
    {
        $actor = trim((string) $request->headers->get('X-Central-Actor'));
        if ($actor === '' || strlen($actor) > 254 || preg_match('/\A[^\s@]+@[^\s@]+\.[^\s@]+\z/', $actor) !== 1) {
            return $this->error(new BridgeError('missing_actor'));
        }

        $key = (string) $request->headers->get('X-Idempotency-Key');
        if ($key === '' || strlen($key) > 128) {
            return $this->error(BridgeError::validation('Dados inválidos: informe X-Idempotency-Key com 1 a 128 caracteres.'));
        }

        try {
            $cache = Cache::store(config('central-bridge.cache_store'));
            $path = (string) parse_url($request->getRequestUri(), PHP_URL_PATH);
            $fingerprint = Bridge::fingerprint($request->getMethod(), $path, (string) $request->getContent());
            $recordKey = Bridge::idempotencyCacheKey($key);

            if ($record = $cache->get($recordKey)) {
                return $this->replay($record, $fingerprint);
            }

            $lock = $cache->lock(Bridge::idempotencyLockKey($key), Bridge::LOCK_TTL_SECONDS);
            if (! $lock->get()) {
                if ($record = $cache->get($recordKey)) {
                    return $this->replay($record, $fingerprint);
                }

                return $this->error(new BridgeError('idempotency_conflict', BridgeError::IN_PROGRESS));
            }

            try {
                $response = $this->respond(fn () => $run($actor));
                if ($response->getStatusCode() < 500) {
                    $cache->put($recordKey, [
                        'fingerprint' => $fingerprint,
                        'status' => $response->getStatusCode(),
                        'body' => $response->getContent(),
                    ], Bridge::IDEMPOTENCY_TTL_SECONDS);
                }

                return $response;
            } finally {
                $lock->release();
            }
        } catch (Throwable $error) {
            // Cache indisponível ou sem trava: recusa a escrita em vez de arriscar executar duas vezes.
            app(ExceptionHandler::class)->report($error);

            return $this->error(new BridgeError('internal_error'));
        }
    }

    private function replay(array $record, string $fingerprint): JsonResponse
    {
        if (! hash_equals((string) ($record['fingerprint'] ?? ''), $fingerprint)) {
            return $this->error(new BridgeError('idempotency_conflict'));
        }

        return JsonResponse::fromJsonString($record['body'], $record['status'], ['X-Idempotency-Replayed' => 'true']);
    }
}
