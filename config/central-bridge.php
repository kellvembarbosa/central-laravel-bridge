<?php

return [

    // true liga as rotas. Desligada, toda rota da Bridge responde 404 `not_found`.
    'enabled' => (bool) env('CENTRAL_BRIDGE_ENABLED', false),

    // Token do produto, gerado na Central. Segredo de servidor: nunca registre em log.
    'token' => env('CENTRAL_BRIDGE_TOKEN'),

    // Slug do produto na Central (o /health devolve este valor).
    'product' => env('CENTRAL_BRIDGE_PRODUCT', ''),

    // IPs da Central separados por vírgula (ou array). Vazio = qualquer IP.
    // Compara com $request->ip(): configure o TrustProxies atrás de proxy.
    'allowed_ips' => env('CENTRAL_BRIDGE_ALLOWED_IPS', ''),

    // URL base da Central (só para o CentralClient).
    'central_url' => env('CENTRAL_URL'),

    // Classe do produto com os handlers (resolvida pelo container),
    // ex.: App\Central\BridgeHandlers::class
    'handlers' => null,

    // Store do cache que guarda a idempotência (null = store padrão).
    // Precisa ser compartilhado entre os servidores e ter trava atômica
    // (redis, database, memcached, dynamodb; `file` só em servidor único).
    'cache_store' => env('CENTRAL_BRIDGE_CACHE_STORE'),

    // Timeout (segundos) das chamadas do CentralClient.
    'timeout' => 30,

];
