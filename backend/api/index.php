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
    return in_array($session['role'] ?? '', ['admin', 'gerente'], true);
}

function audit(\PDO $pdo, int $tenantId, ?int $userId, string $action, string $entity, ?int $entityId, array $context = []): void
{
    $stmt = $pdo->prepare('INSERT INTO audit_logs (tenant_id, user_id, action, entity, entity_id, payload) VALUES (:tenant_id, :user_id, :action, :entity, :entity_id, :payload)');
    $stmt->execute([
        'tenant_id' => $tenantId,
        'user_id' => $userId,
        'action' => $action,
        'entity' => $entity,
        'entity_id' => $entityId,
        'payload' => json_encode($context, JSON_UNESCAPED_UNICODE),
    ]);
}

function whatsappMessage(\PDO $pdo, int $tenantId, string $customerName): string
{
    $stmt = $pdo->prepare('SELECT whatsapp_message_template, pickup_time_window FROM tenants WHERE id = :id LIMIT 1');
    $stmt->execute(['id' => $tenantId]);
    $tenant = $stmt->fetch() ?: [];

    $template = $tenant['whatsapp_message_template'] ?? null;
    $window = $tenant['pickup_time_window'] ?? '18:30 às 21:00';

    if (!$template) {
        $template = '{nome_cliente}, seu pedido está pronto, agende sua retirada, somente após {janela_retirada}.';
    }

    return strtr($template, [
        '{nome_cliente}' => $customerName,
        '{janela_retirada}' => $window,
    ]);
}

