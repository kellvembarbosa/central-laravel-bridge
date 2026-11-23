<?php

namespace Central\Bridge\Tests;

use Central\Bridge\BridgeError;
use Central\Bridge\Sanitizer;
use Central\Bridge\Signature;
use Central\Bridge\Tests\Fixtures\FullHandlers;
use Central\Bridge\Wire;
use PHPUnit\Framework\Attributes\DataProvider;

class ConformanceTest extends TestCase
{
    public static function signatureCases(): array
    {
        $vectors = self::vectors('signature.json');

        return array_column(array_map(fn ($case) => [$case['name'], [$case, $vectors]], $vectors['cases']), 1, 0);
    }

    #[DataProvider('signatureCases')]
    public function test_signature_vector(array $case, array $vectors): void
    {
        if ($case['expect'] === 'valid' && $case['signature'] === strtolower($case['signature'])) {
            $this->assertSame($case['signature'], Signature::sign(
                $vectors['token'], $case['method'], $case['path'], $case['timestamp'], $case['body'],
            ));
        }

        $this->assertSame($case['expect'], Signature::verify(
            $vectors['token'], $case['method'], $case['path'], $case['body'],
            (string) $case['timestamp'], $case['signature'], $case['now'], $vectors['max_skew_seconds'],
        ));
    }

    public function test_signature_rejects_missing_or_malformed_input(): void
    {
        $sig = Signature::sign(self::TOKEN, 'GET', '/x', self::NOW, '');
        $verify = fn (?string $token, ?string $ts, ?string $signature) => Signature::verify($token, 'GET', '/x', '', $ts, $signature, self::NOW);

        $this->assertSame('valid', $verify(self::TOKEN, (string) self::NOW, $sig));
        $this->assertSame('unauthorized', $verify('', (string) self::NOW, $sig));
        $this->assertSame('unauthorized', $verify(self::TOKEN, null, $sig));
        $this->assertSame('unauthorized', $verify(self::TOKEN, 'abc', $sig));
        $this->assertSame('unauthorized', $verify(self::TOKEN, '1234567890123', $sig));
        $this->assertSame('unauthorized', $verify(self::TOKEN, (string) self::NOW, null));
        $this->assertSame('signature_invalid', $verify(self::TOKEN, (string) self::NOW, 'abc'));
        $this->assertSame('signature_invalid', $verify(self::TOKEN, (string) self::NOW, str_repeat('g', 64)));
    }

    public function test_sanitizer_vectors(): void
    {
        $vectors = self::vectors('sanitizer.json');
        $this->assertSame($vectors['forbidden_segments'], Sanitizer::FORBIDDEN_SEGMENTS);
        $this->assertNotEmpty($vectors['cases']);
        foreach ($vectors['cases'] as $case) {
            $this->assertSame($case['output'], Sanitizer::clean($case['input'], $case['allow']), $case['name']);
        }
    }

    public function test_payment_event_vectors_parse_to_the_camel_case_shape(): void
    {
        $v = self::vectors('payment_event.json');

        $this->assertSame($v['plan_parsed'], Wire::parsePlan($v['plan_wire']));
        $this->assertSame($v['payment_parsed'], Wire::parsePaymentRecord($v['payment_wire']));
        foreach (['event', 'renewal', 'prepaid'] as $name) {
            $this->assertSame($v["{$name}_parsed"], Wire::parsePaymentEvent($v["{$name}_wire"]), $name);
        }
    }

    public function test_payment_event_vectors_reach_the_handler_over_http(): void
    {
        $v = self::vectors('payment_event.json');

        foreach (['event', 'renewal', 'prepaid'] as $name) {
            $this->write('/central-api/v1/payment-events', $v["{$name}_wire"], $v["{$name}_wire"]['id'])
                ->assertOk()->assertExactJson(['ok' => true]);
            $call = FullHandlers::callsTo('paymentEvent');
            $this->assertEquals([$v["{$name}_parsed"], self::ACTOR], end($call)[1], $name);
        }
        $this->assertSame('2026-12-17T12:01:00.000+00:00', FullHandlers::callsTo('paymentEvent')[2][1][0]['payment']['accessUntil']);
    }

    public function test_invalid_payment_events_answer_422(): void
    {
        $invalid = self::vectors('payment_event.json')['invalid_events'];
        $this->assertNotEmpty($invalid);

        foreach ($invalid as $i => $case) {
            try {
                Wire::parsePaymentEvent($case['wire']);
                $this->fail("{$case['why']}: deveria falhar");
            } catch (BridgeError $error) {
                $this->assertSame('validation_failed', $error->errorCode, $case['why']);
            }

            $response = $this->write('/central-api/v1/payment-events', $case['wire'], "invalid-{$i}");
            $this->assertBridgeError($response, 422, 'validation_failed');
            $this->assertStringStartsWith('Dados inválidos: o campo "', $response->json('error.message'));
        }
        $this->assertSame([], FullHandlers::callsTo('paymentEvent'));
    }

    public function test_payment_notice_vectors_parse_and_reach_the_handler(): void
    {
        $v = self::vectors('payment_event.json');

        foreach (['notice', 'reminder'] as $name) {
            $this->assertSame($v["{$name}_parsed"], Wire::parsePaymentNotice($v["{$name}_wire"]), $name);
            $this->write('/central-api/v1/payment-notices', $v["{$name}_wire"], $v["{$name}_wire"]['id'])
                ->assertOk()->assertExactJson(['ok' => true]);
            $call = FullHandlers::callsTo('paymentNotice');
            $this->assertEquals([$v["{$name}_parsed"], self::ACTOR], end($call)[1], $name);
        }
    }

    public function test_invalid_payment_notices_answer_422(): void
    {
        $invalid = self::vectors('payment_event.json')['invalid_notices'];
        $this->assertNotEmpty($invalid);

        foreach ($invalid as $i => $case) {
            try {
                Wire::parsePaymentNotice($case['wire']);
                $this->fail("{$case['why']}: deveria falhar");
            } catch (BridgeError $error) {
                $this->assertSame('validation_failed', $error->errorCode, $case['why']);
            }

            $response = $this->write('/central-api/v1/payment-notices', $case['wire'], "invalid-notice-{$i}");
            $this->assertBridgeError($response, 422, 'validation_failed');
        }
        $this->assertSame([], FullHandlers::callsTo('paymentNotice'));
    }
}
