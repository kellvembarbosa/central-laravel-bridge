<?php

namespace Central\Bridge\Tests;

use Central\Bridge\CentralApiError;
use Central\Bridge\CentralClient;
use Central\Bridge\Signature;
use Central\Bridge\Wire;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

class CentralClientTest extends TestCase
{
    private function client(): CentralClient
    {
        return $this->app->make(CentralClient::class);
    }

    /** A requisição enviada passa na verificação que a Central faz (§2/§9). */
    private function assertSigned(Request $request, string $method, string $pathWithQuery): void
    {
        $this->assertSame($method, $request->method());
        $this->assertSame('https://central.test'.$pathWithQuery, $request->url());
        $this->assertSame('demo', $request->header('X-Central-Product')[0]);
        $this->assertNotEmpty($request->header('X-Central-Request-Id')[0]);
        $this->assertSame('valid', Signature::verify(
            self::TOKEN, $method, $pathWithQuery, $request->body(),
            $request->header('X-Central-Timestamp')[0], $request->header('X-Central-Signature')[0], self::NOW,
        ));
    }

    public function test_issue_invoice_signs_the_snake_case_body(): void
    {
        Http::fake(['*' => Http::response(['data' => ['id' => 7, 'access_key' => 'NFS1', 'amount_cents' => 1990]], 201)]);

        $result = $this->client()->issueInvoice(
            ['taker' => ['document' => '1', 'name' => 'Ana'], 'amountCents' => 1990, 'description' => 'Plano Pró', 'reference' => 'pay_1'],
            'inv-1',
        );

        $this->assertSame(['data' => ['id' => 7, 'accessKey' => 'NFS1', 'amountCents' => 1990]], $result);
        $request = Http::recorded()[0][0];
        $this->assertSigned($request, 'POST', '/api/v1/invoices');
        $this->assertSame('inv-1', $request->header('X-Idempotency-Key')[0]);
        $this->assertSame(
            '{"taker":{"document":"1","name":"Ana"},"amount_cents":1990,"description":"Plano Pró","reference":"pay_1"}',
            $request->body(),
        );
    }

    public function test_invoice_reads_pdf_xml_and_cancel(): void
    {
        Http::fake([
            '*/pdf' => Http::response('%PDF'),
            '*/xml' => Http::response('<NFSe/>'),
            '*/cancel' => Http::response(['data' => ['id' => 3, 'status' => 'canceled']]),
            '*' => Http::response(['data' => [['id' => 3, 'issued_at' => null]], 'meta' => ['current_page' => 2]]),
        ]);
        $client = $this->client();

        $this->assertSame('%PDF', $client->invoicePdf(3));
        $this->assertSame('<NFSe/>', $client->invoiceXml(3));
        $this->assertSame(['data' => [['id' => 3, 'issuedAt' => null]], 'meta' => ['currentPage' => 2]], $client->listInvoices(2));
        $this->assertSame(['data' => [['id' => 3, 'issuedAt' => null]], 'meta' => ['currentPage' => 2]], $client->getInvoice('a b'));
        $this->assertSame('canceled', $client->cancelInvoice(3, 'Emitida em duplicidade.', 'c-1')['data']['status']);

        $sent = array_column(Http::recorded()->all(), 0);
        $this->assertSigned($sent[0], 'GET', '/api/v1/invoices/3/pdf');
        $this->assertSigned($sent[1], 'GET', '/api/v1/invoices/3/xml');
        $this->assertSigned($sent[2], 'GET', '/api/v1/invoices?page=2');
        $this->assertSigned($sent[3], 'GET', '/api/v1/invoices/a%20b');
        $this->assertSigned($sent[4], 'POST', '/api/v1/invoices/3/cancel');
        $this->assertSame('{"reason":"Emitida em duplicidade."}', $sent[4]->body());
        $this->assertFalse($sent[2]->hasHeader('X-Idempotency-Key'));
    }

