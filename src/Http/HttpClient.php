<?php

declare(strict_types=1);

namespace Honkio\Http;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Honkio\Exception\ApiException;
use Honkio\Exception\ConnectionException;
use Honkio\Exception\InvalidArgumentException;
use Honkio\Honkio;

/**
 * The one place a request is built and sent. A refusal that waiting fixes,
 * or a connection error on a request that is safe to repeat, is retried up
 * to $maxRetries times; a send to a keyed route always carries an
 * Idempotency-Key, so a retry can never send or charge twice.
 */
final class HttpClient
{
    public const DEFAULT_MAX_RETRIES = 2;
    public const DEFAULT_MAX_RETRY_DELAY = 60.0;

    /**
     * The routes that honour Idempotency-Key (api/src/routes/messages,
     * emails, push, notify and schedules' create). A call without a key gets a generated one, kept across its retries.
     */
    private const KEYED_ROUTES = ['POST /v1/messages', 'POST /v1/emails', 'POST /v1/emails/batch', 'POST /v1/push', 'POST /v1/notify', 'POST /v1/secure-messages', 'POST /v1/schedules'];

    /**
     * Never retried: a sign-in code that arrives a minute late is useless, so the caller hears the first answer at once;
     * and each secure message resend is a paid resend that uses one of the five, so a carrier blip is answered rather
     * than repeated.
     */
    private const NEVER_RETRIED = ['POST /v1/codes', 'POST /v1/secure-messages/{id}/resend'];

    /**
     * Nothing was sent or charged, and waiting is the fix: safe to retry on any route.
     * ATTACHMENT_SCAN_UNAVAILABLE: the malware check on an email's or a secure message's files, or a text's
     * pictures, could not run (Retry-After: 60).
     */
    private const RETRY_ALWAYS = ['NUMBER_RATE_LIMITED', 'CARRIER_UNAVAILABLE', 'CARRIER_THROTTLED', 'ATTACHMENT_SCAN_UNAVAILABLE'];

    /**
     * The first attempt with this key is still being processed (it outlasted
     * our timeout): the repeat waits for its result. Not CONFLICT, a code used
     * for many things, nor IDEMPOTENCY_KEY_REUSED, which never changes.
     */
    private const IN_PROGRESS = ['EMAIL_IDEMPOTENCY_IN_PROGRESS', 'PUSH_IDEMPOTENCY_IN_PROGRESS'];

    /** @var \Closure(float): void */
    private readonly \Closure $sleep;

    /**
     * @param int $maxRetries retries after the first attempt; 0 turns retrying off
     * @param float $maxRetryDelay seconds; a longer wait is not waited out and the error is thrown
     * @param (\Closure(float): void)|null $sleep how to wait, in seconds; tests pass one that does not
     *
     * @throws InvalidArgumentException for a negative $maxRetries or $maxRetryDelay
     */
    public function __construct(
        #[\SensitiveParameter] private readonly string $apiKey,
        private readonly string $baseUrl,
        private readonly ClientInterface $client,
        private readonly float $timeout = 30.0,
        private readonly int $maxRetries = self::DEFAULT_MAX_RETRIES,
        private readonly float $maxRetryDelay = self::DEFAULT_MAX_RETRY_DELAY,
        ?\Closure $sleep = null,
    ) {
        if ($maxRetries < 0) {
            throw new InvalidArgumentException('max_retries must be 0 or more.');
        }
        if ($maxRetryDelay < 0 || !is_finite($maxRetryDelay)) {
            throw new InvalidArgumentException('max_retry_delay must be a number of seconds, 0 or more.');
        }
        $this->sleep = $sleep ?? static function (float $seconds): void {
            usleep((int) round($seconds * 1_000_000));
        };
    }

