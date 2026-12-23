<?php

declare(strict_types=1);

namespace Honkio\Tests;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Honkio\Exception\ApiException;
use Honkio\Exception\ConnectionException;
use Honkio\Exception\InternalServerException;
use Honkio\Exception\InvalidArgumentException;
use Honkio\Exception\RateLimitException;
use Honkio\Honkio;
use Honkio\Http\HttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RetryTest extends TestCase
{
    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

    /** @var list<float> */
    private array $waits = [];

    private function client(MockHttp $mock, int $maxRetries = 2, float $maxRetryDelay = 60.0): HttpClient
    {
        return new HttpClient('k', 'https://api.honkio.ca', $mock->client, 30.0, $maxRetries, $maxRetryDelay, function (float $seconds): void {
            $this->waits[] = $seconds;
        });
    }

    /** @param array<string, mixed>|null $details */
    private static function error(int $status, string $code, ?array $details = null, ?string $retryAfter = null): Response
    {
        $body = ['code' => $code, 'message' => $code, 'statusCode' => $status];
        if ($details !== null) {
            $body['details'] = $details;
        }
        $headers = ['Content-Type' => 'application/json'];
        if ($retryAfter !== null) {
            $headers['Retry-After'] = $retryAfter;
        }

        return new Response($status, $headers, json_encode($body, JSON_THROW_ON_ERROR));
    }

    private static function sent(): Response
    {
        return MockHttp::json(201, ['id' => 'msg_1']);
    }

    /** @return array<mixed> */
    private function send(HttpClient $client, ?string $idempotencyKey = null): array
    {
        return $client->callArray('POST', '/v1/messages', [], [], ['from' => '+14165550100', 'to' => '+16135550123', 'body' => 'Hi'], $idempotencyKey);
    }

    private static function connectError(): ConnectException
    {
        return new ConnectException('Connection reset by peer', new Request('GET', 'https://api.honkio.ca/'));
    }

    public function testCodesSendIsNeverRetried(): void
    {
        $mock = new MockHttp([self::error(429, 'NUMBER_RATE_LIMITED', ['retry_after_seconds' => 7], '7'), self::sent()]);

        $this->expectException(RateLimitException::class);
        try {
            $this->client($mock)->callArray('POST', '/v1/codes', [], [], ['to' => '+16135550123', 'body' => 'Your code is 482913']);
        } finally {
            $this->assertSame(1, $mock->count());
            $this->assertSame([], $this->waits);
        }
    }

    public function testSecureMessageResendIsNeverRetried(): void
    {
        // Each attempt is a paid resend: a carrier blip is answered at once, never repeated.
        $mock = new MockHttp([self::error(503, 'CARRIER_UNAVAILABLE'), self::sent()]);

        $this->expectException(\Honkio\Exception\HonkioException::class);
        try {
            $this->client($mock)->callArray('POST', '/v1/secure-messages/{id}/resend', ['id' => 'sm_1']);
        } finally {
            $this->assertSame(1, $mock->count());
            $this->assertSame([], $this->waits);
        }
    }

    public function testNumberRateLimitedWaitsOutRetryAfter(): void
    {
        $mock = new MockHttp([self::error(429, 'NUMBER_RATE_LIMITED', ['retry_after_seconds' => 7], '7'), self::sent()]);

        $this->assertSame(['id' => 'msg_1'], $this->send($this->client($mock)));
        $this->assertSame(2, $mock->count());
        $this->assertSame([7.0], $this->waits);
    }

    public function testCarrierThrottledIsRetried(): void
    {
        $mock = new MockHttp([self::error(503, 'CARRIER_THROTTLED', ['retry_after_seconds' => 2], '2'), self::sent()]);

        $this->assertSame(['id' => 'msg_1'], $this->send($this->client($mock)));
        $this->assertSame(2, $mock->count());
        $this->assertSame([2.0], $this->waits);
    }

    public function testAttachmentScanUnavailableIsRetriedAfterRetryAfterWithTheSameKey(): void
    {
        $mock = new MockHttp([self::error(503, 'ATTACHMENT_SCAN_UNAVAILABLE', ['message' => 'clamd unreachable'], '60'), self::sent()]);
        $result = $this->client($mock)->callArray('POST', '/v1/emails', [], [], ['from' => 'a@example.ca', 'to' => 'b@example.ca', 'subject' => 'Hi', 'text' => 'Hi', 'attachments' => []]);

        $this->assertSame(['id' => 'msg_1'], $result);
        $this->assertSame(2, $mock->count());
        $this->assertSame([60.0], $this->waits);
        $this->assertMatchesRegularExpression(self::UUID, $mock->request(0)->getHeaderLine('Idempotency-Key'));
        $this->assertSame($mock->request(0)->getHeaderLine('Idempotency-Key'), $mock->request(1)->getHeaderLine('Idempotency-Key'));
    }

    public function testDetailsRetryAfterSecondsWhenTheHeaderIsMissing(): void
    {
        $mock = new MockHttp([self::error(503, 'CARRIER_THROTTLED', ['retry_after_seconds' => 3]), self::sent()]);
        $this->send($this->client($mock));

        $this->assertSame([3.0], $this->waits);
    }

    public function testCarrierUnavailableBacksOffWithJitter(): void
    {
        $mock = new MockHttp([self::error(503, 'CARRIER_UNAVAILABLE'), self::error(503, 'CARRIER_UNAVAILABLE'), self::sent()]);

        $this->assertSame(['id' => 'msg_1'], $this->send($this->client($mock)));
        $this->assertCount(2, $this->waits);
        $this->assertGreaterThanOrEqual(0.25, $this->waits[0]);
        $this->assertLessThanOrEqual(0.5, $this->waits[0]);
        $this->assertGreaterThanOrEqual(0.5, $this->waits[1]);
        $this->assertLessThanOrEqual(1.0, $this->waits[1]);
    }

    public function testGivesUpAfterMaxRetriesWithTheUsualException(): void
    {
        $throttled = static fn () => self::error(503, 'CARRIER_THROTTLED', ['retry_after_seconds' => 1], '1');
        $mock = new MockHttp([$throttled(), $throttled(), $throttled(), self::sent()]);
        try {
            $this->send($this->client($mock));
            $this->fail('expected an exception');
        } catch (InternalServerException $e) {
            $this->assertSame('CARRIER_THROTTLED', $e->errorCode);
            $this->assertSame(503, $e->statusCode);
            $this->assertSame(['retry_after_seconds' => 1], $e->details);
        }
        $this->assertSame(3, $mock->count());
    }

    /** @return array<string, array{int, string}> */
    public static function neverRetried(): array
    {
        return [
            'CARRIER_TIMEOUT' => [503, 'CARRIER_TIMEOUT'],
            'DAILY_LIMIT_REACHED' => [429, 'DAILY_LIMIT_REACHED'],
            'RECIPIENT_RATE_LIMITED' => [429, 'RECIPIENT_RATE_LIMITED'],
            'NUMBER_QUEUE_FULL' => [429, 'NUMBER_QUEUE_FULL'],
            'SENDING_PAUSED' => [403, 'SENDING_PAUSED'],
            'ATTACHMENT_MALWARE_DETECTED' => [422, 'ATTACHMENT_MALWARE_DETECTED'],
            'EMAIL_ATTACHMENT_NOT_SCANNABLE' => [422, 'EMAIL_ATTACHMENT_NOT_SCANNABLE'],
            'SECURE_MESSAGE_FILE_TYPE_REFUSED' => [422, 'SECURE_MESSAGE_FILE_TYPE_REFUSED'],
        ];
    }

    #[DataProvider('neverRetried')]
    public function testNeverRetried(int $status, string $code): void
    {
        $mock = new MockHttp([self::error($status, $code, null, '1'), self::sent()]);
        try {
            $this->send($this->client($mock));
            $this->fail('expected an exception');
        } catch (ApiException $e) {
            $this->assertSame($code, $e->errorCode);
        }
        $this->assertSame(1, $mock->count());
        $this->assertSame([], $this->waits);
    }

    public function testAWaitAboveTheMaximumIsNotWaitedOut(): void
    {
        $mock = new MockHttp([self::error(429, 'NUMBER_RATE_LIMITED', ['retry_after_seconds' => 61], '61'), self::sent()]);
        try {
            $this->send($this->client($mock));
            $this->fail('expected an exception');
        } catch (RateLimitException $e) {
            $this->assertSame(['retry_after_seconds' => 61], $e->details);
        }
        $this->assertSame(1, $mock->count());
        $this->assertSame([], $this->waits);
    }

    public function testTheMaximumDelayIsConfigurable(): void
    {
        $mock = new MockHttp([self::error(429, 'NUMBER_RATE_LIMITED', null, '6'), self::sent()]);
        $this->expectException(RateLimitException::class);
        $this->send($this->client($mock, maxRetryDelay: 5.0));
    }

    public function testZeroRetriesTurnsRetryingOff(): void
    {
        $mock = new MockHttp([self::error(429, 'NUMBER_RATE_LIMITED', null, '1'), self::sent()]);
        try {
            $this->send($this->client($mock, maxRetries: 0));
            $this->fail('expected an exception');
        } catch (RateLimitException) {
        }
        $this->assertSame(1, $mock->count());
        $this->assertSame([], $this->waits);
    }

    public function testRetryOptionsReachTheClient(): void
    {
        // max_retries 0 through the Honkio options: one request, the error thrown.
        $mock = new MockHttp([self::error(503, 'CARRIER_UNAVAILABLE'), self::sent()]);
        $honkio = new Honkio('k', ['http_client' => $mock->client, 'max_retries' => 0]);
        try {
            $honkio->messages->send(['from' => '+14165550100', 'to' => '+16135550123', 'body' => 'Hi']);
            $this->fail('expected an exception');
        } catch (InternalServerException) {
        }
        $this->assertSame(1, $mock->count());
    }

    public function testNegativeRetryOptionsAreRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Honkio('k', ['max_retries' => -1]);
    }

    public function testRateLimitedIsRetriedOnlyWhenRepeatingIsHarmless(): void
    {
        $limited = static fn () => self::error(429, 'RATE_LIMITED', null, '1');
        $mock = new MockHttp([
            $limited(), self::sent(),                        // a keyed send
            $limited(), MockHttp::json(200, ['data' => []]), // a GET
            $limited(), self::sent(),                        // verify start: a repeat would send a second code
        ]);
        $client = $this->client($mock);

        $this->assertSame(['id' => 'msg_1'], $this->send($client));
        $this->assertSame(['data' => []], $client->callArray('GET', '/v1/messages'));
        try {
            $client->callArray('POST', '/v1/verify', [], [], ['to' => '+16135550123']);
            $this->fail('expected an exception');
        } catch (RateLimitException $e) {
            $this->assertSame('RATE_LIMITED', $e->errorCode);
        }
        $this->assertSame(5, $mock->count());
    }

    public function testRetryDelayPrefersTheHeaderThenDetailsThenBackoff(): void
    {
        $this->assertSame(4.0, HttpClient::retryDelay('4', ['retry_after_seconds' => 9], 0));
        $this->assertSame(9.0, HttpClient::retryDelay(null, ['retry_after_seconds' => 9], 0));
        $this->assertSame(2.0, HttpClient::retryDelay('soon', null, 2, static fn (): float => 1.0));
        $this->assertSame(1.0, HttpClient::retryDelay(null, null, 2, static fn (): float => 0.0));
    }

    public function testRetryDelayReadsAnHttpDateAsTheTimeUntilItNeverBelowZero(): void
    {
        $now = (float) (new \DateTimeImmutable('2026-10-17T12:00:00Z'))->getTimestamp();
        $this->assertSame(7.0, HttpClient::retryDelay('Sat, 17 Oct 2026 12:00:07 GMT', null, 0, null, $now));
        $this->assertSame(7.0, HttpClient::retryDelay('Saturday, 17-Oct-26 12:00:07 GMT', null, 0, null, $now));
        $this->assertSame(7.0, HttpClient::retryDelay('Sat Oct 17 12:00:07 2026', null, 0, null, $now));
        $this->assertSame(0.0, HttpClient::retryDelay('Sat, 17 Oct 2026 11:59:00 GMT', ['retry_after_seconds' => 9], 0, null, $now));
        $this->assertSame(9.0, HttpClient::retryDelay('-3', ['retry_after_seconds' => 9], 0, null, $now));
    }

    public function testARetryAfterHttpDateIsWaitedUntil(): void
    {
        $at = gmdate('D, d M Y H:i:s', time() + 5) . ' GMT';
        $mock = new MockHttp([self::error(429, 'NUMBER_RATE_LIMITED', null, $at), self::sent()]);
        $this->assertSame(['id' => 'msg_1'], $this->send($this->client($mock)));
        $this->assertCount(1, $this->waits);
        $this->assertGreaterThan(3.0, $this->waits[0]);
        $this->assertLessThanOrEqual(5.0, $this->waits[0]);
    }

    // Idempotency keys

    public function testAGeneratedKeyIsSentAndKeptAcrossRetries(): void
    {
        $mock = new MockHttp([self::error(503, 'CARRIER_THROTTLED', null, '1'), self::error(503, 'CARRIER_UNAVAILABLE'), self::sent()]);
        $this->send($this->client($mock));

        $keys = array_map(fn (int $i): string => $mock->request($i)->getHeaderLine('Idempotency-Key'), [0, 1, 2]);
        $this->assertMatchesRegularExpression(self::UUID, $keys[0]);
        $this->assertCount(1, array_unique($keys));
    }

    public function testEachCallGetsItsOwnKey(): void
    {
        $mock = new MockHttp([self::sent(), self::sent()]);
        $client = $this->client($mock);
        $this->send($client);
        $this->send($client);

        $this->assertNotSame($mock->request(0)->getHeaderLine('Idempotency-Key'), $mock->request(1)->getHeaderLine('Idempotency-Key'));
    }

    public function testTheCallersKeyWinsOnEveryRetry(): void
    {
        $mock = new MockHttp([self::error(429, 'NUMBER_RATE_LIMITED', null, '1'), self::sent()]);
        $this->send($this->client($mock), 'order-42');

        $this->assertSame('order-42', $mock->request(0)->getHeaderLine('Idempotency-Key'));
        $this->assertSame('order-42', $mock->request(1)->getHeaderLine('Idempotency-Key'));
    }

    public function testKeyedRoutes(): void
    {
        [$honkio, $mock] = MockHttp::honkio([self::sent(), self::sent(), MockHttp::json(200, ['data' => []]), self::sent()]);
        $honkio->messages->send(['from' => '+14165550100', 'to' => '+16135550123', 'body' => 'Hi']);
        $honkio->emails->send(['from' => 'a@mail.acme.ca', 'to' => 'b@example.com', 'subject' => 'Hi', 'text' => 'Hi']);
        $honkio->batch->send([['from' => 'a@mail.acme.ca', 'to' => 'b@example.com', 'subject' => 'Hi', 'text' => 'Hi']]);
        $honkio->verify->start(['from' => '+14165550100', 'to' => '+16135550123']);

        foreach ([0, 1, 2] as $i) {
            $this->assertMatchesRegularExpression(self::UUID, $mock->request($i)->getHeaderLine('Idempotency-Key'));
        }
        $this->assertFalse($mock->request(3)->hasHeader('Idempotency-Key'));
    }

    // Connection errors

    public function testAGetIsRetriedAfterAConnectionReset(): void
    {
        $mock = new MockHttp([self::connectError(), MockHttp::json(200, ['id' => 'msg_1'])]);

        $this->assertSame(['id' => 'msg_1'], $this->client($mock)->callArray('GET', '/v1/messages/{id}', ['id' => 'msg_1']));
        $this->assertSame(2, $mock->count());
        $this->assertCount(1, $this->waits);
    }

    public function testAKeyedPostIsRetriedAfterAConnectionError(): void
    {
        $mock = new MockHttp([self::connectError(), self::sent()]);

        $this->assertSame(['id' => 'msg_1'], $this->send($this->client($mock)));
        $this->assertSame($mock->request(0)->getHeaderLine('Idempotency-Key'), $mock->request(1)->getHeaderLine('Idempotency-Key'));
    }

    public function testAPostWithoutAKeyIsNotRetriedAfterAConnectionError(): void
    {
        $mock = new MockHttp([self::connectError(), self::sent()]);
        try {
            $this->client($mock)->callArray('POST', '/v1/verify', [], [], ['to' => '+16135550123']);
            $this->fail('expected an exception');
        } catch (ConnectionException $e) {
            $this->assertStringContainsString('Connection reset', $e->getMessage());
        }
        $this->assertSame(1, $mock->count());
        $this->assertSame([], $this->waits);
    }

    public function testARawGetIsRetried(): void
    {
        $mock = new MockHttp([self::connectError(), new Response(200, [], 'raw')]);

        $this->assertSame('raw', $this->client($mock)->callRaw('GET', '/v1/emails/received/{id}/raw', ['id' => 'in_1']));
    }

    private static function gateway(int $status): Response
    {
        return new Response($status, ['Content-Type' => 'text/html'], '<html>Bad gateway</html>');
    }

    /** @return list<array{string, string}> */
    public static function inProgressCodes(): array
    {
        return [['/v1/emails', 'EMAIL_IDEMPOTENCY_IN_PROGRESS'], ['/v1/push', 'PUSH_IDEMPOTENCY_IN_PROGRESS']];
    }

    #[DataProvider('inProgressCodes')]
    public function testASendStillInProgressIsRepeatedWithTheSameKey(string $path, string $code): void
    {
        $mock = new MockHttp([self::error(409, $code), self::sent()]);

        $this->assertSame(['id' => 'msg_1'], $this->client($mock)->callArray('POST', $path, [], [], ['a' => 1]));
        $this->assertSame(2, $mock->count());
        $this->assertCount(1, $this->waits);
        $this->assertSame($mock->request(0)->getHeaderLine('Idempotency-Key'), $mock->request(1)->getHeaderLine('Idempotency-Key'));
    }

    /** @return list<array{int}> */
    public static function gatewayStatuses(): array
    {
        return [[502], [503], [504]];
    }

    #[DataProvider('gatewayStatuses')]
    public function testAGatewayErrorIsRepeatedOnAKeyedSendAndAGet(int $status): void
    {
        $mock = new MockHttp([self::gateway($status), self::sent(), self::gateway($status), self::sent()]);
        $client = $this->client($mock);

        $this->assertSame(['id' => 'msg_1'], $this->send($client));
        $this->assertSame($mock->request(0)->getHeaderLine('Idempotency-Key'), $mock->request(1)->getHeaderLine('Idempotency-Key'));
        $client->callArray('GET', '/v1/messages');
        $this->assertSame(4, $mock->count());
    }

    public function testAGatewayErrorOnARequestWithoutAKeyIsNeverRepeated(): void
    {
        $mock = new MockHttp([self::gateway(502), self::sent()]);
        try {
            $this->client($mock)->callArray('POST', '/v1/verify', [], [], ['phone_number' => '+16135550123']);
            $this->fail('expected an exception');
        } catch (InternalServerException $e) {
            $this->assertNull($e->idempotencyKey);
        }
        $this->assertSame(1, $mock->count());
    }

    public function testOtherConflictsAreNeverRepeated(): void
    {
        foreach (['CONFLICT', 'IDEMPOTENCY_KEY_REUSED'] as $code) {
            $mock = new MockHttp([self::error(409, $code), self::sent()]);
            try {
                $this->send($this->client($mock));
                $this->fail('expected an exception');
            } catch (ApiException $e) {
                $this->assertSame($code, $e->errorCode);
            }
            $this->assertSame(1, $mock->count());
        }
    }

    public function testTheExceptionCarriesTheKeyItMade(): void
    {
        foreach ([self::error(409, 'CONFLICT'), self::error(503, 'CARRIER_TIMEOUT'), self::connectError()] as $reply) {
            $mock = new MockHttp([$reply]);
            try {
                $this->send($this->client($mock, 0));
                $this->fail('expected an exception');
            } catch (ApiException|ConnectionException $e) {
                $this->assertMatchesRegularExpression(self::UUID, (string) $e->idempotencyKey);
                $this->assertSame($mock->request(0)->getHeaderLine('Idempotency-Key'), $e->idempotencyKey);
            }
        }
        $mock = new MockHttp([self::error(422, 'VALIDATION_ERROR')]);
        try {
            $this->send($this->client($mock, 0));
            $this->fail('expected an exception');
        } catch (ApiException $e) {
            $this->assertNull($e->idempotencyKey);
        }
    }
}
