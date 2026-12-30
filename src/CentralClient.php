<?php

namespace Central\Bridge;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Cliente da API da Central — faturação (§9), checkout (§10), links curtos (§11) e
 * e-mails (§12): produto → Central, assinado com o mesmo token e esquema da Bridge mais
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

    /**
     * POST /api/v1/short-links — link curto com destino por aparelho (§11).
     * Mesma chave + mesmo corpo devolve o mesmo link. Final já usado → `address_taken` (409).
     *
     * @param  array{target: string, androidTarget?: ?string, iosTarget?: ?string, address?: ?string, domain?: ?string, description?: ?string, password?: ?string, expiresAt?: \DateTimeInterface|string|null, productUserRef?: string|int|null}  $input
     */
    public function createShortLink(array $input, string $idempotencyKey): array
    {
        $body = $this->json('POST', '/api/v1/short-links', Wire::shortLink($input), $idempotencyKey);

        return $this->parsed(fn () => Wire::parseShortLink($body['data'] ?? null));
    }

    /**
     * GET /api/v1/short-links — 25 por página, do mais novo ao mais antigo. `clicks` pode ter até 15 minutos.
     *
     * @return array{links: list<array>, total: int, currentPage: int, lastPage: int}
     */
    public function listShortLinks(int $page = 1, string|int|null $productUserRef = null): array
    {
        $query = ['page' => $page] + ($productUserRef === null ? [] : ['product_user_ref' => (string) $productUserRef]);
        $body = $this->json('GET', '/api/v1/short-links?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986));
        $data = is_array($body['data'] ?? null) ? array_values($body['data']) : [];

        return $this->parsed(fn () => [
            'links' => array_map(Wire::parseShortLink(...), $data),
            'total' => (int) ($body['meta']['total'] ?? count($data)),
            'currentPage' => (int) ($body['meta']['currentPage'] ?? 1),
            'lastPage' => (int) ($body['meta']['lastPage'] ?? 1),
        ]);
    }

    /** GET /api/v1/short-links/{id} — com `statsAt` e os cliques por período (`periods`), lidos na hora. */
    public function getShortLink(string $id): array
    {
        $body = $this->json('GET', '/api/v1/short-links/'.rawurlencode($id));

        return $this->parsed(fn () => [
            ...Wire::parseShortLink($body['data'] ?? null),
            'statsAt' => $body['data']['stats_at'] ?? null,
            'periods' => $body['data']['periods'] ?? [],
        ]);
    }

    /**
     * PATCH /api/v1/short-links/{id} — só o que for enviado muda. `null` em `androidTarget`, `iosTarget`
     * ou `password` tira; os outros campos se trocam, não se apagam.
     *
     * @param  array{target?: string, androidTarget?: ?string, iosTarget?: ?string, address?: string, description?: string, password?: ?string, expiresAt?: \DateTimeInterface|string}  $changes
     */
    public function updateShortLink(string $id, array $changes): array
    {
        $body = $this->json('PATCH', '/api/v1/short-links/'.rawurlencode($id), Wire::shortLink($changes));

        return $this->parsed(fn () => Wire::parseShortLink($body['data'] ?? null));
    }

    /** DELETE /api/v1/short-links/{id} — o link para de funcionar na hora e os cliques se perdem. */
    public function deleteShortLink(string $id): void
    {
        $this->json('DELETE', '/api/v1/short-links/'.rawurlencode($id));
    }

    /**
     * POST /api/v1/emails — a Central envia o e-mail com o nome do produto (§12). `content` do anexo
     * são os bytes do PDF. Não saiu → `email_failed` (502): tente de novo com a mesma chave, que
     * nunca envia duas vezes o mesmo e-mail.
     *
     * @param  array{to: string, subject: string, html: string, text: string, replyTo?: ?string, attachments?: list<array{filename: string, content: string}>}  $input
     * @return array{id: string, to: string, subject: string, status: string, sentAt: ?string}
     */
    public function sendEmail(array $input, string $idempotencyKey): array
    {
        $body = $this->json('POST', '/api/v1/emails', Wire::email($input), $idempotencyKey);

        return $this->parsed(fn () => Wire::parseEmail($body['data'] ?? null));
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