    /**
     * Sends one JSON request and returns the decoded response (null for an empty one).
     *
     * @param array<string, string> $pathParams
     * @param array<string, mixed> $query
     * @param array<mixed>|null $body null sends no body
     * @param list<string> $objectKeys keys whose value is a caller-owned map (the email `variables` and `headers`): an empty one is sent as {}, not []
     *
     * @throws ApiException
     * @throws ConnectionException
     * @throws InvalidArgumentException
     */
    public function call(
        string $method,
        string $template,
        array $pathParams = [],
        array $query = [],
        ?array $body = null,
        ?string $idempotencyKey = null,
        bool $bodyIsList = false,
        array $objectKeys = [],
    ): mixed {
        return $this->execute($method, $template, $pathParams, $query, $body, $idempotencyKey, $bodyIsList, $objectKeys)[1];
    }

    /**
     * var_dump, print_r and debug_zval_dump show the base URL, never the key.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'apiKey' => '[redacted]',
            'baseUrl' => $this->baseUrl,
            'timeout' => $this->timeout,
            'maxRetries' => $this->maxRetries,
            'maxRetryDelay' => $this->maxRetryDelay,
        ];
    }

    /**
     * @param array<string, string> $pathParams
     * @param array<string, mixed> $query
     * @param array<mixed>|null $body
     * @param list<string> $objectKeys
     * @param array<string, string> $extraHeaders
     * @return array{int, mixed} the HTTP status and the decoded response
     */
    private function execute(
        string $method,
        string $template,
        array $pathParams,
        array $query,
        ?array $body,
        ?string $idempotencyKey,
        bool $bodyIsList,
        array $objectKeys = [],
        array $extraHeaders = [],
    ): array {
        // Extra headers (X-Step-Up-Token) never replace the ones set here.
        $headers = [
            ...$extraHeaders,
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Accept' => 'application/json',
            'User-Agent' => 'honkio-php/' . Honkio::VERSION,
        ];
        $options = ['headers' => $headers];
        if ($body !== null) {
            $options['headers']['Content-Type'] = 'application/json';
            $normalized = self::normalize($body, $objectKeys);
            // The API expects objects: an empty map is {} (a batch body is a list by design).
            if ($normalized === [] && !$bodyIsList) {
                $normalized = new \stdClass();
            }
            try {
                $options['body'] = json_encode($normalized, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            } catch (\JsonException $e) {
                throw new InvalidArgumentException('The request body is not valid UTF-8; nothing was sent.', 0, $e);
            }
        }
        // The caller's key wins; otherwise one per call, the same on every retry.
        if (($idempotencyKey === null || $idempotencyKey === '') && in_array("$method $template", self::KEYED_ROUTES, true)) {
            $idempotencyKey = self::uuid4();
        }
        if ($idempotencyKey !== null && $idempotencyKey !== '') {
            $options['headers']['Idempotency-Key'] = $idempotencyKey;
        }

        $safeToRepeat = $method === 'GET' || isset($options['headers']['Idempotency-Key']);

        return $this->sendWithRetries(
            $method,
            $this->url($template, $pathParams, $query),
            $options,
            $safeToRepeat,
            static fn (int $status, string $text): array => [$status, ResponseParser::parse($status, $text)],
            !in_array("$method $template", self::NEVER_RETRIED, true),
        );
    }

    /**
     * call() for routes that answer with a JSON object or list.
     *
     * @param array<string, string> $pathParams
     * @param array<string, mixed> $query
     * @param array<mixed>|null $body
     * @param list<string> $objectKeys see call()
     * @param array<string, string> $headers extra request headers, such as X-Step-Up-Token; they never replace Authorization
     * @return array<mixed>
     *
     * @throws ApiException
     * @throws ConnectionException
     * @throws InvalidArgumentException
     */
    public function callArray(
        string $method,
        string $template,
        array $pathParams = [],
        array $query = [],
        ?array $body = null,
        ?string $idempotencyKey = null,
        bool $bodyIsList = false,
        array $objectKeys = [],
        array $headers = [],
    ): array {
        [$status, $result] = $this->execute($method, $template, $pathParams, $query, $body, $idempotencyKey, $bodyIsList, $objectKeys, $headers);
        if (!is_array($result)) {
            throw ApiException::create('application_error', 'The API answered with JSON that is not an object or a list.', $status);
        }

        return $result;
    }

    /**
     * call() for a route whose body may be JSON null (business verification before a profile exists).
     *
     * @param array<string, string> $pathParams
     * @return array<mixed>|null
     *
     * @throws ApiException
     * @throws ConnectionException
     * @throws InvalidArgumentException
     */
    public function callNullableArray(string $method, string $template, array $pathParams = []): ?array
    {
        [$status, $result] = $this->execute($method, $template, $pathParams, [], null, null, false);
        if ($result !== null && !is_array($result)) {
            throw ApiException::create('application_error', 'The API answered with JSON that is not an object or a list.', $status);
        }

        return $result;
    }

    /**
     * call() for deletes: the API answers 204 with no body, and the result is null.
     *
     * @param array<string, string> $pathParams
     *
     * @throws ApiException
     * @throws ConnectionException
     * @throws InvalidArgumentException
     */
    public function callNull(string $method, string $template, array $pathParams = []): null
    {
        $this->call($method, $template, $pathParams);

        return null;
    }

    /**
     * Like call(), but for a binary body (raw MIME, an attachment): returns it
     * as a string. A non-2xx status is still the API's JSON error envelope.
     *
     * @param array<string, string> $pathParams
     *
     * @throws ApiException
     * @throws ConnectionException
     * @throws InvalidArgumentException
     */
    public function callRaw(string $method, string $template, array $pathParams = []): string
    {
        $options = ['headers' => [
            'Authorization' => 'Bearer ' . $this->apiKey,
            'User-Agent' => 'honkio-php/' . Honkio::VERSION,
        ]];

        return $this->sendWithRetries(
            $method,
            $this->url($template, $pathParams, []),
            $options,
            $method === 'GET',
            static function (int $status, string $text): string {
                if ($status >= 200 && $status < 300) {
                    return $text;
                }

                ResponseParser::parse($status, $text);
                // parse() always throws for a non-2xx status.
                throw ApiException::create('application_error', "HTTP $status", $status);
            },
        );
    }

    /**
     * Like callArray(), but the request body is multipart/form-data with one
     * file part (an image upload) instead of JSON. A PUT replaces the same
     * thing each time, so it is safe to repeat after a connection error.
     *
     * @param array<string, string> $pathParams
     * @return array<mixed>
     *
     * @throws ApiException
     * @throws ConnectionException
     * @throws InvalidArgumentException
     */
    public function callMultipartFile(
        string $method,
        string $template,
        array $pathParams,
        string $field,
        string $contents,
        string $contentType,
        string $filename,
    ): array {
        if ($contents === '') {
            throw new InvalidArgumentException('The file is empty; nothing was sent.');
        }
        if (preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+\z#i', $contentType) !== 1) {
            throw new InvalidArgumentException('The content type must be a MIME type such as image/png; nothing was sent.');
        }
        if ($filename === '' || preg_match('/["\\\\\r\n]/', $filename) === 1) {
            throw new InvalidArgumentException('The file name must not be empty or contain quotes, backslashes or line breaks; nothing was sent.');
        }
        $options = [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->apiKey,
                'Accept' => 'application/json',
                'User-Agent' => 'honkio-php/' . Honkio::VERSION,
            ],
            // Guzzle builds the body and its Content-Type (with the boundary) from this.
            'multipart' => [[
                'name' => $field,
                'contents' => $contents,
                'filename' => $filename,
                'headers' => ['Content-Type' => $contentType],
            ]],
        ];

        return $this->sendWithRetries(
            $method,
            $this->url($template, $pathParams, []),
            $options,
            $method === 'PUT',
            static function (int $status, string $text): array {
                $result = ResponseParser::parse($status, $text);
                if (!is_array($result)) {
                    throw ApiException::create('application_error', 'The API answered with JSON that is not an object or a list.', $status);
                }

                return $result;
            },
        );
    }

