# central/bridge-laravel

A Bridge da Central (contrato v1) para Laravel 11, 12 e 13 (PHP ≥ 8.2).

A Bridge é a API de administração que o seu produto expõe para a Central: a
Central nunca grava no seu banco, ela pede e o produto decide. O pacote
cuida de assinatura HMAC, lista de IPs, ator, idempotência, conversão para o
fio (snake_case), sanitização das respostas e traz o `CentralClient`
(faturação e checkout, produto → Central).

Mesmo contrato e mesmos vetores de teste de `@central/bridge-adonis` e
`@central/bridge-web`. Contrato: `docs/central/bridge-contract.md` no
repositório da Central.

## Instalação

No `composer.json` do produto:

```json
{
  "repositories": [
    { "type": "vcs", "url": "https://github.com/kellvembarbosa/central-laravel-bridge" }
  ],
  "require": {
    "central/bridge-laravel": "^1.5"
  }
}
```

```bash
composer update central/bridge-laravel
php artisan vendor:publish --tag=central-bridge-config
```

O provider (`Central\Bridge\BridgeServiceProvider`) é descoberto sozinho.

(Fonte da verdade: `packages/central-laravel-bridge` no repositório da
Central; o repositório público acima é uma exportação dele.)

## Configuração

`.env`:

```dotenv
CENTRAL_BRIDGE_ENABLED=true
CENTRAL_BRIDGE_TOKEN=          # gerado na Central: tela do produto → "Gerar token"
CENTRAL_BRIDGE_PRODUCT=meu-produto
CENTRAL_BRIDGE_ALLOWED_IPS=    # IPs da Central separados por vírgula; vazio = qualquer IP
CENTRAL_URL=https://central.exemplo.com
```

| Variável                     | Significado                                                                  |
| ---------------------------- | ---------------------------------------------------------------------------- |
| `CENTRAL_BRIDGE_ENABLED`     | `true` liga as rotas. Desligada, toda rota responde 404 `not_found`.         |
| `CENTRAL_BRIDGE_TOKEN`       | Token do produto. Assina tudo, nos dois sentidos.                            |
| `CENTRAL_BRIDGE_PRODUCT`     | Slug do produto na Central. O `/health` devolve este valor.                  |
| `CENTRAL_BRIDGE_ALLOWED_IPS` | IPs autorizados. Vazio = qualquer IP.                                        |
| `CENTRAL_URL`                | URL base da Central (só para o `CentralClient`).                             |
| `CENTRAL_BRIDGE_CACHE_STORE` | Opcional: store do cache que guarda a idempotência (padrão: o store padrão). |

`config/central-bridge.php` — aponte para a sua classe de handlers:

```php
'handlers' => App\Central\BridgeHandlers::class,
```

Rotas — em `routes/web.php`:

```php
\Central\Bridge\Bridge::routes();
```

Isso registra todas as rotas do contrato em `/central-api/v1` só com o
middleware do pacote: sem o grupo `web`, sem CSRF e sem sessão (o pacote se
retira do grupo `web` mesmo sendo chamado em `routes/web.php`). Não chame em
`routes/api.php`: o prefixo `api/` entraria no caminho.

## Segurança

> **O token é segredo de servidor.** Nunca vai para o front-end, para o
> repositório nem para o log.

- **Ordem das verificações** (contrato §2): desligada 404 → IP 403 → falta
  token/assinatura/timestamp 401 `unauthorized` → relógio (300 s) 401
  `timestamp_skew` → HMAC 401 `signature_invalid`. Comparação em tempo
  constante (`hash_equals`).
- **Caminho exato**: o HMAC cobre o caminho + query crua como chegaram
  (`$request->getRequestUri()`) e o corpo bruto. Proxy ou rewrite não pode
  alterar o caminho.
- **Lista de IPs**: compara com `$request->ip()`. Atrás de proxy ou load
  balancer, **configure o TrustProxies** (`$middleware->trustProxies(at: [...])`
  em `bootstrap/app.php`) só com os IPs do seu proxy; sem isso `ip()` devolve
  o IP do proxy, e confiando em qualquer origem (`*`) o `X-Forwarded-For`
  pode ser forjado.
- **Idempotência das escritas** (contrato §3): guardada no Cache do Laravel
  por 24 h, com trava atômica (`Cache::lock`). Use um store compartilhado
  entre os servidores e com trava: `redis`, `database`, `memcached` ou
  `dynamodb` (`file` só em servidor único; `array` só em teste). Cache fora
  do ar → a escrita responde 500 em vez de arriscar executar duas vezes. Só
  respostas com status < 500 são guardadas.
