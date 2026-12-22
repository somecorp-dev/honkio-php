<?php

declare(strict_types=1);

namespace Honkio\Resource;

use Honkio\Http\Dates;
use Honkio\Http\HttpClient;

final class Messages
{
    public function __construct(private readonly HttpClient $http)
    {
    }

    /**
     * Send an SMS. The recipient needs consent on file.
     *
     * Returns the message plus `estimated_send_at`: an ISO 8601 estimate of
     * when the carrier will start sending it, from the segments already waiting
     * on the sending number; null in test mode and on a retry that returned
     * an earlier send.
     *
     * Pass `scheduled_at` (1 minute to 30 days ahead) to send it later: the
     * message comes back with status `SCHEDULED` and is charged now. Move it
     * with {@see update()} or cancel it (refunded) with {@see cancel()}.
     * `expires_at` (only with `scheduled_at`, 1 minute to 24 hours after it;
     * default `scheduled_at` plus 24 hours) is the latest it may go out: one
     * that cannot fails with `SCHEDULED_SEND_EXPIRED` and is refunded.
     *
     * In place of `body`, `template` (a template's id or alias), `variables`
     * and `language` (`en` or `fr`) send that template's SMS part, rendered:
     * a live key the published version, a test key the draft. A language
     * without an SMS part uses the default language's; a template with no
     * SMS part answers `TEMPLATE_CHANNEL_MISSING`.
     *
     * `pictures` sends a picture message (MMS): 1 to 5
     * `['content' => base64_encode($bytes)]`, each a JPEG, PNG or GIF, up to
     * 10 MB each and 20 MB together. `body` is then an optional caption, and
     * the price is flat. The API shrinks them to fit 600 KB, except a GIF,
     * which must fit as it is (`PICTURE_REFUSED`). Picture messages must be on
     * for the account and the number ({@see PictureMessages}), else
     * `PICTURE_MESSAGES_OFF`.
     *
     * @param array<string, mixed> $params
     * @return array<mixed>
     */
    public function send(array $params, ?string $idempotencyKey = null): array
    {
        return $this->http->callArray('POST', '/v1/messages', [], [], $params, $idempotencyKey, false, ['variables']);
    }

    /**
     * One message by id.
     *
     * @return array<mixed>
     */
    public function get(string $id): array
    {
        return $this->http->callArray('GET', '/v1/messages/{id}', ['id' => $id]);
    }

    /**
     * A page of messages, newest first. `date_from` and `date_to` are dates:
     * a string `YYYY-MM-DD`, or a DateTimeInterface (sent as its UTC date).
     *
     * @param array<string, mixed> $query
     * @return array<mixed>
     */
    public function list(array $query = []): array
    {
        return $this->http->callArray('GET', '/v1/messages', [], Dates::dateOnly($query, ['date_from', 'date_to']));
    }

    /**
     * Reschedule a scheduled message: `['scheduled_at' => ..., 'expires_at' => ...]`.
     * `expires_at` is optional: null resets it to `scheduled_at` plus 24 hours;
     * left out, a stored one is kept while it still fits the new `scheduled_at`.
     *
     * @param array<string, mixed> $params
     * @return array<mixed>
     */
    public function update(string $id, array $params): array
    {
        return $this->http->callArray('PATCH', '/v1/messages/{id}', ['id' => $id], [], $params);
    }

    /**
     * Cancel a scheduled message. The charge is refunded. Returns null.
     */
    public function cancel(string $id): null
    {
        return $this->http->callNull('DELETE', '/v1/messages/{id}', ['id' => $id]);
    }

    /**
     * One picture of a message, sent or received, as a string of bytes.
     * `$position` counts from 0. `NOT_FOUND` once the picture was deleted.
     */
    public function picture(string $id, int $position): string
    {
        return $this->http->callRaw('GET', '/v1/messages/{id}/pictures/{position}', ['id' => $id, 'position' => (string) $position]);
    }
}
