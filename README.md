# SMTPing for PHP

Official PHP SDK for the [SMTPing](https://smtping.com) email verification API.

- PHP 8.1+, no dependencies beyond `ext-curl` and `ext-json`
- Automatic retries that never create the same list, or charge the same check, twice
- Bulk jobs up to 100,000 addresses, with polling built in

## Install

```bash
composer require smtping/smtping-php
```

Create an API key in the [SMTPing dashboard](https://app.smtping.com). Pass it to the client or set `SMTPING_API_KEY`.

## Verify one address

```php
<?php
require 'vendor/autoload.php';

$smtping = new Smtping\Client(); // reads SMTPING_API_KEY, or new Smtping\Client('sk_live_...')

$r = $smtping->verify('jane@example.com');
echo $r['status'], ' ', $r['band'], PHP_EOL; // valid safe
```

Every result carries a `band` field for simple routing:

| band | statuses | action |
| --- | --- | --- |
| `safe` | valid, alias | send |
| `avoid` | invalid, spamtrap, disposable, blacklisted, complainer, spambot, inbox_full | remove |
| `judgement` | catchall, risky, risky_legacy, unknown, role and others | your call |

The band comes from the API. If a response has none, it is derived from the status.

Three statuses that are easy to mix up:

- `catchall`: The domain accepts every address and this one could not be confirmed. Send carefully, in small batches.
- `risky`: We checked this address, but nothing proves that the mailbox exists or not. Send only to people who opened or clicked recently, in small batches. Charged like every verdict. Only unknown is free.
- `unknown`: We could not check this address this time, for example because its DNS did not answer. Unknown is free: check it again later.

New statuses can be added later. One your version does not know is passed through as is, with the band of the API.

In the `summary` of a bulk job, `risky` is the total of every address that is not valid, invalid or unknown. The `risky` status alone is counted in `riskyBreakdown.riskyVerdict`, and is already part of that total: do not add the two.

### Catch-all domains

A catch-all domain accepts every address, so most checkers stop there. SMTPing still gives many of these addresses a clear answer, valid or invalid: we call them catch-all resolved. The ones that stay `catchall` could not be confirmed.

```php
$r = $smtping->verify('jane@example.com');
if (isset($r['catchAllDomain'])) {
    echo $r['catchAllDomain'], ' ', var_export($r['catchAllResolved'] ?? null, true), PHP_EOL; // yes true
}
```

- `catchAllDomain`: `yes`, `no` or `unknown`. The domain's mail server accepts every address.
- `catchAllResolved`: true when the domain is catch-all and the address still got a clear verdict, valid or invalid. Otherwise false.
- `summary.catchAllResolvedValid` and `summary.catchAllResolvedInvalid`: how many addresses of a bulk job are catch-all resolved. They are already part of the valid and invalid counts: do not add them to a total.

All of them are missing or `null` for old results, and the two counts also while a list runs. That means "not known", not "no" and not 0.

## Verify a list

```php
$job  = $smtping->bulk->create($emails);          // ['jobId' => ..., 'status' => ...]
$rows = $smtping->bulk->wait($job['jobId'], [
    'onProgress' => fn ($s) => print(($s['processedEmails'] ?? 0) . PHP_EOL),
]);

// or in one call
$rows = $smtping->bulk->run($emails);
$sendable = array_filter($rows, fn ($r) => $r['band'] === 'safe');
```

Check a job later with `$smtping->bulk->get($jobId)` and `$smtping->bulk->results($jobId)`. For a handful of addresses, `$smtping->verifyMany([...])` calls the single endpoint for each.

## Bulk progress / list jobs

Find a running list without its job id, then see how far along it is:

```php
$page = $smtping->listBulkJobs('running');   // or $smtping->bulk->list('running', 1, 20)
foreach ($page['items'] as $job) {
    echo $job['jobId'], ' ', $job['source'], ': ', $job['processedEmails'], ' of ', $job['totalEmails'] ?? '?',
        ' done, ', $job['remainingEmails'] ?? '?', ' left', PHP_EOL;
}

$s = $smtping->bulk->get($page['items'][0]['jobId']);
echo $s['progress'], ' ', $s['summary']['valid'];   // counts so far while the job runs
```

`status` is `'running'`, `'preparing'`, `'succeeded'` or `'failed'`; pass `null` to list every job. `'queued'` is still accepted as an old name for `'preparing'`, but it is deprecated. Jobs come newest first, from every source (dashboard, API, integrations). The page holds `page`, `pageSize`, `totalCount`, `totalPages` and `items`. A job's `status` is `Preparing` (waiting to start), `Paused`, `Processing`, `Succeeded` or `Failed`. `queuePosition` is set only while the job is Preparing (1 = next to start). For a failed job, `errorMessage` is a plain sentence you can show to your customer. Items have no `summary`: call `bulk->get()` for it.

## Cancel a bulk job

```php
$r = $smtping->cancelBulkJob($jobId);   // or $smtping->bulk->cancel($jobId)
echo $r['status'], ' ', var_export($r['cancelled'], true), ' ', $r['message'];
```

What is spent stays spent. A job that never started closes at once with no charge. A running job delivers the addresses already checked (charged) and returns the rest as unknown (free). Calling it again gives the same answer. A job that has already finished throws `SmtpingException` with status 409 (`code` `already_finished` in the body). A team member without the admin role gets `AuthenticationException` (a `SmtpingException`) with status 403 (`code` `team_role_forbidden` in the body). `bulk->get()` and each item of `listBulkJobs()` carry `cancelled` (`false` for a job that finished in full).

## Threat list checks

```php
$smtping->check('spamtrap', 'jane@example.com');
// also: 'disposable', 'spambot', 'complainer'
```

## Offline check

Lists and earlier verdicts only, no SMTP connection.

```php
$r = $smtping->verifyOffline('jane@example.com');
// $r['status']: 'reject', an earlier verdict ('valid', 'invalid', 'catchall', ...) or 'unknown'
// $r['reasons']: why it is rejected, e.g. ['disposable', 'role']; $r['source']: 'lists', 'history' or null
```

Credits: 1 for a reject or an earlier verdict, 0 for unknown (1 available credit is required).

## Catch-all check

```php
$r = $smtping->checkCatchall('example.com');   // or an address: only its domain is checked
// $r['result']: 'catchall', 'not_catchall' or 'unknown'; $r['matched'] is true only for 'catchall'
```

Credits: 1 for a new answer, 0 when cached or unknown.

## Credits

```php
echo $smtping->credits()['remaining'];
```

## Errors

```php
use Smtping\Exception\InsufficientCreditsException;
use Smtping\Exception\SmtpingException;

try {
    $smtping->verify('jane@example.com');
} catch (InsufficientCreditsException $e) {
    // top up
} catch (SmtpingException $e) {
    echo $e->status, ' ', $e->getMessage();
}
```

Classes in `Smtping\Exception`: `SmtpingException` (base, with `status` and `body`), `AuthenticationException`, `InsufficientCreditsException`, `RateLimitException`, `ValidationException`, `JobFailedException`, `TimeoutException`.

## Options

```php
new Smtping\Client($apiKey, [
    'baseUrl'    => 'https://api.smtping.com/api/v1',
    'timeout'    => 60,  // seconds per request
    'maxRetries' => 3,   // 429 and 503; for reads also network errors and every 5xx
]);
```

## Links

- [API documentation](https://smtping.com/docs)
- [Pricing](https://smtping.com/pricing)
- Support: support@smtping.com

MIT License