    public function test_checkout_parses_the_vectors_into_camel_case(): void
    {
        $v = self::vectors('payment_event.json');
        Http::fake([
            '*/plans' => Http::response(['data' => [$v['plan_wire']]]),
            '*/payments' => Http::response(['data' => $v['payment_wire']], 201),
            '*/payments/*' => Http::response(['data' => $v['prepaid_wire']['payment']]),
        ]);
        $client = $this->client();

        $this->assertSame([$v['plan_parsed']], $client->listPlans());
        $this->assertSame($v['payment_parsed'], $client->createPayment([
            'plan' => 'vitalicio',
            'customer' => ['name' => 'Ana Souza', 'email' => 'ana@cliente.test', 'document' => null],
            'productUserRef' => 42,
            'method' => 'pix',
            'tracking' => ['utm_source' => 'google'],
        ], 'checkout:42:1'));
        $this->assertSame($v['prepaid_parsed']['payment'], $client->getPayment($v['payment_wire']['id']));

        $sent = array_column(Http::recorded()->all(), 0);
        $this->assertSigned($sent[0], 'GET', '/api/v1/plans');
        $this->assertSigned($sent[1], 'POST', '/api/v1/payments');
        $this->assertSame('checkout:42:1', $sent[1]->header('X-Idempotency-Key')[0]);
        $this->assertSame([
            'plan' => 'vitalicio',
            'customer' => ['name' => 'Ana Souza', 'email' => 'ana@cliente.test'],
            'product_user_ref' => '42',
            'method' => 'pix',
            'tracking' => ['utm_source' => 'google'],
        ], json_decode($sent[1]->body(), true));
        $this->assertSigned($sent[2], 'GET', '/api/v1/payments/'.$v['payment_wire']['id']);
    }

    public function test_short_links_map_the_vectors_and_sign_every_method(): void
    {
        $v = self::vectors('short_link.json');
        $path = '/api/v1/short-links/'.$v['link_wire']['id'];
        Http::fake([
            '*short-links?*' => Http::response(['data' => [$v['link_wire']], 'meta' => ['total' => 26, 'currentPage' => 2, 'lastPage' => 2]]),
            '*' => Http::response(['data' => $v['link_wire'] + ['stats_at' => null, 'periods' => $v['periods']]]),
        ]);
        $client = $this->client();

        $this->assertSame($v['link_parsed'], $client->createShortLink($v['create_input'], 'k-1'));
        $this->assertSame($v['link_parsed'], $client->updateShortLink($v['link_wire']['id'], $v['update_input']));
        $this->assertSame($v['link_parsed'] + ['statsAt' => null, 'periods' => $v['periods']], $client->getShortLink($v['link_wire']['id']));
        $this->assertSame(['links' => [$v['link_parsed']], 'total' => 26, 'currentPage' => 2, 'lastPage' => 2], $client->listShortLinks(2, 'a b'));
        $client->deleteShortLink($v['link_wire']['id']);

        $sent = array_column(Http::recorded()->all(), 0);
        $this->assertSigned($sent[0], 'POST', '/api/v1/short-links');
        $this->assertSigned($sent[1], 'PATCH', $path);
        $this->assertSigned($sent[2], 'GET', $path);
        $this->assertSigned($sent[3], 'GET', '/api/v1/short-links?page=2&product_user_ref=a%20b');
        $this->assertSigned($sent[4], 'DELETE', $path);
        $this->assertSame('k-1', $sent[0]->header('X-Idempotency-Key')[0]);
        $this->assertFalse($sent[1]->hasHeader('X-Idempotency-Key'));
        $this->assertSame([$v['create_wire'], $v['update_wire']], [json_decode($sent[0]->body(), true), json_decode($sent[1]->body(), true)]);
        $this->assertSame(['expires_at' => '2027-01-31T23:59:59-03:00'], Wire::shortLink(['expiresAt' => new \DateTimeImmutable('2027-01-31T23:59:59-03:00')]));
    }

    public function test_an_email_maps_the_vectors_and_carries_the_key(): void
    {
        $v = self::vectors('email.json');
        Http::fake(['*' => Http::response(['data' => $v['email_wire']], 201)]);

        $this->assertSame($v['email_parsed'], $this->client()->sendEmail($v['send_input'], 'k-1'));

        $sent = Http::recorded()->first()[0];
        $this->assertSigned($sent, 'POST', '/api/v1/emails');
        $this->assertSame('k-1', $sent->header('X-Idempotency-Key')[0]);
        $this->assertSame($v['send_wire'], json_decode($sent->body(), true));
        $this->assertSame(['to', 'subject', 'html', 'text'], array_keys(Wire::email(['to' => 'a', 'subject' => 'b', 'html' => 'c', 'text' => 'd'])));
    }

