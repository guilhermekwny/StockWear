<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/Auth.php';

use StockWear\Auth;

function assertTrue(bool $value, string $message): void
{
    if (!$value) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

putenv('JWT_SECRET=test-secret');

$user = [
    'id' => 5,
    'tenant_id' => 12,
    'role' => 'admin',
];

$token = Auth::issueToken($user);
assertTrue(substr_count($token, '.') === 2, 'Token JWT deve conter 3 partes');

$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
$parsed = Auth::parseBearerToken();

assertTrue(is_array($parsed), 'Token deve ser parseado');
assertTrue((int) ($parsed['tenant_id'] ?? 0) === 12, 'tenant_id deve ser mantido no token');
assertTrue(($parsed['role'] ?? '') === 'admin', 'role deve ser mantido no token');

$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer invalid.token.here';
assertTrue(Auth::parseBearerToken() === null, 'Token inválido deve retornar null');

echo "OK\n";