- **Sanitizador**: toda resposta 200 perde as chaves cujo nome contenha
  `password, senha, hash, token, secret, segredo, document, documento, cpf,
cnpj, remember, recovery` (só `taker.document` em `invoice-request` fica).
- Exceção não tratada no handler → 500 `internal_error` sem detalhe; a
  exceção vai para o `report()` do Laravel (seu log/Sentry).

## Handlers

**Uma classe sua, sem interface.** Cada capacidade é um método público
opcional: o `/health` anuncia e a rota atende só o que existir; o resto
responde 501 `capability_unsupported`. A classe é resolvida pelo container
(pode injetar dependências no construtor).

Entram e saem **arrays associativos com chaves camelCase**; o pacote converte
de/para o snake_case do fio e valida a entrada (422 `validation_failed`).
Datas: string ISO-8601 ou `DateTimeInterface`/Carbon. `ref`/`userRef` podem
ser inteiros (viram texto no fio).

| Capacidade (`/health`) | Método(s)                                                                                                                       |
| ---------------------- | ------------------------------------------------------------------------------------------------------------------------------- |
| `payment_owner`        | `paymentOwner(string $provider, string $paymentId): array`                                                                      |
| `subscriptions`        | `subscriptions(?string $status, int $page, int $perPage): array`                                                                |
| `users_search`         | `searchUsers(string $query, int $page, int $perPage): array`                                                                    |
| `user_detail`          | `findUser(string $ref): ?array`                                                                                                 |
| `change_plan`          | `changePlan(string $ref, array $change, string $actor): void`                                                                   |
| `password_reset`       | `sendPasswordReset(string $ref, string $actor): void`                                                                           |
| `suspend`              | `suspend(string $ref, string $reason, string $actor): void` **e** `unsuspend(string $ref, string $reason, string $actor): void` |
| `metrics`              | `metrics(string $from, string $to): array`                                                                                      |
| `invoices`             | `invoiceRequest(string $provider, string $paymentId): array` **e** `receiveInvoice(array $delivery, string $actor): void`       |
| `payment_events`       | `paymentEvent(array $event, string $actor): void`                                                                               |
| `payment_notices`      | `paymentNotice(array $notice, string $actor): void` (Pix, recuperação e recibo; ver abaixo)                                     |

`$actor` é o e-mail de quem pediu na Central (`X-Central-Actor`). Usuário
inexistente: `throw BridgeError::notFound();` (ou `return null` no
`findUser`). Outros erros do contrato: `BridgeError::validation('...')` ou
`new BridgeError('codigo', 'mensagem')`.

