<?php

use ImapCleaner\Imap\ImapFailure;
use ImapCleaner\Storage\ReviewImpact;
use ImapCleaner\Storage\ReviewTriage;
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
    $triage = new ReviewTriage($db, $account, $dry);
    if ($post) {
        if (($_SERVER['CONTENT_TYPE'] ?? '') !== 'application/json') {
            respond(['error' => 'JSON required'], 415);
        }
        $input = json_decode(file_get_contents('php://input', false, null, 0, 8192), true);
        if (($input['action'] ?? null) === 'triage') {
            if (!is_int($input['id'] ?? null) || !is_string($input['context'] ?? null) || !is_int($input['version'] ?? null)
                || !is_string($input['state'] ?? null) || !is_string($input['reason'] ?? null)) {
                respond(['error' => 'Invalid triage update'], 400);
            }
            $triage->change($input['id'], $input['context'], $input['version'], $input['state'], $input['reason']);
            respond(['saved' => true]);
        }
        if (!is_int($input['id'] ?? null) || !is_string($input['choice'] ?? null) || !is_string($input['revision'] ?? null)) {
            respond(['error' => 'Invalid decision'], 400);
        }
        $impact = null;
        if (isset($input['impact']) || isset($input['context'])) {
            if (!is_string($input['context'] ?? null) || !is_string($input['impact'] ?? null)) {
                respond(['error' => 'Invalid review selection'], 400);
            }
            $impact = new ReviewImpact($input['context'], $input['impact']);
        }
        if ($dry) {
            $matched = (new DryReviews($db, $account))->decide($input['id'], $input['revision'], $input['choice'], $impact);
            respond(['saved' => true, 'matched' => $matched]);
        }
        $reviews->decide($input['id'], $input['choice'], $input['revision'], $impact);
        respond(['saved' => true]);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        respond(['error' => 'Method not allowed'], 405);
    }
    if (isset($_GET['count'])) {
        $open = $dry ? ((new DryReviews($db, $account))->snapshot()['total'] ?? 0) : $reviews->countOpen();
        respond(['open' => $open, 'manual' => $triage->counts($open)['needs-manual-triage'], 'account' => $account]);
    }
    if ($dry) {
        $simulation = new DryReviews($db, $account);
        $scan = $simulation->snapshot();
        if (isset($_GET['id'])) {
            if (!$scan || !empty($status['locked'])) {
                respond(['error' => 'Simulation changed or unavailable'], 409);
            }
            respond($simulation->detail((int) $_GET['id'], (string) ($_GET['revision'] ?? ''), $_GET['context'] ?? null));
        }
        $ready = $scan && $scan['rules_hash'] === $simulation->rulesHash() && empty($status['locked']);
        $revision = $ready ? $scan['revision'] : 'waiting-'.$account;
        $version = $triage->version();
        if (($_GET['known'] ?? null) === $revision && ($_GET['triage'] ?? null) === (string) $version && $ready) {
            respond(['unchanged' => true, 'writable' => $writable]);
        }
        respond($accounts->metadata() + [
            'dry' => true, 'ready' => $ready, 'revision' => $revision,
            'context' => $ready ? $simulation->context($scan) : null,
            'triageVersion' => $version, 'triage' => $ready ? $triage->entries() : [],
            'groups' => $ready ? $simulation->groups($revision) : [],
            'writable' => $writable && $ready, 'quarantined' => $reviews->countOpen(),
            'locked' => !empty($status['locked']),
        ]);
    }
    if (isset($_GET['revision']) || (isset($_GET['context']) && $_GET['context'] !== $reviews->context())) {
        respond(['error' => 'Account mode changed'], 409);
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
        'triageVersion' => $triage->version(), 'triage' => $triage->entries(),
        'context' => $reviews->context(), 'items' => $items, 'revision' => $reviews->revision($rows),
        'queued' => count($reviews->pendingActions()), 'writable' => $writable,
    ]);
} catch (OutOfBoundsException $e) {
    respond(['error' => 'Unknown account.'], 404);
} catch (ImapFailure $e) {
    respond(['error' => $e->getMessage()], 502);
} catch (PDOException $e) {
    $busy = in_array(($e->errorInfo[1] ?? 0) & 255, [5, 6], true);
    respond(['error' => $busy ? 'SQLite is busy. Please retry.' : 'Review database unavailable.'], 503);
} catch (InvalidArgumentException $e) {
    respond(['error' => $e->getMessage()], 422);
} catch (LogicException $e) {
    respond(['error' => $e->getMessage()], in_array($e->getCode(), [410, 412], true) ? $e->getCode() : 409);
} catch (Throwable $e) {
    respond(['error' => 'Reviews unavailable'], 503);
}
