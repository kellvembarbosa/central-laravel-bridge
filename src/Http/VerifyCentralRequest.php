<?php

namespace Central\Bridge\Http;

use Central\Bridge\Bridge;
use Central\Bridge\BridgeError;
use Central\Bridge\Signature;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

/**
 * Verificações do contrato (§2), nesta ordem: desligada (404) → IP (403) →
 * falta token/assinatura/timestamp (401) → relógio (401) → assinatura (401).
 */
class VerifyCentralRequest
{
    public function handle(Request $request, Closure $next): Response
    {
        $code = $this->verify($request);
        if ($code === null) {
            $response = $next($request);
        } else {
            $error = new BridgeError($code, $code === 'validation_failed' ? 'Dados inválidos: corpo maior que o permitido.' : null);
            $response = new JsonResponse($error->toBody(), $error->status, [], BridgeController::JSON_FLAGS);
        }

        $response->headers->set('Cache-Control', 'no-store');
        $requestId = (string) $request->headers->get('X-Central-Request-Id');
        if (preg_match('/\A[\w.:-]{1,128}\z/', $requestId) === 1) {
            $response->headers->set('X-Central-Request-Id', $requestId);
        }

        return $response;
    }

    private function verify(Request $request): ?string
    {
        if (config('central-bridge.enabled') !== true) {
            return 'not_found';
        }

        $allowed = self::ips(config('central-bridge.allowed_ips'));
        if ($allowed !== [] && ! in_array(self::normalizeIp((string) $request->ip()), $allowed, true)) {
            return 'ip_not_allowed';
        }

        $rawBody = (string) $request->getContent();
        if (strlen($rawBody) > Bridge::MAX_BODY_BYTES) {
            return 'validation_failed';
        }

        $verdict = Signature::verify(
            trim((string) config('central-bridge.token')),
            $request->getMethod(),
            $request->getRequestUri(),
            $rawBody,
            $request->headers->get('X-Central-Timestamp'),
            $request->headers->get('X-Central-Signature'),
            Carbon::now()->getTimestamp(),
        );

        return $verdict === 'valid' ? null : $verdict;
    }

    /** @return list<string> */
    private static function ips(mixed $value): array
    {
        $list = is_array($value) ? $value : explode(',', (string) $value);

        return array_values(array_filter(array_map(fn ($ip) => self::normalizeIp((string) $ip), $list)));
    }

    private static function normalizeIp(string $ip): string
    {
        $ip = strtolower(trim($ip));

        return str_starts_with($ip, '::ffff:') && str_contains($ip, '.') ? substr($ip, 7) : $ip;
    }
}