```php
<?php

namespace App\Central;

use App\Models\User;
use Central\Bridge\BridgeError;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;

class BridgeHandlers
{
    /** A cobrança do gateway é deste produto? De quem? */
    public function paymentOwner(string $provider, string $paymentId): array
    {
        $order = DB::table('orders')->where(['provider' => $provider, 'provider_payment_id' => $paymentId])->first();

        return [
            'owned' => $order !== null,
            'userRef' => $order?->user_id,
            'kind' => $order ? 'order' : null,          // 'subscription' | 'order' | null
            'localStatus' => $order?->status,
        ];
    }

    /** $status: trialing|active|past_due|canceled|expired|paused ou null (todas). */
    public function subscriptions(?string $status, int $page, int $perPage): array
    {
        $rows = DB::table('subscriptions')
            ->when($status, fn ($q) => $q->where('status', $status))
            ->orderBy('id')->forPage($page, $perPage + 1)->get();

        return [
            'data' => $rows->take($perPage)->map(fn ($s) => $this->subscription($s))->all(),
            'hasMore' => $rows->count() > $perPage,
        ];
    }

    public function searchUsers(string $query, int $page, int $perPage): array
    {
        $users = User::query()
            ->when($query !== '', fn ($q) => $q->where('email', 'like', "%{$query}%")->orWhere('name', 'like', "%{$query}%"))
            ->orderBy('id')->forPage($page, $perPage + 1)->get();

        return [
            'data' => $users->take($perPage)->map(fn (User $u) => $this->summary($u))->all(),
            'hasMore' => $users->count() > $perPage,
        ];
    }

    public function findUser(string $ref): ?array
    {
        $user = User::find($ref);
        if (! $user) {
            return null; // → 404 not_found
        }

        return $this->summary($user) + [
            'limits' => ['projects' => 10],              // chave => int|string|null
            'usage' => ['projects' => $user->projects()->count()],
            'subscriptions' => DB::table('subscriptions')->where('user_id', $user->id)->get()
                ->map(fn ($s) => $this->subscription($s))->all(),
            'recentEvents' => [
                ['type' => 'login', 'at' => $user->last_seen_at, 'description' => null],
            ],
        ];
    }

    /** $change = ['plan' => string, 'until' => 'YYYY-MM-DD'|null, 'reason' => string] */
    public function changePlan(string $ref, array $change, string $actor): void
    {
        $this->user($ref)->update(['plan' => $change['plan'], 'access_until' => $change['until']]);
    }

    public function sendPasswordReset(string $ref, string $actor): void
    {
        Password::sendResetLink(['email' => $this->user($ref)->email]);
    }

    public function suspend(string $ref, string $reason, string $actor): void
    {
        $this->user($ref)->update(['suspended_at' => now(), 'suspended_reason' => $reason]);
    }

    public function unsuspend(string $ref, string $reason, string $actor): void
    {
        $this->user($ref)->update(['suspended_at' => null, 'suspended_reason' => null]);
    }

    /** $from/$to: YYYY-MM-DD. Um item por dia; métricas = chave => inteiro. */
    public function metrics(string $from, string $to): array
    {
        return User::query()
            ->selectRaw('date(created_at) as day, count(*) as total')
            ->whereBetween('created_at', ["{$from} 00:00:00", "{$to} 23:59:59"])
            ->groupBy('day')->orderBy('day')->get()
            ->map(fn ($row) => ['date' => $row->day, 'metrics' => ['signups' => (int) $row->total]])
            ->all();
    }

    /** O comprador pediu nota para este pagamento? */
    public function invoiceRequest(string $provider, string $paymentId): array
    {
        $request = DB::table('invoice_requests')->where(['provider' => $provider, 'payment_id' => $paymentId])->first();

        return [
            'requested' => $request !== null,
            'requestRef' => $request?->id,
            'email' => $request?->email,
            'serviceDescription' => $request?->description,
            'taker' => $request ? ['document' => $request->document, 'name' => $request->name] : null,
        ];
    }

    /**
     * Nota emitida/cancelada pela Central. Idempotente por $delivery['invoiceId'].
     * Chaves: invoiceId, requestRef, provider, paymentId, status ('issued'|'canceled'),
     * number, accessKey, issuedAt, pdfUrl, xmlUrl, message e, quando vier, viewUrl.
     */
    public function receiveInvoice(array $delivery, string $actor): void
    {
        DB::table('invoices')->updateOrInsert(
            ['central_invoice_id' => $delivery['invoiceId']],
            ['status' => $delivery['status'], 'number' => $delivery['number'], 'pdf_url' => $delivery['pdfUrl']],
        );
    }

    /**
     * Aviso de pagamento do checkout da Central. Idempotente por $event['id']
     * (o mesmo aviso pode chegar mais de uma vez). Lançar exceção faz a
     * Central tentar de novo mais tarde.
     */
    public function paymentEvent(array $event, string $actor): void
    {
        $payment = $event['payment'];

        DB::transaction(function () use ($event, $payment) {
            // Já processado? insertOrIgnore numa chave única devolve 0.
            if (DB::table('central_events')->insertOrIgnore(['id' => $event['id'], 'created_at' => now()]) === 0) {
                return;
            }

            // Sempre pelo productUserRef: o payment.id pode ser novo para o produto (migração).
            $user = User::find($payment['productUserRef']) ?? throw BridgeError::notFound();

            match ($event['type']) {
                // Acesso ao plano até accessUntil (null = vitalício). A Central
                // calcula a data: grave como veio, sem somar dias nem meses.
                'payment.paid', 'subscription.renewed' => $user->update([
                    'plan' => $payment['plan']['slug'],
                    'access_until' => $payment['accessUntil'],
                    'central_payment_id' => $payment['id'],
                ]),
                // Estorno total ou chargeback: revoga.
                'payment.refunded' => $user->update(['plan' => null, 'access_until' => now()]),
                // subscription.ended: o gateway não cobra mais, mas o acesso vale até
                // accessUntil — não revogue. payment.expired: cobrança venceu sem pagar.
                'subscription.ended', 'payment.expired' => null,
            };
        });
    }

    private function user(string $ref): User
    {
        return User::find($ref) ?? throw BridgeError::notFound();
    }

    private function summary(User $user): array
    {
        return [
            'ref' => $user->id,
            'email' => $user->email,
            'name' => $user->name,
            'plan' => $user->plan,
            'suspended' => $user->suspended_at !== null,
            'createdAt' => $user->created_at,
            'lastSeenAt' => $user->last_seen_at,
        ];
    }

    private function subscription(object $s): array
    {
        return [
            'ref' => $s->id,
            'userRef' => $s->user_id,
            'provider' => $s->provider,
            'providerSubscriptionId' => $s->provider_subscription_id,
            'status' => $s->status,
            'plan' => $s->plan,                          // slug do plano na Central
            'amountCents' => $s->amount_cents,
            'currency' => 'BRL',
            'interval' => $s->interval,
            'currentPeriodEnd' => $s->current_period_end,
        ];
    }
}
```

