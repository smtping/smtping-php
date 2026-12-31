<?php
// php tests/run.php : the SDK against a local fake API, no dependency.
declare(strict_types=1);

use Smtping\Client;
use Smtping\Exception\AuthenticationException;
use Smtping\Exception\SmtpingException;
use Smtping\Exception\ValidationException;

spl_autoload_register(function (string $class): void {
    if (strpos($class, 'Smtping\\') === 0) {
        require __DIR__ . '/../src/' . str_replace('\\', '/', substr($class, 8)) . '.php';
    }
});

$failed = 0;
function same(string $what, $expected, $actual): void
{
    global $failed;
    if ($expected !== $actual) {
        $failed++;
        echo "FAIL $what: expected " . json_encode($expected) . ', got ' . json_encode($actual) . PHP_EOL;
    }
}
function throws(string $what, string $class, callable $call): void
{
    try {
        $call();
        same($what, $class, null);
    } catch (Throwable $e) {
        same($what, $class, get_class($e));
    }
}

$log = sys_get_temp_dir() . '/smtping-php-test-' . getmypid() . '.json';
/** @return mixed The last request the fake API received. */
function lastRequest()
{
    global $log;
    return is_file($log) ? json_decode((string) file_get_contents($log), true) : null;
}

$port = 8099;
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", __DIR__ . '/api.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, getenv() + ['SMTPING_TEST_LOG' => $log]);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
    usleep(100000);
}