    public function test_central_errors_become_central_api_error(): void
    {
        Http::fake([
            '*/payments' => Http::response(['error' => [
                'code' => 'validation_failed',
                'message' => 'Dados inválidos: customer.email.',
                'fields' => [['field' => 'customer.email', 'message' => 'E-mail inválido.']],
            ]], 422),
            '*/plans' => Http::response('<html>bad gateway</html>', 502),
            '*/invoices/9' => Http::response(['error' => ['code' => 'not_found', 'message' => 'Nota não encontrada.']], 404),
            '*/invoices/8' => Http::response('nada', 404),
        ]);
        $client = $this->client();

        // phone + ip go on the wire only when given (Appmax Pix inline).
        $this->assertSame(
            ['name' => 'Ana', 'email' => 'a@b.test', 'phone' => '51983655100', 'ip' => '203.0.113.9'],
            \Central\Bridge\Wire::createPayment(['plan' => 'x', 'productUserRef' => 1, 'customer' => ['name' => 'Ana', 'email' => 'a@b.test', 'document' => null, 'phone' => '51983655100', 'ip' => '203.0.113.9']])['customer'],
        );

        $error = $this->catch(fn () => $client->createPayment(
            ['plan' => 'x', 'customer' => ['name' => 'A', 'email' => 'x'], 'productUserRef' => '1'], 'k',
        ));
        $this->assertSame(['validation_failed', 422, 'Dados inválidos: customer.email.'], [$error->errorCode, $error->status, $error->getMessage()]);
        $this->assertSame([['field' => 'customer.email', 'message' => 'E-mail inválido.']], $error->fields);

        $error = $this->catch(fn () => $client->listPlans());
        $this->assertSame(['internal_error', 502, 'A Central respondeu com HTTP 502.', []], [$error->errorCode, $error->status, $error->getMessage(), $error->fields]);

        $error = $this->catch(fn () => $client->getInvoice(9));
        $this->assertSame(['not_found', 404, 'Nota não encontrada.'], [$error->errorCode, $error->status, $error->getMessage()]);

        $error = $this->catch(fn () => $client->getInvoice(8));
        $this->assertSame(['http_error', 404], [$error->errorCode, $error->status]);
    }

    public function test_local_failures_have_status_zero(): void
    {
        Http::fake(['*/plans' => Http::response(['data' => [['slug' => 'sem-o-resto']]]), '*/payments/1' => Http::response('{oops')]);
        $client = $this->client();

        $error = $this->catch(fn () => $client->cancelInvoice(1, 'Emitida em duplicidade.', ''));
        $this->assertSame(['validation_failed', 0], [$error->errorCode, $error->status]);
        $this->assertStringContainsString('idempotência', $error->getMessage());
        $this->assertSame('validation_failed', $this->catch(fn () => $client->issueInvoice(
            ['taker' => ['document' => '1', 'name' => 'A'], 'amountCents' => 1, 'description' => 'x'], str_repeat('k', 129),
        ))->errorCode);
        Http::assertNothingSent();

        $this->assertSame('invalid_response', $this->catch(fn () => $client->listPlans())->errorCode);
        $this->assertSame('invalid_response', $this->catch(fn () => $client->getPayment('1'))->errorCode);

        $this->assertSame('invalid_config', $this->catch(fn () => (new CentralClient('', self::TOKEN, 'demo'))->listPlans())->errorCode);
        $this->assertSame('invalid_config', $this->catch(fn () => (new CentralClient('https://central.test', '', 'demo'))->listPlans())->errorCode);

        Http::fake(fn () => throw new ConnectionException('timeout'));
        $error = $this->catch(fn () => (new CentralClient('https://offline.test', self::TOKEN, 'demo'))->listPlans());
        $this->assertSame(['network_error', 0], [$error->errorCode, $error->status]);
    }

    private function catch(\Closure $run): CentralApiError
    {
        try {
            $run();
        } catch (CentralApiError $error) {
            return $error;
        }
        $this->fail('Esperava CentralApiError.');
    }
}
