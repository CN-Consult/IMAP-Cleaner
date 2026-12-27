<?php

use ImapCleaner\Storage\ReviewRepository;
use ImapCleaner\Storage\DryReviews;
use ImapCleaner\Storage\SqliteStore;
use ImapCleaner\Commands\ContinuousCleaner\DashboardAccounts;

require __DIR__.'/../../../access.php';
$post = $_SERVER["REQUEST_METHOD"] === "POST";
$root = dirname(__DIR__, 6);
require_once $root.'/vendor/autoload.php';
header('Content-Type: application/json');

function respond(array $payload, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($payload, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

try {
    $status = json_decode(file_get_contents($root.'/data/status.json'), true, flags: JSON_THROW_ON_ERROR);
    $workers = array_values(array_filter(array_column($status['accounts'], 'id')));
    if (!$workers) {
        respond(['error' => 'No initialized account'], 503);
    }
    $reader = SqliteStore::read();
    $accounts = new DashboardAccounts($reader, $workers, $_GET['account'] ?? null);
    $account = $accounts->selected;
    $selected = array_find($accounts->accounts, static fn ($row) => $row['id'] === $account);
    $dry = ($status['managed'] ?? false) && $selected['mode'] === 'dry';
    $writable = !($status['dryRun'] ?? true) && empty($status['locked']);
    if ($post && !$writable) {
        respond(['error' => 'Dry mode is read-only'], 403);
    }
    $db = $post ? SqliteStore::open() : $reader;
    $reviews = new ReviewRepository($db, $account);
    if ($post) {
        if (($_SERVER['CONTENT_TYPE'] ?? '') !== 'application/json') {
            respond(['error' => 'JSON required'], 415);
        }
        $input = json_decode(file_get_contents('php://input', false, null, 0, 2048), true);
        if (!is_int($input['id'] ?? null) || !is_string($input['choice'] ?? null) || !is_string($input['revision'] ?? null)) {
            respond(['error' => 'Invalid decision'], 400);
        }
        if ($dry) {
            $matched = (new DryReviews($db, $account))->decide($input['id'], $input['revision'], $input['choice']);
            respond(['saved' => true, 'matched' => $matched]);
        }
        $reviews->decide($input['id'], $input['choice'], $input['revision']);
        respond(['saved' => true]);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        respond(['error' => 'Method not allowed'], 405);
    }
    if ($dry) {
        $simulation = new DryReviews($db, $account);
        $scan = $simulation->snapshot();
        if (isset($_GET['count'])) {
            respond(['open' => $scan['total'] ?? 0]);
        }
        if (isset($_GET['id'])) {
            if (!$scan || !empty($status['locked']) || ($_GET['revision'] ?? null) !== $scan['revision']) {
                respond(['error' => 'Simulation changed or unavailable'], 409);
            }
            respond($simulation->detail((int) $_GET['id'], $scan['revision']));
        }
        $ready = $scan && $scan['rules_hash'] === $simulation->rulesHash() && empty($status['locked']);
        $revision = $ready ? $scan['revision'] : 'waiting-'.$account;
        if (($_GET['known'] ?? null) === $revision && $ready) {
            respond(['unchanged' => true, 'writable' => $writable]);
        }
        respond($accounts->metadata() + [
            'dry' => true, 'ready' => $ready, 'revision' => $revision,
            'groups' => $ready ? $simulation->groups($revision) : [],
            'writable' => $writable && $ready, 'quarantined' => $reviews->countOpen(),
            'locked' => !empty($status['locked']),
        ]);
    }
    if (isset($_GET['revision'])) {
        respond(['error' => 'Account mode changed'], 409);
    }
    if (isset($_GET['count'])) {
        respond(['open' => $reviews->countOpen()]);
    }
    if (isset($_GET['id'])) {
        $detail = $reviews->detail((int) $_GET['id']);
        $detail ? respond($detail) : respond(['error' => 'Review already closed'], 409);
    }
    $rows = $reviews->pending();
    $items = [];
    foreach ($rows as $row) {
        $row['domain'] = $row['sender'] ? substr(strrchr($row['sender'], '@'), 1) : null;
        unset($row['folder'], $row['uid_validity'], $row['uid']);
        $items[] = $row;
    }
    respond($accounts->metadata() + [
        'items' => $items, 'revision' => $reviews->revision($rows),
        'queued' => count($reviews->pendingActions()), 'writable' => $writable,
    ]);
} catch (OutOfBoundsException $e) {
    respond(['error' => 'Unknown account.'], 404);
} catch (LogicException $e) {
    respond(['error' => $e->getMessage()], 409);
} catch (Throwable $e) {
    respond(['error' => 'Reviews unavailable'], 503);
}
