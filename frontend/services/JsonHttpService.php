<?php

declare(strict_types=1);

namespace app\services;

use JsonException;
use RuntimeException;

/** Chamada HTTP com corpo JSON aos serviços C#. Só a falha de conexão vira exceção. */
final class JsonHttpService
{
    /**
     * @return array{status: int, data: mixed}
     * @throws RuntimeException quando o serviço não responde ou devolve algo que não é JSON
     */
    public static function request(string $method, string $url, ?array $body = null, float $timeout = 5.0): array
    {
        $headers = "Accept: application/json\r\n";
        $options = [
            'method' => $method,
            'timeout' => $timeout,
            'ignore_errors' => true
        ];

        if ($body !== null) {
            $headers .= "Content-Type: application/json\r\n";
            $options['content'] = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        }

        $options['header'] = $headers;
        $response = @file_get_contents($url, false, stream_context_create(['http' => $options]));

        if ($response === false) {
            throw new RuntimeException('Serviço indisponível em ' . parse_url($url, PHP_URL_HOST) . '.');
        }

        $status = (int) preg_replace('/^HTTP\/\S+\s+(\d{3}).*$/', '$1', $http_response_header[0] ?? '');

        if ($response === '') {
            return ['status' => $status, 'data' => null];
        }

        try {
            return ['status' => $status, 'data' => json_decode($response, true, 512, JSON_THROW_ON_ERROR)];
        } catch (JsonException $error) {
            throw new RuntimeException('Resposta inválida de ' . $url . ' (HTTP ' . $status . ').', 0, $error);
        }
    }
}
