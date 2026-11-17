<?php

namespace Central\Bridge;

use Exception;

/**
 * Erro do contrato da Bridge (§4). Lance de um handler para responder com um
 * código específico; qualquer outra exceção vira 500 `internal_error`.
 */
class BridgeError extends Exception
{
    /** código => [status HTTP, mensagem padrão] */
    public const ERRORS = [
        'unauthorized' => [401, 'Requisição sem autenticação válida da Central.'],
        'signature_invalid' => [401, 'Assinatura da Central inválida.'],
        'timestamp_skew' => [401, 'Requisição expirada: o relógio difere em mais de 5 minutos.'],
        'ip_not_allowed' => [403, 'Endereço IP não autorizado.'],
        'not_found' => [404, 'Recurso não encontrado.'],
        'idempotency_conflict' => [409, 'Esta chave de idempotência já foi usada com outro conteúdo.'],
        'validation_failed' => [422, 'Dados inválidos.'],
        'missing_actor' => [422, 'Informe quem pediu a ação (X-Central-Actor).'],
        'internal_error' => [500, 'Erro interno no produto.'],
        'capability_unsupported' => [501, 'Este produto não oferece esta operação.'],
    ];

    public const IN_PROGRESS = 'Outra requisição com esta chave de idempotência ainda está em andamento.';

    public readonly string $errorCode;

    public readonly int $status;

    public function __construct(string $errorCode, ?string $message = null)
    {
        if (! isset(self::ERRORS[$errorCode])) {
            $errorCode = 'internal_error';
        }
        [$status, $default] = self::ERRORS[$errorCode];
        parent::__construct($message ?? $default);
        $this->errorCode = $errorCode;
        $this->status = $status;
    }

    /** Usuário (ou outro recurso) inexistente → 404 `not_found`. */
    public static function notFound(string $message = 'Usuário não encontrado.'): self
    {
        return new self('not_found', $message);
    }

    /** Dados recusados pelo produto → 422 `validation_failed`. */
    public static function validation(string $message): self
    {
        return new self('validation_failed', $message);
    }

    /** @return array{error: array{code: string, message: string}} */
    public function toBody(): array
    {
        return ['error' => ['code' => $this->errorCode, 'message' => $this->getMessage()]];
    }
}
