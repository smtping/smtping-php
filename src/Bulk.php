<?php

declare(strict_types=1);

namespace Smtping;

use Smtping\Exception\JobFailedException;
use Smtping\Exception\TimeoutException;
use Smtping\Exception\ValidationException;

final class Bulk
{
    public function __construct(private Client $client)
    {
    }

    /**
     * @param string[] $emails
     * @return array<string, mixed> Contains jobId and status.
     */
    public function create(array $emails): array
    {
        $list = [];
        foreach ($emails as $e) {
            $e = strtolower(trim((string) $e));
            if (Client::isEmail($e)) {
                $list[$e] = true;
            }
        }
        $list = array_keys($list);
        if (!$list) {
            throw new ValidationException('No valid email address in the list');
        }
        if (count($list) > Client::BULK_MAX) {
            throw new ValidationException(sprintf('A bulk job accepts up to %d addresses', Client::BULK_MAX));
        }
        $job = $this->client->request('POST', '/verify/bulk', ['emails' => $list]) ?? [];
        $job['totalEmails'] ??= count($list);
        return $job;
    }

    /**
     * Status of one job. While the job runs, summary holds the counts so far; once Succeeded, the final counts.
     * status is Preparing (waiting to start), Paused, Processing, Succeeded or Failed.
     * queuePosition is set only while Preparing (1 = next to start). source is an open string.
     *
     * @return array{
     *     jobId: string,
     *     status?: string,
     *     progress?: int,
     *     processedEmails?: int,
     *     totalEmails?: int|null,
     *     remainingEmails?: int|null,
     *     queuePosition?: int|null,
     *     source?: string,
     *     fileName?: string|null,
     *     summary?: array<string, mixed>|null,
     *     createdAt?: string,
     *     startedAt?: string|null,
     *     finishedAt?: string|null,
     *     errorMessage?: string|null,
     *     cancelled: bool
     * }
     * cancelled is true once a cancel took effect (false when the API leaves it out).
     */
    public function get(string $jobId): array
    {
        $r = $this->client->request('GET', '/verify/bulk/' . rawurlencode($jobId)) ?? [];
        return ['jobId' => $jobId] + $r + ['cancelled' => false];
    }

    /**
     * Cancels a job. What is spent stays spent. A job that never started closes at once with no charge.
     * A running job stops at its next stop point: the addresses already checked are delivered (and charged),
     * the rest come back as unknown (free). Calling it again returns the same answer.
     * A finished job throws SmtpingException with status 409 (body has code "already_finished").
     * A team member without the admin role gets AuthenticationException (a SmtpingException) with status 403
     * (body has code "team_role_forbidden").
     *
     * @return array{jobId: string, status: string, cancelled: bool, message: string}
     */
    public function cancel(string $jobId): array
    {
        $id = trim($jobId);
        if ($id === '') {
            throw new ValidationException('Job id is required');
        }
        $r = $this->client->request('POST', '/verify/bulk/' . rawurlencode($id) . '/cancel') ?? [];
        return ['jobId' => $id] + $r + ['cancelled' => false];
    }

    /**
     * Lists the account's jobs, newest first, from every source (dashboard, API, integrations).
     * Items carry the same fields as get() except summary.
     *
     * @param string|null $status 'running', 'preparing', 'succeeded' or 'failed'; null for every job ('queued' still works, deprecated)
     * @param int $page 1-based
     * @param int $pageSize 1 to 100
     * @return array{
     *     page: int,
     *     pageSize: int,
     *     totalCount: int,
     *     totalPages: int,
     *     items: array<int, array{
     *         jobId: string,
     *         status: string,
     *         progress: int,
     *         processedEmails: int,
     *         totalEmails: int|null,
     *         remainingEmails: int|null,
     *         queuePosition: int|null,
     *         source: string,
     *         fileName: string|null,
     *         createdAt: string,
     *         startedAt: string|null,
     *         finishedAt: string|null,
     *         errorMessage: string|null,
     *         cancelled: bool
     *     }>
     * }
     */
    public function list(?string $status = null, int $page = 1, int $pageSize = 20): array
    {
        $query = [];
        $status = $status === null ? '' : trim($status);
        if ($status !== '') {
            $query['status'] = $status;
        }
        $query['page'] = $page;
        $query['pageSize'] = $pageSize;
        $r = $this->client->request('GET', '/verify/bulk?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986)) ?? [];
        if (isset($r['items']) && is_array($r['items'])) {
            foreach ($r['items'] as $i => $item) {
                if (is_array($item)) {
                    $r['items'][$i] = $item + ['cancelled' => false];
                }
            }
        }
        return $r;
    }

    /** @return array<int, array<string, mixed>> */
    public function results(string $jobId): array
    {
        $r = $this->client->request('GET', '/verify/bulk/' . rawurlencode($jobId) . '/result');
        $rows = is_array($r) && array_is_list($r) ? $r : ($r['results'] ?? []);
        return array_map([Client::class, 'withBand'], $rows);
    }

    /**
     * Polls until the job finishes and returns its results.
     *
     * @param array{timeout?:int, interval?:int, onProgress?:callable} $options timeout and interval in seconds
     * @return array<int, array<string, mixed>>
     */
    public function wait(string $jobId, array $options = []): array
    {
        $deadline = time() + ($options['timeout'] ?? 1800);
        $delay = (float) ($options['interval'] ?? 5);
        $onProgress = $options['onProgress'] ?? null;
        while (true) {
            $st = $this->get($jobId);
            if ($onProgress) {
                $onProgress($st);
            }
            $status = $st['status'] ?? '';
            if ($status === 'Succeeded') {
                return $this->results($jobId);
            }
            if ($status === 'Failed' || $status === 'Cancelled') {
                $msg = sprintf('Job %s %s', $jobId, strtolower($status));
                if (!empty($st['errorMessage'])) {
                    $msg .= ': ' . $st['errorMessage'];
                }
                throw new JobFailedException($msg, $st);
            }
            if (time() + $delay > $deadline) {
                throw new TimeoutException(sprintf('Job %s still running after %d s', $jobId, $options['timeout'] ?? 1800));
            }
            usleep((int) ($delay * 1000000));
            $delay = min($delay * 1.5, 30);
        }
    }

    /**
     * Creates a job and waits for its results.
     *
     * @param string[] $emails
     * @param array{timeout?:int, interval?:int, onProgress?:callable} $options
     * @return array<int, array<string, mixed>>
     */
    public function run(array $emails, array $options = []): array
    {
        return $this->wait($this->create($emails)['jobId'], $options);
    }
}
