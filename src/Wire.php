<?php

namespace Central\Bridge;

use DateTimeInterface;
use stdClass;

/**
 * Conversão explícita entre os arrays camelCase dos handlers e o snake_case
 * do fio (§7 e §10). Dicionários livres (limits, usage, metrics, tracking)
 * mantêm as chaves como estão.
 */
final class Wire
{
    public const SUBSCRIPTION_STATUSES = ['trialing', 'active', 'past_due', 'canceled', 'expired', 'paused'];

    public const PAYMENT_EVENT_TYPES = [
        'payment.paid', 'payment.refunded', 'payment.expired', 'subscription.renewed', 'subscription.ended',
    ];

    /** Mensagens ao comprador (§10.7, `POST payment-notices`). */
    public const PAYMENT_NOTICE_TYPES = ['payment.created', 'payment.reminder', 'payment.confirmed'];

    private const INTERVALS = ['day', 'week', 'month', 'year', 'lifetime'];

    private const PAYMENT_STATUSES = ['pending', 'paid', 'expired', 'refunded', 'failed'];

    /* ---------------------------------------------------------------- */
    /* Saída (camelCase → snake_case)                                    */
    /* ---------------------------------------------------------------- */

    /** String ISO-8601 como veio, ou DateTime/Carbon formatado. */
    public static function iso(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d\TH:i:s.vP');
        }

