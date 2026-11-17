<?php

namespace Central\Bridge\Tests;

use Central\Bridge\Bridge;
use Central\Bridge\BridgeServiceProvider;
use Central\Bridge\Signature;
use Central\Bridge\Tests\Fixtures\FullHandlers;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    public const TOKEN = 'cbt_test_token_0123456789abcdef';

    public const NOW = 1763200000;

    public const ACTOR = 'admin@central.test';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::createFromTimestamp(self::NOW));
        FullHandlers::reset();
    }

    protected function getPackageProviders($app): array
    {
        return [BridgeServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('cache.default', 'array');
        $app['config']->set('central-bridge', [
            'enabled' => true,
            'token' => self::TOKEN,
            'product' => 'demo',
            'allowed_ips' => '',
            'central_url' => 'https://central.test/',
            'handlers' => FullHandlers::class,
            'cache_store' => null,
            'timeout' => 30,
        ]);
    }

    protected function defineRoutes($router): void
    {
        // Dentro do grupo `web` de propósito: o pacote precisa sair dele.
        $router->middleware('web')->group(fn () => Bridge::routes());
    }

    /** Vetores compartilhados: monorepo primeiro, cópia local no repositório público. */
    protected static function vectors(string $file): array
    {
        foreach ([__DIR__.'/../../bridge-test-vectors', __DIR__.'/../test-vectors'] as $dir) {
            if (is_file("{$dir}/{$file}")) {
                return json_decode(file_get_contents("{$dir}/{$file}"), true, flags: JSON_THROW_ON_ERROR);
            }
        }
        self::fail("Vetor {$file} não encontrado.");
    }

    /** Requisição assinada como a Central assina. */
    protected function central(string $method, string $uri, array|string $body = '', array $headers = []): TestResponse
    {
        $raw = is_array($body) ? json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : $body;
        $headers += [
            'X-Central-Timestamp' => (string) self::NOW,
            'X-Central-Signature' => Signature::sign(self::TOKEN, $method, $uri, self::NOW, $raw),
        ];

        return $this->raw($method, $uri, $raw, $headers);
    }

    /** Escrita assinada, com ator e chave de idempotência. */
    protected function write(string $uri, array|string $body = '', string $key = 'key-1', array $headers = []): TestResponse
    {
        return $this->central('POST', $uri, $body, $headers + [
            'X-Central-Actor' => self::ACTOR,
            'X-Idempotency-Key' => $key,
        ]);
    }

    protected function raw(string $method, string $uri, string $raw = '', array $headers = []): TestResponse
    {
        $server = ['CONTENT_TYPE' => 'application/json'];
        foreach ($headers as $name => $value) {
            if ($value !== null) {
                $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
            }
        }

        return $this->call($method, $uri, [], [], [], $server, $raw);
    }

    protected function assertBridgeError(TestResponse $response, int $status, string $code, ?string $message = null): void
    {
        $response->assertStatus($status);
        $this->assertSame($code, $response->json('error.code'));
        if ($message !== null) {
            $this->assertSame($message, $response->json('error.message'));
        }
    }
}