    /**
     * Sends until $parse returns, the error is not worth retrying, the retries
     * run out or the wait would be longer than allowed; then the last error is
     * thrown as it is.
     *
     * @template T
     * @param array<string, mixed> $options
     * @param callable(int, string): T $parse
     * @return T
     *
     * @throws ApiException
     * @throws ConnectionException
     */
    private function sendWithRetries(string $method, string $url, array $options, bool $safeToRepeat, callable $parse, bool $retry = true): mixed
    {
        // while (true), not for (;;): PHPStan 1.x (the lowest supported)
        // only reads the first as never falling through to a missing return.
        $attempt = 0;
        while (true) {
            $retryAfter = null;
            try {
                [$status, $text, $retryAfter] = $this->send($method, $url, $options);

                return $parse($status, $text);
            } catch (ApiException|ConnectionException $e) {
                $wait = $retry ? $this->retryWait($e, $safeToRepeat, $attempt, $retryAfter) : null;
                if ($wait === null) {
                    // No answer, a conflict with an earlier attempt, or a server error: the send may have gone through.
                    if ($e instanceof ConnectionException || $e->statusCode === 409 || $e->statusCode >= 500) {
                        $e->idempotencyKey = $options['headers']['Idempotency-Key'] ?? null;
                    }
                    throw $e;
                }
            }
            ($this->sleep)($wait);
            $attempt++;
        }
    }