### O que o `paymentEvent` recebe

```php
[
    'id' => 'evt_…',
    'type' => 'payment.paid',   // payment.paid | payment.refunded | payment.expired | subscription.renewed | subscription.ended
    'occurredAt' => '2026-11-17T12:01:05.000+00:00',
    'payment' => [
        'id' => '7f6d3c1e-…', 'status' => 'paid',   // pending | paid | expired | refunded | failed
        'plan' => ['slug' => '30-dias', 'name' => '30 dias', 'interval' => 'day', 'intervalCount' => 30, 'recurring' => false],
        'amountCents' => 1090, 'refundedCents' => 0, 'currency' => 'BRL', 'method' => 'pix',
        'productUserRef' => '42',
        'customer' => ['name' => 'Ana Souza', 'email' => 'ana@cliente.test'],
        'pix' => null,            // ['copyPaste', 'qrCodeImageUrl', 'expiresAt'] só enquanto pendente
        'checkoutUrl' => null,    // só enquanto pendente
        'tracking' => ['utm_source' => 'google'],
        'accessUntil' => '2026-12-17T12:01:00.000+00:00',   // null = vitalício (ou ainda não pago)
        'createdAt' => '…', 'paidAt' => '…', 'refundedAt' => null, 'expiresAt' => '…',
    ],
    'subscription' => ['status' => 'active', 'currentPeriodEnd' => '2026-12-17T12:01:00.000+00:00'],   // null em plano vitalício
]
```

Regra:

- `payment.paid` e `subscription.renewed`: grave o acesso ao plano
  `payment.plan.slug` até `payment.accessUntil`, localizando o usuário por
  `payment.productUserRef`. **Nunca faça conta de data**: a Central calcula.
- `payment.refunded`: revogue.
- `subscription.ended`: **não revogue** — o acesso vale até `accessUntil`.
- Plano avulso não tem aviso de vencimento: o produto encerra pelo relógio
  (`now() >= access_until`).

### Pix, recuperação e recibo (`paymentNotice`, desde 1.1.0)

Quando o produto escolhe o canal **Bridge** em Produto → Checkout → "Pix,
recuperação e recibo" (no canal **e-mail** a própria Central envia), a
Central chama `POST payment-notices` com a mensagem **já montada** pelos
modelos dela (curingas `{{first_name}}`, `{{pix_code}}`, `{{payment_url}}`…):

```php
public function paymentNotice(array $notice, string $actor): void
{
    // $notice['type']: payment.created (step 0) | payment.reminder (step 1..n) | payment.confirmed
    Mail::raw($notice['message']['text'], fn ($m) => $m
        ->to($notice['payment']['customer']['email'])
        ->subject($notice['message']['subject']));
    // opcional: $notice['payment']['pix']['qrCodeImageUrl'] / $notice['payment']['checkoutUrl']
}
```

Não mexa no acesso aqui (isso é `paymentEvent`). Idempotente por
`$notice['id']`; exceção faz a Central tentar de novo algumas vezes.

## Cliente da Central (produto → Central)

