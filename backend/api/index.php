<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/../src/Response.php';
require_once __DIR__ . '/../src/Auth.php';

use StockWear\Auth;
use StockWear\Database;
use StockWear\Response;

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$pdo = Database::connection();
$method = $_SERVER['REQUEST_METHOD'];
$uri = strtok($_SERVER['REQUEST_URI'], '?');
$payload = json_decode(file_get_contents('php://input') ?: '[]', true) ?: [];

function mustAuth(): array
{
    $session = Auth::parseBearerToken();
    if (!$session) {
        Response::json(['message' => 'Não autorizado'], 401);
        exit;
    }

    return $session;
}

function isAdmin(array $session): bool
{
    return ($session['role'] ?? '') === 'admin';
}

if ($method === 'POST' && $uri === '/api/login') {
    $stmt = $pdo->prepare('SELECT id, tenant_id, name, email, password_hash, role FROM users WHERE email = :email AND active = 1 LIMIT 1');
    $stmt->execute(['email' => $payload['email'] ?? '']);
    $user = $stmt->fetch();

    if (!$user || !password_verify($payload['password'] ?? '', $user['password_hash'])) {
        Response::json(['message' => 'Credenciais inválidas'], 422);
        exit;
    }

    $token = Auth::issueToken($user);
    unset($user['password_hash']);

    Response::json(['token' => $token, 'user' => $user]);
    exit;
}

if ($method === 'GET' && $uri === '/api/dashboard') {
    $session = mustAuth();
    $tenantId = (int) $session['tenant_id'];

    $queries = [
        'boxes' => 'SELECT COUNT(*) total FROM boxes WHERE tenant_id = :tenant_id',
        'items' => 'SELECT COUNT(*) total FROM items WHERE tenant_id = :tenant_id',
        'informed' => "SELECT COUNT(*) total FROM items WHERE tenant_id = :tenant_id AND informed_at IS NOT NULL",
        'waiting' => "SELECT COUNT(*) total FROM items WHERE tenant_id = :tenant_id AND status = 'aguardando_retirada'",
        'picked' => "SELECT COUNT(*) total FROM items WHERE tenant_id = :tenant_id AND status = 'retirado'",
    ];

    $result = [];
    foreach ($queries as $key => $sql) {
        $stmt = $pdo->prepare($sql);
        $stmt->execute(['tenant_id' => $tenantId]);
        $result[$key] = (int) ($stmt->fetch()['total'] ?? 0);
    }

    Response::json($result);
    exit;
}

if ($method === 'GET' && $uri === '/api/boxes') {
    $session = mustAuth();
    $stmt = $pdo->prepare('SELECT b.*, COUNT(i.id) AS items_count FROM boxes b LEFT JOIN items i ON i.box_id = b.id WHERE b.tenant_id = :tenant GROUP BY b.id ORDER BY b.name ASC');
    $stmt->execute(['tenant' => $session['tenant_id']]);
    Response::json(['data' => $stmt->fetchAll()]);
    exit;
}

if ($method === 'POST' && $uri === '/api/boxes') {
    $session = mustAuth();
    $stmt = $pdo->prepare('INSERT INTO boxes (tenant_id, name, identifier, created_by) VALUES (:tenant_id, :name, :identifier, :created_by)');
    $stmt->execute([
        'tenant_id' => $session['tenant_id'],
        'name' => $payload['name'],
        'identifier' => $payload['identifier'],
        'created_by' => $session['sub'],
    ]);

    Response::json(['message' => 'Caixa criada'], 201);
    exit;
}

if ($method === 'GET' && $uri === '/api/items') {
    $session = mustAuth();
    $sql = 'SELECT i.*, b.name AS box_name FROM items i INNER JOIN boxes b ON b.id = i.box_id WHERE i.tenant_id = :tenant_id';
    $params = ['tenant_id' => $session['tenant_id']];

    if (!empty($_GET['q'])) {
        $sql .= ' AND (i.customer_name LIKE :query OR i.customer_phone LIKE :query OR CAST(i.code AS CHAR) LIKE :query)';
        $params['query'] = '%' . $_GET['q'] . '%';
    }

    if (!empty($_GET['status'])) {
        $sql .= ' AND i.status = :status';
        $params['status'] = $_GET['status'];
    }

    if (!empty($_GET['box_id'])) {
        $sql .= ' AND i.box_id = :box_id';
        $params['box_id'] = (int) $_GET['box_id'];
    }

    $sql .= ' ORDER BY i.created_at DESC';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    Response::json(['data' => $stmt->fetchAll()]);
    exit;
}

