<?php
// Fake API for tests/run.php, served by the PHP built-in server.
declare(strict_types=1);

header('Content-Type: application/json');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$input = (string) file_get_contents('php://input');
// Records the last request so tests/run.php can assert the path and the body sent.
$log = getenv('SMTPING_TEST_LOG');
if ($log) {
    $entry = [
        'method' => $_SERVER['REQUEST_METHOD'],
        'path' => $path,
        'body' => $input === '' ? null : json_decode($input, true),
    ];
    // The query string is recorded only when there is one.
    if (($_SERVER['QUERY_STRING'] ?? '') !== '') {
        $entry['query'] = $_SERVER['QUERY_STRING'];
    }
    file_put_contents($log, json_encode($entry));
}
if (strpos($_SERVER['HTTP_X_API_KEY'] ?? '', 'fail-') === 0) {
    // Counts what it receives, then answers with the code of the key; "fail-0" never answers in time.
    file_put_contents($log . '.count', '+', FILE_APPEND);
    $code = (int) substr($_SERVER['HTTP_X_API_KEY'], 5);
    if ($code === 0) {
        sleep(3);
    }
    http_response_code($code ?: 200);
    echo '{"error":"x"}';
} elseif (($_SERVER['HTTP_X_API_KEY'] ?? '') !== 'sk_test') {
    http_response_code(401);
    echo '{"error":"bad key"}';
} elseif ($path === '/verify/single') {
    $email = json_decode((string) file_get_contents('php://input'), true)['email'];
    $rows = [
        'typo@example.com'  => ['status' => 'valid', 'band' => 'judgement'],
        'old@example.com'   => ['status' => 'valid'],
        'other@example.com' => ['status' => 'valid', 'band' => 'other'],
        'noreply@example.com' => ['status' => 'no_reply'],
        'risky@example.com' => ['status' => 'risky'],
        'oldlist@example.com' => ['status' => 'valid_catchall', 'band' => 'safe'],
        'resolved@example.com' => ['status' => 'valid', 'band' => 'safe', 'catchAllDomain' => 'yes', 'catchAllResolved' => true],
    ];
    echo json_encode(['email' => $email] + $rows[$email]);
} elseif ($path === '/verify/bulk' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    echo '{"jobId":"j1","status":"Preparing"}';
} elseif ($path === '/verify/bulk' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    echo json_encode(['page' => (int) ($_GET['page'] ?? 1), 'pageSize' => (int) ($_GET['pageSize'] ?? 20), 'totalCount' => 1, 'totalPages' => 1,
        'items' => [['jobId' => 'j2', 'status' => 'Processing', 'progress' => 40, 'processedEmails' => 400, 'totalEmails' => 1000,
            'remainingEmails' => 600, 'queuePosition' => null, 'source' => 'mcp', 'fileName' => null,
            'createdAt' => '2026-12-10T09:00:00Z', 'startedAt' => '2026-12-10T09:00:05Z', 'finishedAt' => null, 'errorMessage' => null]]]);
} elseif ($path === '/verify/bulk/j2') {
    echo json_encode(['jobId' => 'j2', 'status' => 'Processing', 'progress' => 40, 'processedEmails' => 400, 'totalEmails' => 1000,
        'remainingEmails' => 600, 'queuePosition' => null, 'source' => 'dashboard', 'fileName' => 'leads.csv',
        'summary' => ['valid' => 300, 'invalid' => 50, 'risky' => 50, 'riskyBreakdown' => ['catchall' => 40, 'riskyVerdict' => 10],
            'catchAllResolvedValid' => 168, 'catchAllResolvedInvalid' => 0], 'createdAt' => '2026-12-10T09:00:00Z',
        'startedAt' => '2026-12-10T09:00:05Z', 'finishedAt' => null, 'errorMessage' => null]);
} elseif ($path === '/verify/bulk/j1') {
    echo '{"jobId":"j1","status":"Succeeded"}';
} elseif ($path === '/verify/bulk/j2/cancel' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    http_response_code(202);
    echo '{"jobId":"j2","status":"Processing","cancelled":true,"message":"Stopping at the next stop point."}';
} elseif ($path === '/verify/bulk/j1/cancel' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    http_response_code(409);
    echo '{"code":"already_finished","error":"This job has already finished.","status":"Succeeded"}';
} elseif ($path === '/verify/bulk/j1/result') {
    echo '[{"email":"a@example.com","status":"valid","band":"judgement"},{"email":"b@example.com","status":"no_reply"}]';
} elseif ($path === '/verify/offline' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = json_decode($input, true)['email'];
    echo json_encode($email === 'old@example.com'
        ? ['email' => $email, 'domain' => 'example.com', 'status' => 'valid', 'reasons' => [], 'source' => 'history',
           'verifiedAt' => '2026-11-20T10:00:00Z', 'creditsCharged' => 1, 'remainingCredits' => 99]
        : ['email' => $email, 'domain' => 'mailinator.com', 'status' => 'reject', 'reasons' => ['disposable', 'role'], 'source' => 'lists',
           'verifiedAt' => null, 'creditsCharged' => 1, 'remainingCredits' => 98]);
} elseif ($path === '/checks/catchall' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $body = json_decode($input, true);
    $domain = $body['domain'] ?? substr(strrchr((string) $body['email'], '@'), 1);
    echo json_encode(['domain' => $domain, 'check' => 'catchall', 'result' => 'catchall', 'matched' => true, 'source' => 'cache',
        'checkedAt' => null, 'creditsCharged' => 0, 'remainingCredits' => 98]);
} else {
    http_response_code(404);
    echo '{"error":"not found"}';
}