```php
use Central\Bridge\CentralApiError;
use Central\Bridge\CentralClient;

$central = app(CentralClient::class);   // montado com CENTRAL_URL, token e produto

// Checkout (contrato §10): a Central é dona dos planos, preços e gateways.
$plans = $central->listPlans();
// [['slug', 'name', 'description', 'interval', 'intervalCount', 'recurring',
//   'amountCents', 'originalAmountCents', 'currency', 'badge', 'features', 'sortOrder', 'group' => ['slug', 'name'] ou null]]

$payment = $central->createPayment([
    'plan' => '30-dias',
    // 'document' opcional; 'phone' + 'ip' opcionais (desde 1.2.0): a Appmax só mostra
    // o Pix inline com os dois, senão devolve checkoutUrl (página hospedada).
    'customer' => ['name' => $user->name, 'email' => $user->email, 'phone' => $user->phone, 'ip' => request()->ip()],
    'productUserRef' => $user->id,
    'method' => 'pix',                       // 'pix' | 'card' | 'boleto' | null (padrão do gateway)
    'tracking' => ['utm_source' => 'google'],
], "checkout:{$user->id}:{$attemptId}");     // chave de idempotência: uma nova por tentativa
// $payment['pix']['copyPaste'], $payment['pix']['qrCodeImageUrl'], $payment['checkoutUrl']

$payment = $central->getPayment($payment['id']);   // status: pending|paid|expired|refunded|failed

// Links curtos (contrato §11, desde 1.3.0): sempre do servidor, nunca do app.
$link = $central->createShortLink([
    'target' => 'https://seusite.com/app',
    'androidTarget' => 'https://play.google.com/store/apps/details?id=com.seu.app',   // opcional
    'iosTarget' => 'https://apps.apple.com/br/app/seu-app/id123456789',               // opcional
    'address' => 'convite-da-ana',           // opcional: o final do link
    'productUserRef' => $user->id,           // opcional: filtra a lista
    // 'domain', 'description', 'password', 'expiresAt' (DateTime ou ISO)
], "convite:{$user->id}");
// $link['link'], $link['id'], $link['clicks']; final em uso → CentralApiError 'address_taken'
$central->listShortLinks(page: 1, productUserRef: $user->id);   // ['links', 'total', 'currentPage', 'lastPage']
$central->getShortLink($link['id'])['periods']['week'];         // cliques, navegadores, sistemas, países, origens
$central->updateShortLink($link['id'], ['iosTarget' => null]);  // null tira; ausente fica como está
$central->deleteShortLink($link['id']);

// E-mails (contrato §12, desde 1.4.0): a Central envia com o nome do produto. Use numa fila.
$central->sendEmail([
    'to' => $user->email,
    'subject' => 'Seu relatório está pronto',
    'html' => $html,
    'text' => $text,
    'replyTo' => 'ola@seusite.com',                                          // opcional
    'attachments' => [['filename' => 'relatorio.pdf', 'content' => $pdf]],   // opcional: bytes; até 3 PDFs, 10 MB
], "relatorio:{$order->id}");
// não saiu → CentralApiError 'email_failed': tente de novo com a mesma chave

// Faturação (contrato §9)
$invoice = $central->issueInvoice([
    'taker' => ['document' => $cnpj, 'name' => $name],   // 'email' opcional
    'amountCents' => 1990,
    'description' => 'Plano Pro',
    // 'serviceCode' => '…', 'reference' => '…'
], "invoice:{$paymentId}");
$central->listInvoices(page: 1);
$central->getInvoice($id);
$pdf = $central->invoicePdf($id);    // bytes do DANFSe
$xml = $central->invoiceXml($id);
$central->cancelInvoice($id, 'Emitida em duplicidade.', "cancel:{$id}");   // motivo com 15–255 caracteres

try {
    $central->getPayment($id);
} catch (CentralApiError $e) {
    $e->errorCode;     // 'validation_failed', 'plan_unavailable', 'gateway_error', 'network_error'…
    $e->status;        // HTTP; 0 = falha de rede/configuração
    $e->getMessage();  // pt-BR
    $e->fields;        // [['field' => …, 'message' => …]] em 422
}
```

Os retornos são arrays com chaves camelCase. Planos e pagamentos são
validados contra o contrato; as respostas de nota vêm como a Central mandou
(`['data' => …]`), só com as chaves convertidas.

## Testes

No seu produto, assine como a Central assina:

```php
use Central\Bridge\Signature;

$uri = '/central-api/v1/health';
$timestamp = (string) now()->getTimestamp();

$this->get($uri, [
    'X-Central-Timestamp' => $timestamp,
    'X-Central-Signature' => Signature::sign(config('central-bridge.token'), 'GET', $uri, $timestamp, ''),
])->assertOk()->assertJsonPath('product', config('central-bridge.product'));
```

Para o cliente, `Http::fake()` funciona normalmente.

Do pacote:

```bash
composer install
composer test   # vetores (assinatura, sanitizador, payment_event), ordem das verificações,
                # rotas, 501, idempotência, 500, cliente
```

Os vetores vêm de `../bridge-test-vectors` (monorepo da Central) ou de
`test-vectors/` (repositório público).

MIT
