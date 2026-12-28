<?php

use ImapCleaner\Commands\ContinuousCleaner\DashboardAccounts;
use ImapCleaner\Storage\ActivityLog;
use ImapCleaner\Storage\SqliteStore;

require __DIR__.'/../../../access.php';
$root = dirname(__DIR__, 6);
require_once $root.'/vendor/autoload.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');

function activityResponse(array $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

try {
    $status = json_decode(file_get_contents($root.'/data/status.json'), true, flags: JSON_THROW_ON_ERROR);
    $workers = array_values(array_filter(array_column($status['accounts'], 'id')));
    if (!$workers) {
        activityResponse(['error' => 'No initialized account.'], 503);
    }
    $db = SqliteStore::read();
    $accounts = new DashboardAccounts($db, $workers, $_GET['account'] ?? null);
    $log = new ActivityLog($db, $accounts->selected);
    $meta = $accounts->metadata() + ['retention' => $status['retentionDays'] ?? ActivityLog::retention()];
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $summary = $log->overview((int) ($_GET['days'] ?? 7), $meta['retention']);
        $summary += $db->query(
            "SELECT count(*) AS activeRules, count(CASE WHEN scope='wildcard' THEN 1 END) AS wildcardRules
             FROM rules WHERE account_id=? AND enabled=1",
            [$accounts->selected]
        )->fetch();
        $totals = [];
        $since = gmdate('Y-m-d H:i:s', time() - $summary['days'] * 86400);
        foreach ($workers as $id) {
            $totals[$id] = $id === $accounts->selected
                ? array_intersect_key($summary, array_flip(['scanned', 'spam', 'pending']))
                : (new ActivityLog($db, $id))->counts($since) + [
                    'pending' => (new \ImapCleaner\Storage\ReviewRepository($db, $id))->countOpen(),
                ];
        }
        if (!empty($status['managed'])) {
            foreach ($accounts->accounts as $row) {
                if ($row['mode'] === 'dry' && isset($totals[$row['id']])) {
                    $scan = (new \ImapCleaner\Storage\DryReviews($db, $row['id']))->snapshot();
                    $totals[$row['id']]['simulated'] = $scan['total'] ?? 0;
                }
            }
        }
        $simulated = $totals[$accounts->selected]['simulated'] ?? null;
        $summary['triage'] = (new \ImapCleaner\Storage\ReviewTriage($db, $accounts->selected, $simulated !== null))
            ->counts($simulated ?? $summary['pending']);
        $recent = $db->query(
            'SELECT kind,reason,verdict,pattern,created_at,target FROM events
             WHERE account_id=? ORDER BY created_at DESC,id DESC LIMIT 5',
            [$accounts->selected]
        )->fetchAll();
        activityResponse($summary + $meta + ['recent' => $recent, 'totals' => $totals]);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['CONTENT_TYPE'] ?? '') !== 'application/json') {
        activityResponse(['error' => 'Expected a JSON search request.'], 405);
    }
    // Search terms may contain addresses. Keep them out of HTTP request URLs.
    $filter = json_decode(file_get_contents('php://input', false, null, 0, 4096), true, flags: JSON_THROW_ON_ERROR);
    activityResponse($log->search($filter) + $meta);
} catch (OutOfBoundsException $e) {
    activityResponse(['error' => 'Unknown account.'], 404);
} catch (InvalidArgumentException | TypeError | ValueError | JsonException $e) {
    activityResponse(['error' => 'Check the filter values and date range.'], 400);
} catch (Throwable $e) {
    activityResponse(['error' => 'Activity unavailable. Please try again.'], 503);
}