    /**
     * Seconds to wait before retrying, or null to throw. RATE_LIMITED is also
     * a route's own limit (one verify start per recipient a minute), where a
     * repeat sends again, and a connection or gateway error (a 502, 503 or 504
     * with no HonkIO code) may have reached the API: these are retried only
     * when repeating is harmless, a GET or a request with an idempotency key. CARRIER_TIMEOUT is never retried: the message
     * may have gone out.
     */
    private function retryWait(ApiException|ConnectionException $e, bool $safeToRepeat, int $attempt, ?string $retryAfter): ?float
    {
        if ($attempt >= $this->maxRetries) {
            return null;
        }
        $retry = $e instanceof ConnectionException
            ? $safeToRepeat
            : in_array($e->errorCode, self::RETRY_ALWAYS, true) || ($safeToRepeat && (
                $e->errorCode === 'RATE_LIMITED'
                || in_array($e->errorCode, self::IN_PROGRESS, true)
                || ($e->errorCode === 'application_error' && in_array($e->statusCode, [502, 503, 504], true))
            ));
        if (!$retry) {
            return null;
        }
        $wait = self::retryDelay($retryAfter, $e instanceof ApiException ? $e->details : null, $attempt);

        return $wait > $this->maxRetryDelay ? null : $wait;
    }

    /**
     * Retry-After (seconds, or an HTTP date), else details.retry_after_seconds,
     * else exponential backoff with jitter.
     *
     * @param (callable(): float)|null $random a number from 0 to 1
     * @param float|null $now the current Unix time; defaults to microtime(true)
     */
    public static function retryDelay(?string $retryAfter, mixed $details, int $attempt, ?callable $random = null, ?float $now = null): float
    {
        $header = self::retryAfterSeconds($retryAfter, $now ?? microtime(true));
        if ($header !== null) {
            return $header;
        }
        $given = is_array($details) ? ($details['retry_after_seconds'] ?? null) : null;
        if ((is_int($given) || is_float($given)) && $given >= 0 && is_finite((float) $given)) {
            return (float) $given;
        }
        $base = 0.5 * 2 ** $attempt;
        $r = $random !== null ? $random() : mt_rand() / mt_getrandmax();

        return $base / 2 + $r * ($base / 2);
    }