function parseFilterDate(string $name): ?string
{
    if (empty($_GET[$name])) {
        return null;
    }

    $value = $_GET[$name];
    $dt = DateTime::createFromFormat('Y-m-d', $value);

    return $dt ? $dt->format('Y-m-d') : null;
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
    audit($pdo, (int) $user['tenant_id'], (int) $user['id'], 'login', 'user', (int) $user['id']);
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

if ($method === 'GET' && $uri === '/api/settings') {
    $session = mustAuth();
    $stmt = $pdo->prepare('SELECT id, name, slug, whatsapp_message_template, pickup_time_window FROM tenants WHERE id = :id LIMIT 1');
    $stmt->execute(['id' => $session['tenant_id']]);
    Response::json(['data' => $stmt->fetch()]);
    exit;
}

if (($method === 'PUT' || $method === 'PATCH') && $uri === '/api/settings') {
    $session = mustAuth();
    if (!isAdmin($session)) {
        Response::json(['message' => 'Acesso negado'], 403);
        exit;
    }

    $stmt = $pdo->prepare('UPDATE tenants SET name = :name, whatsapp_message_template = :template, pickup_time_window = :window WHERE id = :id');
    $stmt->execute([
        'id' => $session['tenant_id'],
        'name' => $payload['name'] ?? 'Minha loja',
        'template' => $payload['whatsapp_message_template'] ?? null,
        'window' => $payload['pickup_time_window'] ?? '18:30 às 21:00',
    ]);

    audit($pdo, (int) $session['tenant_id'], (int) $session['sub'], 'update', 'settings', (int) $session['tenant_id'], $payload);
    Response::json(['message' => 'Configurações atualizadas']);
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

    audit($pdo, (int) $session['tenant_id'], (int) $session['sub'], 'create', 'box', (int) $pdo->lastInsertId(), $payload);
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

    $fromDate = parseFilterDate('from_date');
    if ($fromDate) {
        $sql .= ' AND DATE(i.created_at) >= :from_date';
        $params['from_date'] = $fromDate;
    }

    $toDate = parseFilterDate('to_date');
    if ($toDate) {
        $sql .= ' AND DATE(i.created_at) <= :to_date';
        $params['to_date'] = $toDate;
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
    $qrToken = bin2hex(random_bytes(10));

    $stmt = $pdo->prepare('INSERT INTO items (tenant_id, box_id, code, customer_name, customer_phone, status, qr_token, created_by) VALUES (:tenant_id, :box_id, :code, :customer_name, :customer_phone, :status, :qr_token, :created_by)');
    $stmt->execute([
        'tenant_id' => $session['tenant_id'],
        'box_id' => $payload['box_id'],
        'code' => $nextCode,
        'customer_name' => $payload['customer_name'],
        'customer_phone' => $payload['customer_phone'],
        'status' => 'em_estoque',
        'qr_token' => $qrToken,
        'created_by' => $session['sub'],
    ]);

    $itemId = (int) $pdo->lastInsertId();
    audit($pdo, (int) $session['tenant_id'], (int) $session['sub'], 'create', 'item', $itemId, $payload);

    Response::json(['message' => 'Item criado', 'code' => $nextCode, 'qr_token' => $qrToken], 201);
    exit;
}

if ($method === 'GET' && preg_match('#^/api/items/([a-f0-9]{20})/by-qr$#', $uri, $matches)) {
    $session = mustAuth();
    $token = $matches[1];

    $stmt = $pdo->prepare('SELECT i.*, b.name AS box_name FROM items i INNER JOIN boxes b ON b.id = i.box_id WHERE i.qr_token = :token AND i.tenant_id = :tenant LIMIT 1');
    $stmt->execute(['token' => $token, 'tenant' => $session['tenant_id']]);
    $item = $stmt->fetch();

    if (!$item) {
        Response::json(['message' => 'Item não encontrado'], 404);
        exit;
    }

    Response::json(['data' => $item]);
    exit;
}

if ($method === 'GET' && preg_match('#^/api/items/(\d+)/label$#', $uri, $matches)) {
    $session = mustAuth();
    $itemId = (int) $matches[1];
    $stmt = $pdo->prepare('SELECT id, code, customer_name, qr_token FROM items WHERE id = :id AND tenant_id = :tenant LIMIT 1');
    $stmt->execute(['id' => $itemId, 'tenant' => $session['tenant_id']]);
    $item = $stmt->fetch();

    if (!$item) {
        Response::json(['message' => 'Item não encontrado'], 404);
        exit;
    }

    $qrData = sprintf('STOCKWEAR:%s:%s', $session['tenant_id'], $item['qr_token']);
    $qrUrl = 'https://api.qrserver.com/v1/create-qr-code/?size=200x200&data=' . urlencode($qrData);

    Response::json(['data' => ['item' => $item, 'qr_url' => $qrUrl]]);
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

    $message = whatsappMessage($pdo, (int) $session['tenant_id'], $item['customer_name']);
    $whatsAppUrl = (getenv('WHATSAPP_BASE_URL') ?: 'https://wa.me') . '/' . preg_replace('/\D/', '', $item['customer_phone']) . '?text=' . urlencode($message);

    $update = $pdo->prepare("UPDATE items SET status = 'cliente_informado', informed_at = NOW(), informed_by = :user_id WHERE id = :id AND tenant_id = :tenant");
    $update->execute(['user_id' => $session['sub'], 'id' => $itemId, 'tenant' => $session['tenant_id']]);

    $notify = $pdo->prepare('INSERT INTO notifications (tenant_id, item_id, customer_phone, message, status) VALUES (:tenant, :item, :phone, :message, :status)');
    $notify->execute([
        'tenant' => $session['tenant_id'],
        'item' => $itemId,
        'phone' => $item['customer_phone'],
        'message' => $message,
        'status' => 'pending',
    ]);

    audit($pdo, (int) $session['tenant_id'], (int) $session['sub'], 'inform', 'item', $itemId, ['message' => $message]);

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

    audit($pdo, (int) $session['tenant_id'], (int) $session['sub'], 'pickup', 'item', $itemId);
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

    $createdId = (int) $pdo->lastInsertId();
    audit($pdo, (int) $session['tenant_id'], (int) $session['sub'], 'create', 'user', $createdId, ['name' => $payload['name'], 'email' => $payload['email']]);
    Response::json(['message' => 'Usuário criado'], 201);
    exit;
}

if ($method === 'PATCH' && preg_match('#^/api/users/(\d+)$#', $uri, $matches)) {
    $session = mustAuth();
    if (!isAdmin($session)) {
        Response::json(['message' => 'Acesso negado'], 403);
        exit;
    }

    $userId = (int) $matches[1];
    $stmt = $pdo->prepare('UPDATE users SET name = :name, role = :role, active = :active WHERE id = :id AND tenant_id = :tenant');
    $stmt->execute([
        'name' => $payload['name'],
        'role' => $payload['role'],
        'active' => !empty($payload['active']) ? 1 : 0,
        'id' => $userId,
        'tenant' => $session['tenant_id'],
    ]);

    audit($pdo, (int) $session['tenant_id'], (int) $session['sub'], 'update', 'user', $userId, $payload);
    Response::json(['message' => 'Usuário atualizado']);
    exit;
}

if ($method === 'DELETE' && preg_match('#^/api/users/(\d+)$#', $uri, $matches)) {
    $session = mustAuth();
    if (!isAdmin($session)) {
        Response::json(['message' => 'Acesso negado'], 403);
        exit;
    }

    $userId = (int) $matches[1];
    $stmt = $pdo->prepare('DELETE FROM users WHERE id = :id AND tenant_id = :tenant');
    $stmt->execute(['id' => $userId, 'tenant' => $session['tenant_id']]);

    audit($pdo, (int) $session['tenant_id'], (int) $session['sub'], 'delete', 'user', $userId);
    Response::json(['message' => 'Usuário removido']);
    exit;
}

if ($method === 'GET' && $uri === '/api/audit-logs') {
    $session = mustAuth();
    if (!isAdmin($session)) {
        Response::json(['message' => 'Acesso negado'], 403);
        exit;
    }

    $stmt = $pdo->prepare('SELECT id, user_id, action, entity, entity_id, payload, created_at FROM audit_logs WHERE tenant_id = :tenant ORDER BY id DESC LIMIT 200');
    $stmt->execute(['tenant' => $session['tenant_id']]);
    Response::json(['data' => $stmt->fetchAll()]);
    exit;
}

if ($method === 'GET' && $uri === '/api/notifications/pending') {
    $tenantId = !empty($_GET['tenant_id']) ? (int) $_GET['tenant_id'] : 0;
    if ($tenantId <= 0) {
        Response::json(['data' => []]);
        exit;
    }

    $stmt = $pdo->prepare("SELECT id, customer_phone, message FROM notifications WHERE tenant_id = :tenant AND status = 'pending' ORDER BY id ASC LIMIT 30");
    $stmt->execute(['tenant' => $tenantId]);
    Response::json(['data' => $stmt->fetchAll()]);
    exit;
}

if ($method === 'POST' && preg_match('#^/api/notifications/(\d+)/done$#', $uri, $matches)) {
    $notificationId = (int) $matches[1];
    $stmt = $pdo->prepare("UPDATE notifications SET status = 'sent', sent_at = NOW() WHERE id = :id");
    $stmt->execute(['id' => $notificationId]);
    Response::json(['message' => 'ok']);
    exit;
}

if ($method === 'GET' && $uri === '/api/reports/items-by-box') {
    $session = mustAuth();
    $stmt = $pdo->prepare('SELECT b.name AS caixa, COUNT(i.id) AS total_itens FROM boxes b LEFT JOIN items i ON i.box_id = b.id WHERE b.tenant_id = :tenant GROUP BY b.id ORDER BY b.name');
    $stmt->execute(['tenant' => $session['tenant_id']]);
    Response::json(['data' => $stmt->fetchAll()]);
    exit;
}

if ($method === 'GET' && $uri === '/api/reports/items') {
    $session = mustAuth();

    $sql = 'SELECT i.code, i.customer_name, i.customer_phone, i.status, i.created_at, i.informed_at, i.picked_up_at, b.name AS box_name
            FROM items i
            INNER JOIN boxes b ON b.id = i.box_id
            WHERE i.tenant_id = :tenant
            ORDER BY i.created_at DESC';
    $stmt = $pdo->prepare($sql);
    $stmt->execute(['tenant' => $session['tenant_id']]);
    $rows = $stmt->fetchAll();

    $format = $_GET['format'] ?? 'json';

    if ($format === 'excel') {
        header('Content-Type: application/vnd.ms-excel; charset=utf-8');
        header('Content-Disposition: attachment; filename=relatorio_itens.xls');
        echo "Código\tCliente\tTelefone\tStatus\tCaixa\tCadastro\tInformado\tRetirada\n";
        foreach ($rows as $row) {
            echo implode("\t", [
                $row['code'],
                $row['customer_name'],
                $row['customer_phone'],
                $row['status'],
                $row['box_name'],
                $row['created_at'],
                $row['informed_at'] ?? '',
                $row['picked_up_at'] ?? '',
            ]) . "\n";
        }
        exit;
    }

    if ($format === 'pdf') {
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename=relatorio_itens.pdf');
        $content = "Relatório de Itens - StockWear\n\n";
        foreach ($rows as $row) {
            $content .= sprintf(
                "#%s | %s | %s | %s | %s\n",
                $row['code'],
                $row['customer_name'],
                $row['customer_phone'],
                $row['status'],
                $row['box_name']
            );
        }

        $stream = "BT /F1 10 Tf 40 780 Td (" . str_replace(['(', ')', "\n"], ['[', ']', ') Tj T* ('], $content) . ") Tj ET";
        $pdf = "%PDF-1.4\n";
        $objects = [];
        $objects[] = "1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n";
        $objects[] = "2 0 obj << /Type /Pages /Kids [3 0 R] /Count 1 >> endobj\n";
        $objects[] = "3 0 obj << /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >> endobj\n";
        $objects[] = "4 0 obj << /Length " . strlen($stream) . " >> stream\n" . $stream . "\nendstream endobj\n";
        $objects[] = "5 0 obj << /Type /Font /Subtype /Type1 /BaseFont /Helvetica >> endobj\n";

        $offsets = [0];
        foreach ($objects as $obj) {
            $offsets[] = strlen($pdf);
            $pdf .= $obj;
        }

        $xrefPos = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n";
        $pdf .= "0000000000 65535 f \n";
        for ($i = 1; $i <= count($objects); $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $pdf .= "trailer << /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n" . $xrefPos . "\n%%EOF";
        echo $pdf;
        exit;
    }

    Response::json(['data' => $rows]);
    exit;
}

Response::json(['message' => 'Rota não encontrada'], 404);
