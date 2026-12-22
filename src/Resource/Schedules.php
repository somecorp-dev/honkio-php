<?php

declare(strict_types=1);

namespace Honkio\Resource;

use Honkio\Http\HttpClient;

/**
 * Recurring sends (/v1/schedules): a cron or nth-weekday rule, in a time zone, that makes one
 * normal send at each occurrence. Each run is charged and checked like a send you make yourself,
 * under the key that created, last edited or resumed the schedule.
 */
final class Schedules
{
    /** Maps the caller owns (template variables, custom email headers, a push's data) stay as given. */
    private const OBJECT_KEYS = ['variables', 'headers', 'metadata', 'data'];

    public function __construct(private readonly HttpClient $http)
    {
    }

    /**
     * Create a recurring send. Fields: `name` (up to 200 characters), `rule` (exactly one of
     * `['cron' => '0 9 * * 1']` or `['nth_weekday' => ['weekday' => 'fri', 'nth' => -1, 'time' => '16:00']]`),
     * `timezone` (an IANA name), `target` (exactly one of `sms`, `email`, `push`, `notify` or
     * `group_sms`, holding the body that endpoint takes, without `scheduled_at` or `expires_at`;
     * `pictures` in `sms` or `group_sms` are checked and shrunk when the schedule is saved, `get()`
     * returns them and `list()` leaves them out),
     * and optionally `starts_at`, `ends_at` (ISO 8601 strings or DateTimeInterface; null for none)
     * and `max_runs`. Refusals throw as usual: INVALID_SCHEDULE_RULE, SCHEDULE_INTERVAL_TOO_SHORT,
     * SCHEDULE_LIMIT_REACHED, SCHEDULES_DISABLED (HonkIO support switched the account's schedules
     * off), or the target's own codes. Sent with an Idempotency-Key (yours, or
     * one generated per call and kept across retries): the same key returns the first schedule, so
     * a retry never makes a second one.
     *
     * @param array<string, mixed> $params
     * @return array<mixed>
     */
    public function create(array $params, ?string $idempotencyKey = null): array
    {
        return $this->http->callArray('POST', '/v1/schedules', [], [], $params, $idempotencyKey, false, self::OBJECT_KEYS);
    }

    /**
     * The next occurrences (up to 5, ISO 8601) a rule would produce, as `['next_runs' => [...]]`.
     * Takes `rule`, `timezone` and optionally `starts_at`, `ends_at`, `max_runs`. Creates nothing.
     *
     * @param array<string, mixed> $params
     * @return array<mixed>
     */
    public function preview(array $params): array
    {
        return $this->http->callArray('POST', '/v1/schedules/preview', [], [], $params);
    }

    /**
     * A page of schedules, newest first: `limit`, `cursor`, `status` (active, paused, ended),
     * `target_type` (sms, email, push, notify, group_sms).
     *
     * @param array<string, mixed> $query
     * @return array<mixed>
     */
    public function list(array $query = []): array
    {
        return $this->http->callArray('GET', '/v1/schedules', [], $query);
    }

    /**
     * One schedule with `next_runs` (up to 5) and its `last_run`.
     *
     * @return array<mixed>
     */
    public function get(string $id): array
    {
        return $this->http->callArray('GET', '/v1/schedules/{id}', ['id' => $id]);
    }

    /**
     * Change only the fields given (any of create's); null clears `starts_at`, `ends_at` or
     * `max_runs`, and `target` replaces the whole target. From then on the schedule runs as the key
     * that edited it. SCHEDULE_ENDED (409) when it has ended; SCHEDULES_DISABLED (403) when
     * HonkIO support has switched the account's schedules off and the change is to what or when
     * it sends (a rename still works).
     *
     * @param array<string, mixed> $params
     * @return array<mixed>
     */
    public function update(string $id, array $params): array
    {
        return $this->http->callArray('PATCH', '/v1/schedules/{id}', ['id' => $id], [], $params, null, false, self::OBJECT_KEYS);
    }

    /**
     * Pause it (`paused_reason` "user"); sends schedule.paused.
     *
     * @return array<mixed>
     */
    public function pause(string $id): array
    {
        return $this->http->callArray('POST', '/v1/schedules/{id}/pause', ['id' => $id]);
    }

    /**
     * Resume a paused schedule: the next run is the next occurrence after now. SCHEDULE_ENDED
     * (409) when it has ended; SCHEDULES_DISABLED (403) while HonkIO support has switched the
     * account's schedules off.
     *
     * @return array<mixed>
     */
    public function resume(string $id): array
    {
        return $this->http->callArray('POST', '/v1/schedules/{id}/resume', ['id' => $id]);
    }

    /**
     * Skip the next occurrence only (`skip_next` becomes true).
     *
     * @return array<mixed>
     */
    public function skip(string $id): array
    {
        return $this->http->callArray('POST', '/v1/schedules/{id}/skip', ['id' => $id]);
    }

    /** Delete the schedule. Runs already sent are not affected. Returns null. */
    public function delete(string $id): null
    {
        return $this->http->callNull('DELETE', '/v1/schedules/{id}', ['id' => $id]);
    }

    /**
     * A page of a schedule's runs, newest occurrence first: `limit`, `cursor`.
     *
     * @param array<string, mixed> $query
     * @return array<mixed>
     */
    public function runs(string $id, array $query = []): array
    {
        return $this->http->callArray('GET', '/v1/schedules/{id}/runs', ['id' => $id], $query);
    }
}
