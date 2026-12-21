<?php

declare(strict_types=1);

namespace Honkio\Resource;

use Honkio\Http\HttpClient;

/**
 * Secure messages: text and files stored encrypted at rest in Canada, read by
 * one recipient on a HonkIO page after a one-time code.
 */
final class SecureMessages
{
    public function __construct(private readonly HttpClient $http)
    {
    }

    /**
     * Send one secure message to one recipient (a flat price on a live key, see pricing, refunded if the notice
     * cannot be delivered). `to` is a Canadian mobile number (the notice goes by text) or an email
     * address (by email); `from` is your own active number or an address on a verified domain;
     * `body` is plain text, up to 50,000 characters. Other fields: `attachments` (up to 10 files,
     * 25 MB in all, shaped as for an email: `filename` and one of `content`, `content_base64` or
     * `path`; each checked for malware before anything is stored or charged: 422
     * ATTACHMENT_MALWARE_DETECTED or SECURE_MESSAGE_FILE_TYPE_REFUSED, 503 ATTACHMENT_SCAN_UNAVAILABLE,
     * retried), `expires_in` (seconds, 300 to 2,592,000) or `expires_at` (not both; the default is
     * 30 days), `secret` (`['prompt' => ..., 'answer' => ...]`, the prompt one line of up to 200
     * characters with no web or email address, IP address or domain name and no control or
     * text-direction characters), `code_to` (a mobile number other than `to` needs consent on file),
     * `code_from`, `reference` (up to 40 characters on one line: letters, including the accented
     * letters GSM-7 has such as é and à, digits, spaces and # - _ ' , ( ) only, so it can never carry
     * a link; never content), `language` (`en` or `fr`) and `metadata`. With a test key nothing is sent or charged and the answer carries `link`
     * and `test_code`; a test message shows "Test sender", expires within 1 hour, carries at most
     * 1 MB of files, and an account can make 100 in any 24 hours.
     * The same Idempotency-Key returns the first message.
     *
     * @param array<string, mixed> $params
     * @return array<mixed>
     */
    public function send(array $params, ?string $idempotencyKey = null): array
    {
        return $this->http->callArray('POST', '/v1/secure-messages', [], [], $params, $idempotencyKey, false, ['metadata']);
    }

    /**
     * A page of secure messages in the key's mode, newest first: `status`, `channel`, `limit`,
     * `cursor`. `channel` is `sms` or `email`: only messages whose notice went by text or by email.
     * Never content or file names.
     *
     * @param array<string, mixed> $query
     * @return array<mixed>
     */
    public function list(array $query = []): array
    {
        return $this->http->callArray('GET', '/v1/secure-messages', [], $query);
    }

    /**
     * Status, counters, times and the event timeline: never the content or file names.
     * `can_read_content` says whether content() would answer this caller.
     *
     * @return array<mixed>
     */
    public function get(string $id): array
    {
        return $this->http->callArray('GET', '/v1/secure-messages/{id}', ['id' => $id]);
    }

    /**
     * Read what you sent, again: the text and the files' names, types and sizes, while it is
     * stored. The only call that returns file names. It needs the separate
     * `secure_message_content` permission: dashboard Owners, Admins and the member who sent the
     * message have it; an API key only if it was created with it; an agent (OAuth) connection
     * never (otherwise 403 FORBIDDEN).
     * Every read is audit-logged. 410 SECURE_MESSAGE_CONTENT_DELETED once it expired, was revoked
     * or failed.
     *
     * @return array<mixed>
     */
    public function content(string $id): array
    {
        return $this->http->callArray('GET', '/v1/secure-messages/{id}/content', ['id' => $id]);
    }

    /**
     * A new link and a fresh notice: the old link stops working and the code, try and download
     * counts start over. A lower price than a send on a live key (see pricing.get); at most 5 per
     * message; the expiry does not move. If its notice cannot be delivered the resend is refunded
     * and does not count toward the 5, and the message locks if an earlier notice was delivered or
     * opened, or fails with everything refunded if none was. Never retried automatically by the
     * SDK: each attempt is a paid resend. `delivered_at`, `opened_at` and `read_at` keep the first
     * time each happened; `status` goes back to `sent`. With a test key the answer carries the new
     * `link` and `test_code`.
     *
     * @return array<mixed>
     */
    public function resend(string $id): array
    {
        return $this->http->callArray('POST', '/v1/secure-messages/{id}/resend', ['id' => $id]);
    }

    /**
     * The link stops working and the content and files are deleted at once. No refund.
     *
     * @return array<mixed>
     */
    public function revoke(string $id): array
    {
        return $this->http->callArray('POST', '/v1/secure-messages/{id}/revoke', ['id' => $id]);
    }
}
