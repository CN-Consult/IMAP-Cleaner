<?php

use ImapCleaner\Mcp\Access;
use ImapCleaner\Mcp\Server;
use ImapCleaner\Storage\SqliteStore;

$root = dirname(__DIR__, 5);
require_once $root.'/vendor/autoload.php';
ini_set('display_errors', '0');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Content-Type: application/json');

function finishMcp(int $code, ?array $body = null): never
{
    http_response_code($code);
    if ($body !== null) {
        echo json_encode($body, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }
    exit;
}

try {
    $status = json_decode(file_get_contents($root.'/data/status.json'), true);
    if (empty($status['managed']) || !empty($status['locked']) || ($status['dryRun'] ?? true) || !is_file(SqliteStore::path())) {
        finishMcp(404);
    }
    $db = SqliteStore::read();
    $access = new Access($db);
    if (!$access->enabled()) {
        finishMcp(404);
    }
    // Native MCP clients omit Origin. Do not accept browser-originated calls.
    if (isset($_SERVER['HTTP_ORIGIN'])) {
        finishMcp(403);
    }
    $key = $access->authenticate($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    if (!$key) {
        header('WWW-Authenticate: Bearer realm="imap-cleaner"');
        error_log('MCP authentication denied');
        finishMcp(401);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Allow: POST');
        finishMcp(405);
    }
    if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
        finishMcp(415);
    }
    if (isset($_SERVER['HTTP_MCP_PROTOCOL_VERSION']) && !in_array($_SERVER['HTTP_MCP_PROTOCOL_VERSION'], Server::VERSIONS, true)) {
        finishMcp(400);
    }
    $body = file_get_contents('php://input', false, null, 0, 65537);
    if (strlen($body) > 65536) {
        finishMcp(413);
    }
    try {
        $rpc = json_decode($body, false, 24, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        finishMcp(400, Server::error(null, -32700, 'Parse error'));
    }
    $server = new Server($db, $key);
    $response = $server->handle($rpc);
    $failed = isset($response['error']) || (is_array($response['result'] ?? null) && !empty($response['result']['isError']));
    error_log(sprintf('MCP key_id=%d operation=%s account_id=%d result=%s', $key, $server->operation, $server->account, $failed ? 'error' : 'ok'));
    // Re-check revocation after a potentially slow IMAP read.
    if (!$access->authenticate($_SERVER['HTTP_AUTHORIZATION'])) {
        finishMcp(401);
    }
    if ($server->account && !$failed) {
        $allowed = array_find($access->accounts($key), static fn ($row) => $row['id'] === $server->account);
        if (!$allowed || $allowed['mode'] === 'paused') {
            finishMcp(403);
        }
    }
    if ($db->query("SELECT 1 FROM mcp_keys WHERE id=? AND (last_used IS NULL OR last_used<datetime('now','-1 minute'))", [$key])->fetchColumn()) {
        SqliteStore::open()->query('UPDATE mcp_keys SET last_used=CURRENT_TIMESTAMP WHERE id=?', [$key]);
    }
    finishMcp($response === null ? 202 : 200, $response);
} catch (Throwable $e) {
    error_log('MCP service unavailable');
    finishMcp(503);
}