try {
    $c = new Client('sk_test', ['baseUrl' => "http://127.0.0.1:$port", 'maxRetries' => 0]);

    // A list is created, and a check charged, once at most: the fake API counts what it receives.
    $count = function (int $code, callable $call) use ($port, $log): int {
        @unlink($log . '.count');
        try {
            $call(new Client('fail-' . $code, ['baseUrl' => "http://127.0.0.1:$port", 'maxRetries' => 1, 'timeout' => 1]));
        } catch (SmtpingException $e) {
        }
        sleep($code === 0 ? 3 : 0);
        return strlen((string) @file_get_contents($log . '.count'));
    };
    $create = fn (Client $x) => $x->bulk->create(['ann@example.com']);
    foreach ([0, 500, 502, 504] as $code) {
        same("list created once after $code", 1, $count($code, $create));
        same("check sent once after $code", 1, $count($code, fn (Client $x) => $x->verify('ann@example.com')));
    }
    same('a read is sent again', 2, $count(500, fn (Client $x) => $x->bulk->get('j1')));
    same('429 is sent again', 2, $count(429, $create));
    same('503 is sent again', 2, $count(503, $create));
    @unlink($log . '.count');

    // The band of the API wins; the status is only the fallback.
    same('server band', 'judgement', $c->verify('typo@example.com')['band']);
    same('no band', 'safe', $c->verify('old@example.com')['band']);
    same('unknown band', 'safe', $c->verify('other@example.com')['band']);
    same('no_reply', 'avoid', $c->verify('noreply@example.com')['band']);
    same('risky', ['email' => 'risky@example.com', 'status' => 'risky', 'band' => 'judgement'], $c->verify('risky@example.com'));
    same('retired status of an old list', ['email' => 'oldlist@example.com', 'status' => 'valid_catchall', 'band' => 'safe'], $c->verify('oldlist@example.com'));
    same('catch-all facts', ['email' => 'resolved@example.com', 'status' => 'valid', 'band' => 'safe', 'catchAllDomain' => 'yes', 'catchAllResolved' => true],
        $c->verify('resolved@example.com'));
    same('no catch-all facts', ['email' => 'old@example.com', 'status' => 'valid', 'band' => 'safe'], $c->verify('old@example.com'));
    same('bulk', ['judgement', 'avoid'], array_column($c->bulk->run(['a@example.com', 'b@example.com'], ['interval' => 1]), 'band'));
    same('many', ['judgement', 'safe'], array_column($c->verifyMany(['typo@example.com', 'old@example.com']), 'band'));

    foreach (['valid' => 'safe', 'alias' => 'safe', 'invalid' => 'avoid', 'spamtrap' => 'avoid', 'catchall' => 'judgement', 'unknown' => 'judgement', 'risky_legacy' => 'judgement', 'risky' => 'judgement', 'a_future_status' => 'judgement', 'valid_catchall' => 'safe'] as $status => $band) {
        same("band($status)", $band, Client::band($status));
    }
    throws('empty email', ValidationException::class, fn () => $c->verify(' '));

    // Offline check: path, trimmed body, response unchanged (no band added).
    same('offline reject', [
        'email' => 'x@mailinator.com', 'domain' => 'mailinator.com', 'status' => 'reject', 'reasons' => ['disposable', 'role'],
        'source' => 'lists', 'verifiedAt' => null, 'creditsCharged' => 1, 'remainingCredits' => 98,
    ], $c->verifyOffline('  x@mailinator.com '));
    same('offline request', ['method' => 'POST', 'path' => '/verify/offline', 'body' => ['email' => 'x@mailinator.com']], lastRequest());
    same('offline history', [
        'email' => 'old@example.com', 'domain' => 'example.com', 'status' => 'valid', 'reasons' => [], 'source' => 'history',
        'verifiedAt' => '2026-11-20T10:00:00Z', 'creditsCharged' => 1, 'remainingCredits' => 99,
    ], $c->verifyOffline('old@example.com'));

    // Catch-all check: a domain is sent as domain, an address as email.
    $catchall = $c->checkCatchall(' example.com ');
    same('catchall request (domain)', ['method' => 'POST', 'path' => '/checks/catchall', 'body' => ['domain' => 'example.com']], lastRequest());
    same('catchall response', [
        'domain' => 'example.com', 'check' => 'catchall', 'result' => 'catchall', 'matched' => true, 'source' => 'cache',
        'checkedAt' => null, 'creditsCharged' => 0, 'remainingCredits' => 98,
    ], $catchall);
    same('catchall from email', 'example.com', $c->checkCatchall('jane@example.com')['domain']);
    same('catchall request (email)', ['method' => 'POST', 'path' => '/checks/catchall', 'body' => ['email' => 'jane@example.com']], lastRequest());

    // List bulk jobs: path, query string, status only when given, page passed through.
    $page = $c->listBulkJobs('running', 2, 50);
    same('list request', ['method' => 'GET', 'path' => '/verify/bulk', 'body' => null, 'query' => 'status=running&page=2&pageSize=50'], lastRequest());
    same('list page', [2, 50, 1, 1], [$page['page'], $page['pageSize'], $page['totalCount'], $page['totalPages']]);
    same('list item', [
        'jobId' => 'j2', 'status' => 'Processing', 'progress' => 40, 'processedEmails' => 400, 'totalEmails' => 1000,
        'remainingEmails' => 600, 'queuePosition' => null, 'source' => 'mcp', 'fileName' => null,
        'createdAt' => '2026-12-10T09:00:00Z', 'startedAt' => '2026-12-10T09:00:05Z', 'finishedAt' => null, 'errorMessage' => null,
        'cancelled' => false,
    ], $page['items'][0]);
    $c->listBulkJobs();
    same('list without status', 'page=1&pageSize=20', lastRequest()['query'] ?? null);
    $c->bulk->list(' ');
    same('list blank status', 'page=1&pageSize=20', lastRequest()['query'] ?? null);
    $c->bulk->list('queued');
    same('bulk list', 'status=queued&page=1&pageSize=20', lastRequest()['query'] ?? null);
    $c->bulk->list('preparing');
    same('bulk list preparing', 'status=preparing&page=1&pageSize=20', lastRequest()['query'] ?? null);

    // Bulk status: the new fields come through unchanged.
    $st = $c->bulk->get('j2');
    same('status request', ['method' => 'GET', 'path' => '/verify/bulk/j2', 'body' => null], lastRequest());
    same('status new fields', [1000, 600, null, 'dashboard', 'leads.csv', '2026-12-10T09:00:05Z', 300], [
        $st['totalEmails'], $st['remainingEmails'], $st['queuePosition'], $st['source'], $st['fileName'], $st['startedAt'], $st['summary']['valid'],
    ]);

    same('status risky counts', [50, 10], [$st['summary']['risky'], $st['summary']['riskyBreakdown']['riskyVerdict']]);

    same('status catch-all resolved', [168, 0], [$st['summary']['catchAllResolvedValid'], $st['summary']['catchAllResolvedInvalid']]);

    same('status cancelled default', false, $st['cancelled']);

    // Cancel: POST without body, response parsed; a finished job is a 409 SmtpingException.
    same('cancel response', ['jobId' => 'j2', 'status' => 'Processing', 'cancelled' => true, 'message' => 'Stopping at the next stop point.'],
        $c->cancelBulkJob('j2'));
    same('cancel request', ['method' => 'POST', 'path' => '/verify/bulk/j2/cancel', 'body' => null], lastRequest());
    same('bulk cancel', true, $c->bulk->cancel(' j2 ')['cancelled']);
    try {
        $c->cancelBulkJob('j1');
        same('cancel finished throws', SmtpingException::class, null);
    } catch (SmtpingException $e) {
        same('cancel finished', [SmtpingException::class, 409, 'This job has already finished.', 'already_finished'],
            [get_class($e), $e->status, $e->getMessage(), $e->body['code'] ?? null]);
    }

    // Empty input: validation error, no HTTP call.
    @unlink($log);
    throws('offline empty', ValidationException::class, fn () => $c->verifyOffline("  \t"));
    throws('catchall empty', ValidationException::class, fn () => $c->checkCatchall(' '));
    throws('cancel empty', ValidationException::class, fn () => $c->cancelBulkJob(' '));
    same('no request on empty input', false, file_exists($log));
    throws('bad key', AuthenticationException::class, fn () => (new Client('nope', ['baseUrl' => "http://127.0.0.1:$port"]))->verify('a@example.com'));
} finally {
    proc_terminate($server);
    @unlink($log);
}

echo $failed ? "$failed failed" . PHP_EOL : 'ok' . PHP_EOL;
exit($failed ? 1 : 0);
