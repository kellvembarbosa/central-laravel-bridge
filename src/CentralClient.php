<?php

namespace Central\Bridge;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Cliente da API da Central — faturação (§9) e checkout (§10): produto →
 * Central, assinado com o mesmo token e esquema da Bridge mais
 * `X-Central-Product`. Resolva pelo container: `app(CentralClient::class)`.
 */
class CentralClient
{
    private string $baseUrl;

    public function __construct(
        string $baseUrl,
        private string $token,
        private string $product,
        private int $timeout = 30,
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    /**
     * POST /api/v1/invoices — emite a NFS-e.
     *
     * @param  array{taker: array{document: string, name: string, email?: ?string}, amountCents: int, description: string, serviceCode?: ?string, reference?: ?string}  $input
     */
    public function issueInvoice(array $input, string $idempotencyKey): array
    {
        return Wire::camelKeys($this->json('POST', '/api/v1/invoices', Wire::issueInvoice($input), $idempotencyKey));
    }

    /** GET /api/v1/invoices?page= */
    public function listInvoices(int $page = 1): array
    {
        return Wire::camelKeys($this->json('GET', '/api/v1/invoices?page='.$page));
    }

    /** GET /api/v1/invoices/{id} */
    public function getInvoice(string|int $id): array
    {
        return Wire::camelKeys($this->json('GET', '/api/v1/invoices/'.rawurlencode((string) $id)));
    }

    /** GET /api/v1/invoices/{id}/pdf → bytes do DANFSe */
    public function invoicePdf(string|int $id): string
    {
        return $this->request('GET', '/api/v1/invoices/'.rawurlencode((string) $id).'/pdf', '*/*')->body();
    }

    /** GET /api/v1/invoices/{id}/xml → XML autorizado */
    public function invoiceXml(string|int $id): string
    {
        return $this->request('GET', '/api/v1/invoices/'.rawurlencode((string) $id).'/xml', '*/*')->body();
    }

    /** POST /api/v1/invoices/{id}/cancel — motivo com 15 a 255 caracteres. */
    public function cancelInvoice(string|int $id, string $reason, string $idempotencyKey): array
    {
        return Wire::camelKeys($this->json(
            'POST', '/api/v1/invoices/'.rawurlencode((string) $id).'/cancel', ['reason' => $reason], $idempotencyKey,
        ));
    }

    /**
     * GET /api/v1/plans — planos à venda, na ordem de exibição (§10).
     *
     * @return list<array>
     */
    public function listPlans(): array
    {
        $body = $this->json('GET', '/api/v1/plans');
        $data = is_array($body['data'] ?? null) ? array_values($body['data']) : [];

        return $this->parsed(fn () => array_map(Wire::parsePlan(...), $data));
    }

    /**
     * POST /api/v1/payments — a Central cria a cobrança com as chaves dela.
     * Mesma chave + mesmo corpo devolve a mesma cobrança; use outra chave
     * para uma nova tentativa.
     *
     * @param  array{plan: string, customer: array{name: string, email: string, document?: ?string}, productUserRef: string|int, method?: ?string, tracking?: ?array<string, string>}  $input
     */
    public function createPayment(array $input, string $idempotencyKey): array
    {
        $body = $this->json('POST', '/api/v1/payments', Wire::createPayment($input), $idempotencyKey);

        return $this->parsed(fn () => Wire::parsePaymentRecord($body['data'] ?? null));
    }

    /** GET /api/v1/payments/{id} — status atual (pendente é reconsultado no gateway). */
    public function getPayment(string $id): array
    {
        $body = $this->json('GET', '/api/v1/payments/'.rawurlencode($id));

        return $this->parsed(fn () => Wire::parsePaymentRecord($body['data'] ?? null));
    }

    /* ---------------------------------------------------------------- */

    private function parsed(\Closure $parse): array
    {
        try {
            return $parse();
        } catch (BridgeError $error) {
            throw new CentralApiError('invalid_response', 'A Central respondeu fora do contrato: '.$error->getMessage());
        }
    }

    private function json(string $method, string $path, ?array $body = null, ?string $idempotencyKey = null): array
    {
        $response = $this->request($method, $path, 'application/json', $body, $idempotencyKey);
        if ($response->body() === '') {
            return [];
        }
        $decoded = json_decode($response->body(), true);
        if (! is_array($decoded)) {
            throw new CentralApiError('invalid_response', 'A Central respondeu com um JSON inválido.', $response->status());
        }

        return $decoded;
    }

    private function request(string $method, string $path, string $accept, ?array $body = null, ?string $idempotencyKey = null): Response
    {
        if ($this->baseUrl === '') {
            throw new CentralApiError('invalid_config', 'Informe a URL da Central (CENTRAL_URL).');
        }
        if ($this->token === '' || $this->product === '') {
            throw new CentralApiError('invalid_config', 'Informe o token e o produto da Central (CENTRAL_BRIDGE_TOKEN / CENTRAL_BRIDGE_PRODUCT).');
        }

        $url = $this->baseUrl.$path;
        $parts = parse_url($url);
        $pathWithQuery = ($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : '');
        $rawBody = $body === null ? '' : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $timestamp = (string) Carbon::now()->getTimestamp();

        $headers = [
            'Accept' => $accept,
            'X-Central-Product' => $this->product,
            'X-Central-Timestamp' => $timestamp,
            'X-Central-Signature' => Signature::sign($this->token, $method, $pathWithQuery, $timestamp, $rawBody),
            'X-Central-Request-Id' => (string) Str::uuid(),
        ];
        if ($method === 'POST') {
            $key = (string) $idempotencyKey;
            if ($key === '' || strlen($key) > 128) {
                throw new CentralApiError('validation_failed', 'Informe uma chave de idempotência com 1 a 128 caracteres.');
            }
            $headers['X-Idempotency-Key'] = $key;
        }

        $pending = Http::withHeaders($headers)->timeout($this->timeout);
        if ($rawBody !== '') {
            $pending = $pending->withBody($rawBody, 'application/json');
        }

        try {
            $response = $pending->send($method, $url);
        } catch (ConnectionException $error) {
            throw new CentralApiError('network_error', 'Não foi possível falar com a Central: '.$error->getMessage());
        }

        if (! $response->successful()) {
            throw $this->toError($response);
        }

        return $response;
    }

    private function toError(Response $response): CentralApiError
    {
        $status = $response->status();
        $error = json_decode($response->body(), true)['error'] ?? null;
        $error = is_array($error) ? $error : [];

        return new CentralApiError(
            is_string($error['code'] ?? null) ? $error['code'] : ($status >= 500 ? 'internal_error' : 'http_error'),
            is_string($error['message'] ?? null) ? $error['message'] : "A Central respondeu com HTTP {$status}.",
            $status,
            is_array($error['fields'] ?? null) ? $error['fields'] : [],
        );
    }
}
