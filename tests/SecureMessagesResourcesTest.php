<?php

declare(strict_types=1);

namespace Honkio\Tests;

use Honkio\Endpoints;
use PHPUnit\Framework\TestCase;

final class SecureMessagesResourcesTest extends TestCase
{
    private const BASE = 'https://api.honkio.ca';

    private function assertRequest(MockHttp $mock, string $method, string $uri, int $index): void
    {
        $this->assertSame($method, $mock->request($index)->getMethod());
        $this->assertSame(self::BASE . $uri, (string) $mock->request($index)->getUri());
    }

    public function testSend(): void
    {
        [$honkio, $mock] = MockHttp::honkio([
            MockHttp::json(201, ['id' => 'sm_1', 'status' => 'sent', 'link' => 'https://honkio.ca/m/abc', 'test_code' => '000000']),
            MockHttp::json(201, ['id' => 'sm_2']),
        ]);
        $params = [
            'to' => '+14165550123',
            'from' => '+14165550100',
            'body' => 'Your results are ready.',
            'attachments' => [['filename' => 'results.pdf', 'content_base64' => 'JVBERg==', 'content_type' => 'application/pdf']],
            'expires_in' => 86400,
            'secret' => ['prompt' => 'Your date of birth', 'answer' => '1980-01-02'],
            'code_to' => 'pat@example.com',
            'code_from' => 'hi@example.com',
            'reference' => 'Invoice 1042',
            'language' => 'fr',
            'metadata' => ['caseNo' => '7'],
        ];
        $message = $honkio->secureMessages->send($params, 'sm-1');
        $this->assertSame('000000', $message['test_code']);
        $this->assertRequest($mock, 'POST', '/v1/secure-messages', 0);
        $this->assertSame($params, $mock->jsonBody(0));
        $this->assertSame('sm-1', $mock->request(0)->getHeaderLine('Idempotency-Key'));

        $honkio->secureMessages->send(['to' => 'a@example.com', 'from' => 'hi@example.com', 'body' => 'Hi', 'metadata' => []]);
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $mock->request(1)->getHeaderLine('Idempotency-Key'));
        $this->assertStringContainsString('"metadata":{}', (string) $mock->request(1)->getBody());
    }

    public function testReadsAndActions(): void
    {
        [$honkio, $mock] = MockHttp::honkio([
            MockHttp::json(200, ['id' => 'sm_1']),
            MockHttp::json(200, ['body' => 'Hi', 'files' => []]),
            MockHttp::json(200, ['data' => []]),
            MockHttp::json(200, ['id' => 'sm_1']),
            MockHttp::json(200, ['id' => 'sm_1']),
        ]);
        $honkio->secureMessages->get('sm_1');
        $this->assertRequest($mock, 'GET', '/v1/secure-messages/sm_1', 0);
        $honkio->secureMessages->content('sm_1');
        $this->assertRequest($mock, 'GET', '/v1/secure-messages/sm_1/content', 1);
        $honkio->secureMessages->list(['status' => 'locked', 'channel' => 'email', 'limit' => 5]);
        $this->assertSame('/v1/secure-messages', $mock->request(2)->getUri()->getPath());
        parse_str($mock->request(2)->getUri()->getQuery(), $query);
        $this->assertSame(['status' => 'locked', 'channel' => 'email', 'limit' => '5'], $query);
        $honkio->secureMessages->resend('sm_1');
        $this->assertRequest($mock, 'POST', '/v1/secure-messages/sm_1/resend', 3);
        $honkio->secureMessages->revoke('sm_1');
        $this->assertRequest($mock, 'POST', '/v1/secure-messages/sm_1/revoke', 4);
    }

    public function testTheRoutesMatchTheNodeSdk(): void
    {
        $file = __DIR__ . '/../../node/src/routes.ts';
        if (!is_file($file)) {
            $this->markTestSkipped('reads the Node SDK, which this checkout does not have');
        }
        preg_match_all("/secureMessages\\w*: \\['(GET|POST|PUT|PATCH|DELETE)', '([^']+)'\\]/", (string) file_get_contents($file), $m, PREG_SET_ORDER);
        $node = array_map(static fn (array $r): string => "$r[1] $r[2]", $m);
        $php = array_map(static fn (array $r): string => "$r[2] $r[3]", Endpoints::SECURE_MESSAGES);
        sort($node);
        sort($php);
        $this->assertCount(6, $node);
        $this->assertSame($node, $php);
    }
}
