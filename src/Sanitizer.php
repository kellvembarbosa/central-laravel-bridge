<?php

namespace Central\Bridge;

/**
 * Última barreira antes de uma resposta 200 sair do produto (§5): remove
 * toda chave cujo nome contenha um segmento proibido.
 */
final class Sanitizer
{
    public const FORBIDDEN_SEGMENTS = [
        'password', 'senha', 'hash', 'token', 'secret', 'segredo',
        'document', 'documento', 'cpf', 'cnpj', 'remember', 'recovery',
    ];

    /**
     * @param  list<string>  $allow  caminhos exatos com ponto (índices de lista ignorados) que ficam
     */
    public static function clean(mixed $value, array $allow = []): mixed
    {
        return self::walk($value, '', $allow);
    }

    public static function isForbiddenKey(string $key): bool
    {
        $snake = preg_replace('/([A-Z]+)([A-Z][a-z])/', '$1_$2', $key);
        $snake = preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $snake);
        $snake = strtolower(preg_replace('/[-\s]+/', '_', $snake));
        $original = preg_replace('/[-\s]/', '_', strtolower($key));

        foreach ([...explode('_', $snake), ...explode('_', $original)] as $segment) {
            if (in_array($segment, self::FORBIDDEN_SEGMENTS, true)) {
                return true;
            }
        }

        return false;
    }

    private static function walk(mixed $value, string $path, array $allow): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(fn ($item) => self::walk($item, $path, $allow), $value);
        }

        $result = [];
        foreach ($value as $key => $child) {
            $key = (string) $key;
            $childPath = $path === '' ? $key : "{$path}.{$key}";
            if (self::isForbiddenKey($key) && ! in_array($childPath, $allow, true)) {
                continue;
            }
            $result[$key] = self::walk($child, $childPath, $allow);
        }

        return $result;
    }
}