if ($method === 'POST' && $uri === '/api/items') {
    $session = mustAuth();

    $codeStmt = $pdo->prepare('SELECT COALESCE(MAX(code), 0) + 1 AS next_code FROM items WHERE tenant_id = :tenant_id');
    $codeStmt->execute(['tenant_id' => $session['tenant_id']]);
    $nextCode = (int) ($codeStmt->fetch()['next_code'] ?? 1);

    $stmt = $pdo->prepare('INSERT INTO items (tenant_id, box_id, code, customer_name, customer_phone, status, created_by) VALUES (:tenant_id, :box_id, :code, :customer_name, :customer_phone, :status, :created_by)');
    $stmt->execute([
        'tenant_id' => $session['tenant_id'],
        'box_id' => $payload['box_id'],
        'code' => $nextCode,
        'customer_name' => $payload['customer_name'],
        'customer_phone' => $payload['customer_phone'],
        'status' => 'em_estoque',
        'created_by' => $session['sub'],
    ]);

    Response::json(['message' => 'Item criado', 'code' => $nextCode], 201);
    exit;
}

if ($method === 'POST' && preg_match('#^/api/items/(\d+)/inform$#', $uri, $matches)) {
    $session = mustAuth();
    $itemId = (int) $matches[1];

    $stmt = $pdo->prepare('SELECT id, customer_name, customer_phone, informed_at FROM items WHERE id = :id AND tenant_id = :tenant LIMIT 1');
    $stmt->execute(['id' => $itemId, 'tenant' => $session['tenant_id']]);
    $item = $stmt->fetch();

    if (!$item) {
        Response::json(['message' => 'Item não encontrado'], 404);
        exit;
    }

    if ($item['informed_at']) {
        Response::json(['message' => 'Cliente já informado'], 422);
        exit;
    }

    $message = sprintf('%s, seu pedido está pronto, agende sua retirada, somente após 18:30 às 21:00.', $item['customer_name']);
    $whatsAppUrl = (getenv('WHATSAPP_BASE_URL') ?: 'https://wa.me') . '/' . preg_replace('/\D/', '', $item['customer_phone']) . '?text=' . urlencode($message);

    $update = $pdo->prepare("UPDATE items SET status = 'cliente_informado', informed_at = NOW(), informed_by = :user_id WHERE id = :id AND tenant_id = :tenant");
    $update->execute(['user_id' => $session['sub'], 'id' => $itemId, 'tenant' => $session['tenant_id']]);

    Response::json([
        'message' => 'Cliente informado',
        'whatsapp_url' => $whatsAppUrl,
        'status' => 'cliente_informado'
    ]);
    exit;
}

if ($method === 'POST' && preg_match('#^/api/items/(\d+)/pickup$#', $uri, $matches)) {
    $session = mustAuth();
    $itemId = (int) $matches[1];

    $stmt = $pdo->prepare("UPDATE items SET status = 'retirado', picked_up_at = NOW(), picked_up_by = :user WHERE id = :id AND tenant_id = :tenant");
    $stmt->execute(['user' => $session['sub'], 'id' => $itemId, 'tenant' => $session['tenant_id']]);

    Response::json(['message' => 'Item marcado como retirado']);
    exit;
}

if ($method === 'GET' && $uri === '/api/users') {
    $session = mustAuth();
    if (!isAdmin($session)) {
        Response::json(['message' => 'Acesso negado'], 403);
        exit;
    }

    $stmt = $pdo->prepare('SELECT id, name, email, role, active, created_at FROM users WHERE tenant_id = :tenant ORDER BY id DESC');
    $stmt->execute(['tenant' => $session['tenant_id']]);
    Response::json(['data' => $stmt->fetchAll()]);
    exit;
}

if ($method === 'POST' && $uri === '/api/users') {
    $session = mustAuth();
    if (!isAdmin($session)) {
        Response::json(['message' => 'Acesso negado'], 403);
        exit;
    }

    $stmt = $pdo->prepare('INSERT INTO users (tenant_id, name, email, password_hash, role, active) VALUES (:tenant, :name, :email, :password_hash, :role, 1)');
    $stmt->execute([
        'tenant' => $session['tenant_id'],
        'name' => $payload['name'],
        'email' => $payload['email'],
        'password_hash' => password_hash($payload['password'], PASSWORD_BCRYPT),
        'role' => $payload['role'] ?? 'operador'
    ]);

    Response::json(['message' => 'Usuário criado'], 201);
    exit;
}

if ($method === 'GET' && $uri === '/api/reports/items-by-box') {
    $session = mustAuth();
    $stmt = $pdo->prepare('SELECT b.name AS caixa, COUNT(i.id) AS total_itens FROM boxes b LEFT JOIN items i ON i.box_id = b.id WHERE b.tenant_id = :tenant GROUP BY b.id ORDER BY b.name');
    $stmt->execute(['tenant' => $session['tenant_id']]);
    Response::json(['data' => $stmt->fetchAll()]);
    exit;
}

Response::json(['message' => 'Rota não encontrada'], 404);