        return is_string($value) ? $value : null;
    }

    public static function paymentOwner(array $owner): array
    {
        return [
            'owned' => (bool) ($owner['owned'] ?? false),
            'user_ref' => self::ref($owner['userRef'] ?? null),
            'kind' => $owner['kind'] ?? null,
            'local_status' => $owner['localStatus'] ?? null,
        ];
    }

    public static function invoiceRequest(array $request): array
    {
        $taker = $request['taker'] ?? null;

        return [
            'requested' => (bool) ($request['requested'] ?? false),
            'request_ref' => self::ref($request['requestRef'] ?? null),
            'email' => $request['email'] ?? null,
            'service_description' => $request['serviceDescription'] ?? null,
            'taker' => $taker ? ['document' => $taker['document'], 'name' => $taker['name']] : null,
        ];
    }

    public static function subscription(array $record): array
    {
        return [
            'ref' => self::ref($record['ref']),
            'user_ref' => self::ref($record['userRef']),
            'provider' => $record['provider'],
            'provider_subscription_id' => self::ref($record['providerSubscriptionId'] ?? null),
            'status' => $record['status'],
            'plan' => $record['plan'] ?? null,
            'amount_cents' => $record['amountCents'] ?? null,
            'currency' => $record['currency'] ?? null,
            'interval' => $record['interval'] ?? null,
            'current_period_end' => self::iso($record['currentPeriodEnd'] ?? null),
        ];
    }

    public static function userSummary(array $user): array
    {
        return [
            'ref' => self::ref($user['ref']),
            'email' => $user['email'],
            'name' => $user['name'] ?? null,
            'plan' => $user['plan'] ?? null,
            'suspended' => (bool) ($user['suspended'] ?? false),
            'created_at' => self::iso($user['createdAt'] ?? null),
            'last_seen_at' => self::iso($user['lastSeenAt'] ?? null),
        ];
    }

    public static function userDetail(array $user): array
    {
        return self::userSummary($user) + [
            'limits' => self::dict($user['limits'] ?? []),
            'usage' => self::dict($user['usage'] ?? []),
            'subscriptions' => array_map(self::subscription(...), array_values($user['subscriptions'] ?? [])),
            'recent_events' => array_map(fn (array $event) => [
                'type' => $event['type'],
                'at' => self::iso($event['at'] ?? null),
                'description' => $event['description'] ?? null,
            ], array_values($user['recentEvents'] ?? [])),
        ];
    }

    /** @param  callable(array): array  $map */
    public static function page(array $result, int $page, int $perPage, callable $map): array
    {
        return [
            'data' => array_map($map, array_values($result['data'] ?? [])),
            'page' => $page,
            'per_page' => $perPage,
            'has_more' => (bool) ($result['hasMore'] ?? false),
        ];
    }

    public static function metrics(array $days): array
    {
        return ['data' => array_map(fn (array $day) => [
            'date' => $day['date'],
            'metrics' => self::dict($day['metrics'] ?? []),
        ], array_values($days))];
    }

    public static function createPayment(array $input): array
    {
        $customer = ['name' => $input['customer']['name'], 'email' => $input['customer']['email']];
        if (! empty($input['customer']['document'])) {
            $customer['document'] = $input['customer']['document'];
        }
        // Optional; a gateway that needs them (Appmax) charges Pix inline only with both.
        foreach (['phone', 'ip'] as $key) {
            if (! empty($input['customer'][$key])) {
                $customer[$key] = (string) $input['customer'][$key];
            }
        }

        $wire = ['plan' => $input['plan'], 'customer' => $customer, 'product_user_ref' => (string) $input['productUserRef']];
        if (array_key_exists('method', $input)) {
            $wire['method'] = $input['method'];
        }
        if (! empty($input['tracking'])) {
            $wire['tracking'] = $input['tracking'];
        }

        return $wire;
    }

    /** Link curto (§11): chave ausente fica como está; `null` vai no fio e tira o valor. */
    public static function shortLink(array $input): array
    {
        $wire = [];
        foreach (['target' => 'target', 'androidTarget' => 'android_target', 'iosTarget' => 'ios_target', 'address' => 'address',
            'domain' => 'domain', 'description' => 'description', 'password' => 'password', 'expiresAt' => 'expires_at',
            'productUserRef' => 'product_user_ref'] as $key => $name) {
            if (array_key_exists($key, $input)) {
                $value = $input[$key];
                $wire[$name] = $value instanceof \DateTimeInterface ? $value->format(DATE_ATOM) : ($value === null ? null : (string) $value);
            }
        }

        return $wire;
    }

    /** E-mail (§12): o conteúdo de cada anexo entra em bytes e vai em base64. */
    public static function email(array $input): array
    {
        $wire = ['to' => $input['to'], 'subject' => $input['subject'], 'html' => $input['html'], 'text' => $input['text']];
        if (isset($input['replyTo'])) {
            $wire['reply_to'] = $input['replyTo'];
        }
        if ($input['attachments'] ?? []) {
            $wire['attachments'] = array_map(fn (array $file) => [
                'filename' => $file['filename'],
                'content' => base64_encode($file['content']),
            ], array_values($input['attachments']));
        }

        return $wire;
    }

    public static function issueInvoice(array $input): array
    {
        $taker = ['document' => $input['taker']['document'], 'name' => $input['taker']['name']];
        if (array_key_exists('email', $input['taker'])) {
            $taker['email'] = $input['taker']['email'];
        }

        $wire = ['taker' => $taker, 'amount_cents' => $input['amountCents'], 'description' => $input['description']];
        if (array_key_exists('serviceCode', $input)) {
            $wire['service_code'] = $input['serviceCode'];
        }
        if (array_key_exists('reference', $input)) {
            $wire['reference'] = $input['reference'];
        }

        return $wire;
    }

    /** Chaves snake_case → camelCase, recursivo (respostas de nota da Central). */
    public static function camelKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        $out = [];
        foreach ($value as $key => $child) {
            if (is_string($key)) {
                $key = preg_replace_callback('/_([a-z0-9])/', fn ($m) => strtoupper($m[1]), $key);
            }
            $out[$key] = self::camelKeys($child);
        }

        return $out;
    }

    /* ---------------------------------------------------------------- */
    /* Entrada (corpo snake_case → camelCase), validação estrita         */
    /* ---------------------------------------------------------------- */

    public static function isValidDate(mixed $value): bool
    {
        if (! is_string($value) || preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $m) !== 1) {
            return false;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /** @return array<string, mixed> */
    public static function jsonObject(string $rawBody): array
    {
        if ($rawBody === '') {
            return [];
        }
        $parsed = json_decode($rawBody);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw BridgeError::validation('Dados inválidos: o corpo não é um JSON válido.');
        }
        if (! $parsed instanceof stdClass) {
            throw BridgeError::validation('Dados inválidos: o corpo deve ser um objeto JSON.');
        }

        return json_decode($rawBody, true);
    }

    /** @return array{plan: string, until: ?string, reason: string} */
    public static function parsePlanChange(string $rawBody): array
    {
        $body = self::jsonObject($rawBody);
        $plan = self::requiredString($body, 'plan', 64);
        $reason = self::requiredString($body, 'reason', 500);
        $until = $body['until'] ?? null;
        if ($until !== null && ! self::isValidDate($until)) {
            throw BridgeError::validation('Dados inválidos: o campo "until" deve ser uma data YYYY-MM-DD ou null.');
        }

        return ['plan' => $plan, 'until' => $until, 'reason' => $reason];
    }

    public static function parseReason(string $rawBody): string
    {
        return self::requiredString(self::jsonObject($rawBody), 'reason', 500);
    }

    public static function parseInvoiceDelivery(string $rawBody): array
    {
        $body = self::jsonObject($rawBody);
        $status = $body['status'] ?? null;
        if ($status !== 'issued' && $status !== 'canceled') {
            throw BridgeError::validation('Dados inválidos: o campo "status" deve ser "issued" ou "canceled".');
        }

        $delivery = [
            'invoiceId' => self::requiredId($body, 'invoice_id'),
            'requestRef' => self::nullableString($body, 'request_ref'),
            'provider' => self::requiredString($body, 'provider', 191),
            'paymentId' => self::requiredId($body, 'payment_id'),
            'status' => $status,
            'number' => self::nullableString($body, 'number'),
            'accessKey' => self::nullableString($body, 'access_key'),
            'issuedAt' => self::nullableString($body, 'issued_at'),
            'pdfUrl' => self::nullableString($body, 'pdf_url'),
            'xmlUrl' => self::nullableString($body, 'xml_url'),
            'message' => self::nullableString($body, 'message'),
        ];
        if (array_key_exists('view_url', $body)) {
            $delivery['viewUrl'] = self::nullableString($body, 'view_url');
        }

        return $delivery;
    }

    public static function parsePlan(mixed $wire): array
    {
        $o = self::obj($wire, 'plan');
        $features = [];
        foreach (is_array($o['features'] ?? null) ? array_values($o['features']) : [] as $i => $feature) {
            $features[] = is_string($feature) ? $feature : self::invalid("plan.features.{$i}");
        }

        return [
            'slug' => self::str($o, 'slug', 'plan.'),
            'name' => self::str($o, 'name', 'plan.'),
            'description' => self::strOrNull($o, 'description', 'plan.'),
            'interval' => self::interval($o, 'plan.'),
            'intervalCount' => self::int($o, 'interval_count', 'plan.'),
            'recurring' => self::bool($o, 'recurring', 'plan.'),
            'amountCents' => self::int($o, 'amount_cents', 'plan.'),
            'originalAmountCents' => self::intOrNull($o, 'original_amount_cents', 'plan.'),
            'currency' => self::str($o, 'currency', 'plan.'),
            'badge' => self::strOrNull($o, 'badge', 'plan.'),
            'features' => $features,
            'sortOrder' => self::intOrNull($o, 'sort_order', 'plan.') ?? 0,
            'group' => isset($o['group']) ? self::planGroup($o['group']) : null,
        ];
    }

    private static function planGroup(mixed $wire): array
    {
        $o = self::obj($wire, 'plan.group');

        return ['slug' => self::str($o, 'slug', 'plan.group.'), 'name' => self::str($o, 'name', 'plan.group.')];
    }

    public static function parseShortLink(mixed $wire): array
    {
        $o = self::obj($wire, 'short_link');
        $p = 'short_link.';

        return [
            'id' => self::str($o, 'id', $p),
            'link' => self::str($o, 'link', $p),
            'address' => self::str($o, 'address', $p),
            'domain' => self::strOrNull($o, 'domain', $p),
            'target' => self::str($o, 'target', $p),
            'androidTarget' => self::strOrNull($o, 'android_target', $p),
            'iosTarget' => self::strOrNull($o, 'ios_target', $p),
            'description' => self::strOrNull($o, 'description', $p),
            'clicks' => self::int($o, 'clicks', $p),
            'hasPassword' => self::bool($o, 'has_password', $p),
            'blocked' => self::bool($o, 'blocked', $p),
            'expiresAt' => self::strOrNull($o, 'expires_at', $p),
            'productUserRef' => self::strOrNull($o, 'product_user_ref', $p),
            'createdAt' => self::str($o, 'created_at', $p),
        ];
    }

    public static function parseEmail(mixed $wire): array
    {
        $o = self::obj($wire, 'email');
        $p = 'email.';

        return [
            'id' => self::str($o, 'id', $p),
            'to' => self::str($o, 'to', $p),
            'subject' => self::str($o, 'subject', $p),
            'status' => self::str($o, 'status', $p),
            'sentAt' => self::strOrNull($o, 'sent_at', $p),
        ];
    }

    public static function parsePaymentRecord(mixed $wire): array
    {
        $o = self::obj($wire, 'payment');
        $p = 'payment.';
        $status = self::str($o, 'status', $p);
        if (! in_array($status, self::PAYMENT_STATUSES, true)) {
            self::invalid($p.'status');
        }
        $plan = self::obj($o['plan'] ?? null, $p.'plan');
        $customer = self::obj($o['customer'] ?? null, $p.'customer');
        $pix = isset($o['pix']) ? self::obj($o['pix'], $p.'pix') : null;

        $tracking = [];
        if (isset($o['tracking'])) {
            foreach (self::obj($o['tracking'], $p.'tracking') as $key => $value) {
                $tracking[$key] = is_string($value) ? $value : self::invalid("{$p}tracking.{$key}");
            }
        }

        return [
            'id' => self::str($o, 'id', $p),
            'status' => $status,
            'plan' => [
                'slug' => self::str($plan, 'slug', $p.'plan.'),
                'name' => self::str($plan, 'name', $p.'plan.'),
                'interval' => self::interval($plan, $p.'plan.'),
                'intervalCount' => self::int($plan, 'interval_count', $p.'plan.'),
                'recurring' => self::bool($plan, 'recurring', $p.'plan.'),
            ],
            'amountCents' => self::int($o, 'amount_cents', $p),
            'refundedCents' => self::intOrNull($o, 'refunded_cents', $p) ?? 0,
            'currency' => self::str($o, 'currency', $p),
            'method' => self::strOrNull($o, 'method', $p) ?? 'other',
            'productUserRef' => self::str($o, 'product_user_ref', $p),
            'customer' => [
                'name' => self::str($customer, 'name', $p.'customer.'),
                'email' => self::str($customer, 'email', $p.'customer.'),
            ],
            'pix' => $pix === null ? null : [
                'copyPaste' => self::str($pix, 'copy_paste', $p.'pix.'),
                'qrCodeImageUrl' => self::strOrNull($pix, 'qr_code_image_url', $p.'pix.'),
                'expiresAt' => self::strOrNull($pix, 'expires_at', $p.'pix.'),
            ],
            'checkoutUrl' => self::strOrNull($o, 'checkout_url', $p),
            'tracking' => $tracking,
            'accessUntil' => self::strOrNull($o, 'access_until', $p),
            'createdAt' => self::str($o, 'created_at', $p),
            'paidAt' => self::strOrNull($o, 'paid_at', $p),
            'refundedAt' => self::strOrNull($o, 'refunded_at', $p),
            'expiresAt' => self::strOrNull($o, 'expires_at', $p),
        ];
    }

    /** Corpo de `POST payment-events` já decodificado. Lança 422 `validation_failed`. */
    public static function parsePaymentEvent(array $body): array
    {
        $type = self::str($body, 'type', '');
        if (! in_array($type, self::PAYMENT_EVENT_TYPES, true)) {
            self::invalid('type');
        }
        $sub = isset($body['subscription']) ? self::obj($body['subscription'], 'subscription') : null;

        return [
            'id' => self::str($body, 'id', ''),
            'type' => $type,
            'occurredAt' => self::str($body, 'occurred_at', ''),
            'payment' => self::parsePaymentRecord($body['payment'] ?? null),
            'subscription' => $sub === null ? null : [
                'status' => self::str($sub, 'status', 'subscription.'),
                'currentPeriodEnd' => self::strOrNull($sub, 'current_period_end', 'subscription.'),
            ],
        ];
    }

    /**
     * Corpo de `POST payment-notices` (§10.7) já decodificado: mensagem pronta
     * para o comprador (Pix na hora, lembrete de recuperação ou recibo).
     * Lança 422 `validation_failed`.
     */
    public static function parsePaymentNotice(array $body): array
    {
        $type = self::str($body, 'type', '');
        if (! in_array($type, self::PAYMENT_NOTICE_TYPES, true)) {
            self::invalid('type');
        }
        $step = self::int($body, 'step', '');
        if ($step < 0) {
            self::invalid('step');
        }
        $message = self::obj($body['message'] ?? null, 'message');

        return [
            'id' => self::str($body, 'id', ''),
            'type' => $type,
            'step' => $step,
            'occurredAt' => self::str($body, 'occurred_at', ''),
            'payment' => self::parsePaymentRecord($body['payment'] ?? null),
            'message' => [
                'subject' => self::str($message, 'subject', 'message.'),
                'text' => self::str($message, 'text', 'message.'),
            ],
        ];
    }

    /* ---------------------------------------------------------------- */

    /** Dicionário vazio sai como `{}` no JSON, não `[]`. */
    private static function dict(mixed $value): array|stdClass
    {
        return is_array($value) && $value !== [] ? $value : new stdClass;
    }

    /** Ids inteiros (chave primária) viram texto no fio. */
    private static function ref(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }

    private static function invalid(string $field): never
    {
        throw BridgeError::validation("Dados inválidos: o campo \"{$field}\" é inválido.");
    }

    private static function obj(mixed $value, string $field): array
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            self::invalid($field);
        }

        return $value;
    }

    private static function str(array $o, string $key, string $path): string
    {
        $value = $o[$key] ?? null;
        if (! is_string($value) || $value === '') {
            self::invalid($path.$key);
        }

        return $value;
    }

    private static function strOrNull(array $o, string $key, string $path): ?string
    {
        $value = $o[$key] ?? null;
        if ($value !== null && ! is_string($value)) {
            self::invalid($path.$key);
        }

        return $value;
    }

    private static function int(array $o, string $key, string $path): int
    {
        $value = $o[$key] ?? null;
        if (is_float($value) && floor($value) === $value && abs($value) < PHP_INT_MAX) {
            $value = (int) $value;
        }
        if (! is_int($value)) {
            self::invalid($path.$key);
        }

        return $value;
    }

    private static function intOrNull(array $o, string $key, string $path): ?int
    {
        return ($o[$key] ?? null) === null ? null : self::int($o, $key, $path);
    }

    private static function bool(array $o, string $key, string $path): bool
    {
        $value = $o[$key] ?? null;
        if (! is_bool($value)) {
            self::invalid($path.$key);
        }

        return $value;
    }

    private static function interval(array $o, string $path): string
    {
        $value = $o['interval'] ?? null;
        if (! is_string($value) || ! in_array($value, self::INTERVALS, true)) {
            self::invalid($path.'interval');
        }

        return $value;
    }

    private static function requiredString(array $body, string $field, int $max): string
    {
        $value = $body[$field] ?? null;
        if (! is_string($value) || trim($value) === '') {
            throw BridgeError::validation("Dados inválidos: o campo \"{$field}\" é obrigatório.");
        }
        if (mb_strlen($value) > $max) {
            throw BridgeError::validation("Dados inválidos: o campo \"{$field}\" aceita no máximo {$max} caracteres.");
        }

        return $value;
    }

    private static function requiredId(array $body, string $field): string
    {
        $value = $body[$field] ?? null;

        return is_int($value) || is_float($value) ? self::number($value) : self::requiredString($body, $field, 191);
    }

    private static function nullableString(array $body, string $field): ?string
    {
        $value = $body[$field] ?? null;
        if ($value === null) {
            return null;
        }
        if (is_int($value) || is_float($value)) {
            return self::number($value);
        }
        if (! is_string($value)) {
            throw BridgeError::validation("Dados inválidos: o campo \"{$field}\" deve ser texto.");
        }

        return $value;
    }

    private static function number(int|float $value): string
    {
        return is_float($value) && floor($value) === $value ? (string) (int) $value : (string) $value;
    }
}
