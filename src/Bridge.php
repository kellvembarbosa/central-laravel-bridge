<?php

namespace Central\Bridge;

use Central\Bridge\Http\BridgeController;
use Central\Bridge\Http\VerifyCentralRequest;
use Illuminate\Support\Facades\Route;

/**
 * Bridge da Central (contrato v1) para Laravel.
 */
final class Bridge
{
    /** Versão do pacote, devolvida pelo /health. */
    public const VERSION = '1.3.0';

    public const PREFIX = 'central-api/v1';

    public const PER_PAGE = 25;

    public const IDEMPOTENCY_TTL_SECONDS = 86400;

    public const LOCK_TTL_SECONDS = 300;

    public const MAX_BODY_BYTES = 1048576;

    /** capacidade => métodos que o handler precisa ter (§6) */
    public const CAPABILITIES = [
        'payment_owner' => ['paymentOwner'],
        'subscriptions' => ['subscriptions'],
        'users_search' => ['searchUsers'],
        'user_detail' => ['findUser'],
        'change_plan' => ['changePlan'],
        'password_reset' => ['sendPasswordReset'],
        'suspend' => ['suspend', 'unsuspend'],
        'metrics' => ['metrics'],
        'invoices' => ['invoiceRequest', 'receiveInvoice'],
        'payment_events' => ['paymentEvent'],
        'payment_notices' => ['paymentNotice'],
    ];

    /**
     * Registra as rotas do contrato (§7) em `central-api/v1`, só com o
     * middleware deste pacote: sem o grupo `web`, sem CSRF e sem sessão.
     * Chame em `routes/web.php` (em `routes/api.php` o prefixo `api/` entraria
     * no caminho e a Central não encontraria a Bridge).
     */
    public static function routes(): void
    {
        Route::prefix(self::PREFIX)
            ->middleware(VerifyCentralRequest::class)
            ->withoutMiddleware(['web'])
            ->group(function () {
                $c = BridgeController::class;
                Route::get('health', [$c, 'health']);
                Route::get('payments/{provider}/{paymentId}/owner', [$c, 'paymentOwner']);
                Route::get('payments/{provider}/{paymentId}/invoice-request', [$c, 'invoiceRequest']);
                Route::get('subscriptions', [$c, 'subscriptions']);
                Route::get('users', [$c, 'searchUsers']);
                Route::get('users/{ref}', [$c, 'findUser']);
                Route::get('metrics', [$c, 'metrics']);
                Route::post('users/{ref}/plan', [$c, 'changePlan']);
                Route::post('users/{ref}/password-reset', [$c, 'sendPasswordReset']);
                Route::post('users/{ref}/suspend', [$c, 'suspend']);
                Route::post('users/{ref}/unsuspend', [$c, 'unsuspend']);
                Route::post('invoices', [$c, 'receiveInvoice']);
                Route::post('payment-events', [$c, 'paymentEvent']);
                Route::post('payment-notices', [$c, 'paymentNotice']);
                // Qualquer outro caminho/método: 404 `not_found`, depois da assinatura.
                Route::any('{any?}', [$c, 'notFound'])->where('any', '.*');
            });
    }

    /** O objeto de handlers do produto (config `central-bridge.handlers`). */
    public static function handlers(): object
    {
        $class = config('central-bridge.handlers');

        return $class ? app($class) : new \stdClass;
    }

    public static function supports(object $handlers, string $method): bool
    {
        return method_exists($handlers, $method) && is_callable([$handlers, $method]);
    }

    /** @return list<string> capacidades anunciadas no /health */
    public static function capabilities(?object $handlers = null): array
    {
        $handlers ??= self::handlers();
        $list = [];
        foreach (self::CAPABILITIES as $capability => $methods) {
            foreach ($methods as $method) {
                if (! self::supports($handlers, $method)) {
                    continue 2;
                }
            }
            $list[] = $capability;
        }

        return $list;
    }

    /** sha256(METHOD \n path \n rawBody) (§3) */
    public static function fingerprint(string $method, string $path, string $rawBody): string
    {
        return hash('sha256', strtoupper($method)."\n".$path."\n".$rawBody);
    }

    public static function idempotencyCacheKey(string $key): string
    {
        return 'central-bridge:idempotency:'.hash('sha256', $key);
    }

    public static function idempotencyLockKey(string $key): string
    {
        return 'central-bridge:lock:'.hash('sha256', $key);
    }
}