    /**
     * A Retry-After header in seconds: delta-seconds, or an HTTP date (the
     * time until it, 0 once it has passed). Null when it is neither.
     */
    private static function retryAfterSeconds(?string $retryAfter, float $now): ?float
    {
        $value = $retryAfter === null ? '' : trim($retryAfter);
        if ($value === '') {
            return null;
        }
        if (is_numeric($value)) {
            $seconds = (float) $value;

            return $seconds >= 0 && is_finite($seconds) ? $seconds : null;
        }
        // IMF-fixdate (what servers send), then the two obsolete forms HTTP still
        // accepts; asctime pads a one-digit day with a second space.
        $value = (string) preg_replace('/\s+/', ' ', $value);
        foreach (['D, d M Y H:i:s \G\M\T', 'l, d-M-y H:i:s \G\M\T', 'D M j H:i:s Y'] as $format) {
            $at = \DateTimeImmutable::createFromFormat('!' . $format, $value, new \DateTimeZone('UTC'));
            if ($at !== false) {
                return max(0.0, $at->getTimestamp() - $now);
            }
        }

        return null;
    }

    private static function uuid4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /**
     * @param array<string, mixed> $options
     * @return array{int, string, ?string} the status, the body and the Retry-After header
     */
    private function send(string $method, string $url, array $options): array
    {
        $options['http_errors'] = false;
        $options['timeout'] = $this->timeout;
        try {
            $response = $this->client->request($method, $url, $options);

            return [
                $response->getStatusCode(),
                (string) $response->getBody(),
                $response->hasHeader('Retry-After') ? $response->getHeaderLine('Retry-After') : null,
            ];
        } catch (GuzzleException $e) {
            throw new ConnectionException($e->getMessage(), 0, $e);
        }
    }

    /**
     * @param array<string, string> $pathParams
     * @param array<string, mixed> $query
     */
    private function url(string $template, array $pathParams, array $query): string
    {
        $url = $this->baseUrl . Path::fill($template, $pathParams);
        $pairs = [];
        foreach ($query as $key => $value) {
            if ($value === null) {
                continue;
            }
            if (is_array($value) && !array_is_list($value)) {
                throw new InvalidArgumentException("The query value for $key must be a scalar or a list, not a map; nothing was sent.");
            }
            foreach (is_array($value) ? $value : [$value] as $item) {
                $pairs[] = rawurlencode($key) . '=' . rawurlencode(self::queryValue($item));
            }
        }

        return $pairs === [] ? $url : $url . '?' . implode('&', $pairs);
    }

    private static function queryValue(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            $value instanceof \DateTimeInterface => self::iso($value),
            is_int($value), is_float($value), is_string($value) => (string) $value,
            $value instanceof \Stringable => (string) $value,
            default => throw new InvalidArgumentException('A query value must be a string, number, bool, DateTimeInterface or a list of them.'),
        };
    }

    private static function iso(\DateTimeInterface $date): string
    {
        return \DateTimeImmutable::createFromInterface($date)
            ->setTimezone(new \DateTimeZone('UTC'))
            ->format('Y-m-d\TH:i:s.v\Z');
    }

    /**
     * Turns datetimes into ISO 8601. Null values are kept and sent as JSON null
     * (the caller clears a nullable field by passing null, and leaves a field
     * alone by omitting the key). The values under $objectKeys are the caller's
     * own maps and stay as given; when empty they are objects.
     *
     * @param list<string> $objectKeys
     */
    private static function normalize(mixed $value, array $objectKeys): mixed
    {
        if ($value instanceof \DateTimeInterface) {
            return self::iso($value);
        }
        if (!is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(static fn (mixed $item): mixed => self::normalize($item, $objectKeys), $value);
        }
        $out = [];
        foreach ($value as $key => $item) {
            if (in_array($key, $objectKeys, true)) {
                // Always an object, even when empty.
                $out[$key] = $item === [] ? new \stdClass() : $item;
            } else {
                $out[$key] = self::normalize($item, $objectKeys);
            }
        }

        return $out;
    }
}
