<?php

namespace Central\Bridge;

use Exception;

/** Erro devolvido pela Central (ou falha de transporte/configuração, status 0). */
class CentralApiError extends Exception
{
    /**
     * @param  list<array{field: string, message: string}>  $fields  detalhes de um 422 `validation_failed`
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 0,
        public readonly array $fields = [],
    ) {
        parent::__construct($message);
    }
}
