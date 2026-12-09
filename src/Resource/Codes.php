<?php

declare(strict_types=1);

namespace Honkio\Resource;

use Honkio\Http\HttpClient;

final class Codes
{
    public function __construct(private readonly HttpClient $http)
    {
    }

    /**
     * Send a sign-in code you were given (an identity provider's multi-factor
     * text, say) from one of your local numbers. $params: `to` and `body`. The
     * body must be nothing but a code: 4 to 10 digits, no link, at most 2
     * segments; anything else is CODE_MESSAGE_INVALID with
     * `details['reason']`. No consent record is needed and the body is never
     * stored. Needs a key with the Sign-in codes product and a verified
     * business. Takes no idempotency key and is never retried: after a network
     * error or CARRIER_TIMEOUT the code may or may not have been sent, so look
     * for it before sending again: in the dashboard's message list, or with
     * messages->list on a key that can read messages (a key with only the
     * Sign-in codes product cannot).
     *
     * @param array<string, mixed> $params
     * @return array<mixed>
     */
    public function send(array $params): array
    {
        return $this->http->callArray('POST', '/v1/codes', [], [], $params);
    }
}
