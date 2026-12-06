<?php
declare(strict_types=1);

namespace Supplier;

final class Http
{
    public static function json(
        array $data,
        int $status = 200
    ): void {
        http_response_code($status);

        header('Content-Type: application/json; charset=utf-8');

        echo json_encode(
            $data,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
    }


    public static function requireInternalToken(): void
    {
        $expectedToken = Config::get('EVENT_CONSUMER_TOKEN');

        $authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? '';

        if (
            !is_string($expectedToken) ||
            trim($expectedToken) === '' ||
            !is_string($authorization) ||
            !str_starts_with($authorization, 'Bearer ')
        ) {
            throw new ApiException(
                'Unauthorized.',
                401
            );
        }

        $providedToken = substr($authorization, 7);

        if (!hash_equals($expectedToken, $providedToken)) {
            throw new ApiException(
                'Unauthorized.',
                401
            );
        }
    }

    public static function readJson(): array
    {
        $body = file_get_contents('php://input');

        $data = json_decode($body ?: '', true);

        if (!is_array($data)) {
            throw new ApiException(
                'Format JSON tidak valid.',
                400
            );
        }

        return $data;
    }
}

final class ApiException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $status = 400
    ) {
        parent::__construct($message);
    }
}
