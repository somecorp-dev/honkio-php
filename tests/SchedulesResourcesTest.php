<?php

declare(strict_types=1);

namespace Honkio\Tests;

use GuzzleHttp\Psr7\Response;
use Honkio\Endpoints;
use PHPUnit\Framework\TestCase;

final class SchedulesResourcesTest extends TestCase
{
    private const BASE = 'https://api.honkio.ca';

    private function assertRequest(MockHttp $mock, string $method, string $uri, int $index): void
    {
        $this->assertSame($method, $mock->request($index)->getMethod());
        $this->assertSame(self::BASE . $uri, (string) $mock->request($index)->getUri());
    }

    public function testCreate(): void
    {
        [$honkio, $mock] = MockHttp::honkio([
            MockHttp::json(201, ['id' => 'sch_1', 'status' => 'active']),
            MockHttp::json(201, ['id' => 'sch_2']),
        ]);
        $target = ['sms' => ['from' => '+14165550199', 'to' => '+14165550100', 'template' => 'reminder', 'variables' => []]];
        $schedule = $honkio->schedules->create([
            'name' => 'Weekly reminder',
            'rule' => ['cron' => '0 9 * * 1'],
            'timezone' => 'America/Toronto',
            'starts_at' => new \DateTimeImmutable('2026-12-20T12:00:00Z'),
            'ends_at' => null,
            'max_runs' => 10,
            'target' => $target,
        ]);
        $this->assertSame('sch_1', $schedule['id']);
        $this->assertRequest($mock, 'POST', '/v1/schedules', 0);
        $this->assertSame([
            'name' => 'Weekly reminder',
            'rule' => ['cron' => '0 9 * * 1'],
            'timezone' => 'America/Toronto',
            'starts_at' => '2026-12-20T12:00:00.000Z',
            'ends_at' => null,
            'max_runs' => 10,
            'target' => $target,
        ], $mock->jsonBody(0));
        // An empty variables map stays an object, even inside the target.
        $this->assertStringContainsString('"variables":{}', (string) $mock->request(0)->getBody());

        $rule = ['nth_weekday' => ['weekday' => 'fri', 'nth' => -1, 'time' => '16:00']];
        $honkio->schedules->create(['name' => 'n', 'rule' => $rule, 'timezone' => 'UTC', 'target' => $group = ['group_sms' => ['group_id' => 'cg_1', 'from' => '+14165550199', 'pictures' => [['content' => 'R0lG']]]]]);
        $this->assertSame($rule, $mock->jsonBody(1)['rule']);
        $this->assertSame($group, $mock->jsonBody(1)['target']);
        // A generated key, so a retried create returns the first schedule instead of making a second.
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $mock->request(1)->getHeaderLine('Idempotency-Key'));
    }

    public function testCreateSendsTheCallersIdempotencyKey(): void
    {
        [$honkio, $mock] = MockHttp::honkio([MockHttp::json(201, ['id' => 'sch_1']), MockHttp::json(200, ['next_runs' => []])]);
        $honkio->schedules->create(['name' => 'n', 'rule' => ['cron' => '0 9 * * 1'], 'timezone' => 'UTC', 'target' => ['sms' => ['from' => '+14165550199', 'to' => '+14165550100', 'body' => 'x']]], 'weekly-1');
        $this->assertSame('weekly-1', $mock->request(0)->getHeaderLine('Idempotency-Key'));
        $honkio->schedules->preview(['rule' => ['cron' => '0 9 * * 1'], 'timezone' => 'UTC']);
        $this->assertSame('', $mock->request(1)->getHeaderLine('Idempotency-Key'));
    }

    public function testPreview(): void
    {
        [$honkio, $mock] = MockHttp::honkio([MockHttp::json(200, ['next_runs' => ['2026-12-21T14:00:00.000Z']])]);
        $preview = $honkio->schedules->preview(['rule' => ['cron' => '0 9 * * 1'], 'timezone' => 'UTC', 'max_runs' => 2]);
        $this->assertSame(['2026-12-21T14:00:00.000Z'], $preview['next_runs']);
        $this->assertRequest($mock, 'POST', '/v1/schedules/preview', 0);
        $this->assertSame(['rule' => ['cron' => '0 9 * * 1'], 'timezone' => 'UTC', 'max_runs' => 2], $mock->jsonBody(0));
    }

    public function testListGetUpdate(): void
    {
        [$honkio, $mock] = MockHttp::honkio([
            MockHttp::json(200, ['data' => [['id' => 'sch_1']], 'has_more' => false, 'next_cursor' => null]),
            MockHttp::json(200, ['id' => 'sch_1', 'next_runs' => [], 'last_run' => null]),
            MockHttp::json(200, ['id' => 'sch_1']),
        ]);
        $honkio->schedules->list(['limit' => 10, 'cursor' => 'sch_9', 'status' => 'paused', 'target_type' => 'group_sms']);
        $this->assertSame('/v1/schedules', $mock->request(0)->getUri()->getPath());
        parse_str($mock->request(0)->getUri()->getQuery(), $query);
        $this->assertSame(['limit' => '10', 'cursor' => 'sch_9', 'status' => 'paused', 'target_type' => 'group_sms'], $query);
        $this->assertNull($honkio->schedules->get('sch_1')['last_run']);
        $this->assertRequest($mock, 'GET', '/v1/schedules/sch_1', 1);
        $honkio->schedules->update('sch_1', ['name' => 'Renamed', 'max_runs' => null]);
        $this->assertRequest($mock, 'PATCH', '/v1/schedules/sch_1', 2);
        $this->assertSame(['name' => 'Renamed', 'max_runs' => null], $mock->jsonBody(2));
    }

    public function testPauseResumeSkipDeleteRuns(): void
    {
        [$honkio, $mock] = MockHttp::honkio([
            MockHttp::json(200, ['id' => 'sch_1']),
            MockHttp::json(200, ['id' => 'sch_1']),
            MockHttp::json(200, ['id' => 'sch_1']),
            new Response(204),
            MockHttp::json(200, ['data' => [['id' => 'run_1', 'state' => 'sent']], 'has_more' => false, 'next_cursor' => null]),
        ]);
        $honkio->schedules->pause('sch_1');
        $this->assertRequest($mock, 'POST', '/v1/schedules/sch_1/pause', 0);
        $honkio->schedules->resume('sch_1');
        $this->assertRequest($mock, 'POST', '/v1/schedules/sch_1/resume', 1);
        $honkio->schedules->skip('sch_1');
        $this->assertRequest($mock, 'POST', '/v1/schedules/sch_1/skip', 2);
        $this->assertSame('', (string) $mock->request(0)->getBody());
        $this->assertNull($honkio->schedules->delete('sch_1'));
        $this->assertRequest($mock, 'DELETE', '/v1/schedules/sch_1', 3);
        $runs = $honkio->schedules->runs('sch_1', ['limit' => 5]);
        $this->assertSame('sent', $runs['data'][0]['state']);
        $this->assertRequest($mock, 'GET', '/v1/schedules/sch_1/runs?limit=5', 4);
    }

    public function testTheRoutesMatchTheNodeSdk(): void
    {
        $file = __DIR__ . '/../../node/src/routes.ts';
        if (!is_file($file)) {
            $this->markTestSkipped('reads the Node SDK, which this checkout does not have');
        }
        preg_match_all("/schedules\\w*: \\['(GET|POST|PUT|PATCH|DELETE)', '([^']+)'\\]/", (string) file_get_contents($file), $m, PREG_SET_ORDER);
        $node = array_map(static fn (array $r): string => "$r[1] $r[2]", $m);
        $php = array_map(static fn (array $r): string => "$r[2] $r[3]", Endpoints::SCHEDULES);
        sort($node);
        sort($php);
        $this->assertCount(10, $node);
        $this->assertSame($node, $php);
    }
}
