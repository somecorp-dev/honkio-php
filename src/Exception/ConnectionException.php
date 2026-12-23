<?php

declare(strict_types=1);

namespace Honkio\Exception;

/** No response arrived: DNS, connect, TLS or timeout. The request may or may not have reached the API, so retry a send only with an idempotency key. */
class ConnectionException extends \RuntimeException implements HonkioException
{
    /**
     * The Idempotency-Key a send carried, yours or the one the client made,
     * when the send may have gone through (no answer, a 409 or a 5xx). Pass
     * it on your next try of the same send so it can't go out or be charged
     * twice. Null otherwise.
     */
    public ?string $idempotencyKey = null;
}
