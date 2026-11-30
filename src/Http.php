<?php
declare(strict_types=1);

namespace Supplier;

final class ApiException extends \RuntimeException
{
    public function __construct(public readonly int $status, string $message)
    {
        parent::__construct($message);
    }
}

final class Http
{
    public static function json(array $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        exit;
    }

    public static function jsonBody(): array
    {
        $raw = file_get_contents('php://input');
        if ($raw === false || trim($raw) === '') {
            return [];
        }
        try {
            $body = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new ApiException(400, 'Request body must be valid JSON');
        }
        if (!is_array($body) || array_is_list($body)) {
            throw new ApiException(400, 'Request body must be a JSON object');
        }
        return $body;
    }

    /** @param list<string> $roles
     *  @return array{role: string, supplier_id: ?string}
     */
    public static function requireRole(array $roles): array
    {
        $trustedGateway = filter_var(getenv('TRUST_GATEWAY_HEADERS') ?: 'false', FILTER_VALIDATE_BOOLEAN);
        $role = '';
        $supplierId = null;
        if ($trustedGateway) {
            $role = strtoupper(trim($_SERVER['HTTP_X_ROLE'] ?? ''));
            $supplierId = self::header('HTTP_X_SUPPLIER_ID');
        } else {
            $token = self::bearerToken();
            foreach ($roles as $allowedRole) {
                $expected = getenv($allowedRole . '_TOKEN');
                if ($expected !== false && $expected !== '' && hash_equals($expected, $token)) {
                    $role = $allowedRole;
                    break;
                }
            }
            $supplierId = self::header('HTTP_X_SUPPLIER_ID');
        }

        if (!in_array($role, $roles, true)) {
            throw new ApiException(403, 'A valid credential for an allowed role is required');
        }
        if ($role === 'SUPPLIER_ADMIN' && ($supplierId === null || $supplierId === '')) {
            throw new ApiException(403, 'X-Supplier-Id is required for supplier administrators');
        }
        if ($role === 'SUPPLIER_ADMIN' && !$trustedGateway) {
            $boundSupplierId = getenv('SUPPLIER_ADMIN_ID');
            if ($boundSupplierId === false || $boundSupplierId === ''
                || !hash_equals($boundSupplierId, (string) $supplierId)) {
                throw new ApiException(403, 'Direct supplier administrator credentials are not scoped to this supplier');
            }
        }

        return ['role' => $role, 'supplier_id' => $supplierId];
    }

    public static function requireInternalToken(): void
    {
        $expected = getenv('EVENT_CONSUMER_TOKEN');
        if ($expected === false || $expected === '' || !hash_equals($expected, self::bearerToken())) {
            throw new ApiException(403, 'A valid event consumer token is required');
        }
    }

    private static function bearerToken(): string
    {
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if (preg_match('/^Bearer\s+(.+)$/i', $header, $matches) !== 1) {
            return '';
        }
        return trim($matches[1]);
    }

    private static function header(string $serverKey): ?string
    {
        $value = trim($_SERVER[$serverKey] ?? '');
        return $value === '' ? null : $value;
    }
}
