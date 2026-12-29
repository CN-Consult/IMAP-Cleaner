<?php

use ImapCleaner\Mcp\Access;
use ImapCleaner\Storage\SqliteStore;

require __DIR__.'/../../../access.php';
$root = dirname(__DIR__, 6);
require_once $root.'/vendor/autoload.php';
header('Content-Type: application/json');
ini_set('display_errors', '0');

try {
    $status = json_decode(file_get_contents($root.'/data/status.json'), true);
    if (empty($status['managed']) || !empty($status['locked']) || ($status['dryRun'] ?? true)) {
        http_response_code(403);
        echo json_encode(['error' => 'MCP requires an unlocked installation with web-managed accounts.']);
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $access = new Access(SqliteStore::read());
        $result = isset($_GET['before']) ? $access->runs((int) $_GET['before']) : $access->settings();
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_SERVER['CONTENT_TYPE'] ?? '') === 'application/json') {
        $input = json_decode(file_get_contents('php://input', false, null, 0, 16384), true, 5, JSON_THROW_ON_ERROR);
        $result = (new Access(SqliteStore::open()))->change($input);
    } else {
        http_response_code(405);
        exit;
    }
    echo json_encode($result, JSON_THROW_ON_ERROR);
} catch (InvalidArgumentException | TypeError | JsonException $e) {
    http_response_code(422);
    echo json_encode(['error' => 'Check the name and selected accounts.']);
} catch (LogicException $e) {
    http_response_code(409);
    echo json_encode(['error' => 'Key changed or revoked. Reload before editing.']);
} catch (Throwable $e) {
    http_response_code(503);
    echo json_encode(['error' => 'MCP settings unavailable.']);
}
