<?php

declare(strict_types=1);

namespace Hydrafetch\Tests;

use Hydrafetch\Client;
use Hydrafetch\HydrafetchException;
use Hydrafetch\TimeoutException;
use PHPUnit\Framework\TestCase;

final class ClientTest extends TestCase
{
    /** @var list<array{method:string,url:string,payload:?string,apiKey:string}> */
    private array $calls = [];

    private function clientReturning(int $status, array $payload, int $maxRetries = 0): Client
    {
        return $this->clientWith(fn () => [$status, json_encode($payload)], $maxRetries);
    }

    private function clientWith(callable $responder, int $maxRetries = 0): Client
    {
        $transport = function (string $method, string $url, ?string $payload, string $apiKey) use ($responder): array {
            $this->calls[] = compact('method', 'url', 'payload', 'apiKey');

            return $responder($method, $url, $payload);
        };

        return new Client('hf_test', 'https://api.example.test', 120, $maxRetries, $transport);
    }

    private function lastBody(): array
    {
        $payload = $this->calls[array_key_last($this->calls)]['payload'];

        return $payload === null ? [] : json_decode($payload, true);
    }

    private function lastUrl(): string
    {
        return $this->calls[array_key_last($this->calls)]['url'];
    }

    public function testSendsApiKeyAndNeverABearerToken(): void
    {
        $client = $this->clientReturning(200, ['success' => true, 'data' => ['markdown' => '# hi']]);
        $client->scrape('https://example.com');

        $this->assertSame('hf_test', $this->calls[0]['apiKey']);
    }

    public function testSubmitBatchSaysWhichUrlsWereSkipped(): void
    {
        $client = $this->clientReturning(201, ['batchId' => 'b_1', 'status' => 'queued', 'invalidUrls' => ['htps//a']]);
        $accepted = $client->submitBatch(['https://a.example', 'htps//a']);

        $this->assertSame(['b_1', ['htps//a']], [$accepted['batchId'], $accepted['invalidUrls']]);
    }

    public function testCancelSendsDeleteOnTheJobId(): void
    {
        $client = $this->clientReturning(200, ['success' => true, 'data' => ['status' => 'cancelled']]);
        $results = [$client->cancelCrawl('c 1'), $client->cancelBatch('b_1')];

        $this->assertSame(['cancelled', 'cancelled'], array_column($results, 'status'));
        $this->assertSame(
            [
                ['DELETE', 'https://api.example.test/v1/web/crawl/c%201'],
                ['DELETE', 'https://api.example.test/v1/web/batch/b_1'],
            ],
            array_map(static fn (array $c) => [$c['method'], $c['url']], $this->calls),
        );
    }

    public function testCreateMonitorSendsScheduleTargetsAndGoal(): void
    {
        $client = $this->clientReturning(201, ['success' => true, 'data' => ['id' => 'mon_1']]);
        $out = $client->createMonitor(
            'Pricing',
            [['type' => 'pages', 'urls' => ['https://acme.com/pricing'], 'goal' => 'the price drops']],
            '1h',
            ['email' => 'daily'],
        );

        $this->assertSame(['id' => 'mon_1'], $out);
        $this->assertSame(['POST', 'https://api.example.test/v1/web/monitors'], [$this->calls[0]['method'], $this->calls[0]['url']]);
        $body = json_decode($this->calls[0]['payload'], true);
        $this->assertSame(['every' => '1h'], $body['schedule']);
        $this->assertSame('the price drops', $body['targets'][0]['goal']);
        $this->assertSame('daily', $body['email']);
    }

    public function testUpdateMonitorPatchesAndNestsEveryUnderSchedule(): void
    {
        $client = $this->clientReturning(200, ['success' => true, 'data' => ['id' => 'mon_1']]);
        $client->updateMonitor('mon_1', ['every' => '1d', 'status' => 'paused']);

        $this->assertSame('PATCH', $this->calls[0]['method']);
        $this->assertSame(['status' => 'paused', 'schedule' => ['every' => '1d']], json_decode($this->calls[0]['payload'], true));
    }

    public function testMonitorRoutes(): void
    {
        $client = $this->clientReturning(200, ['success' => true, 'data' => []]);
        $client->listMonitors(10, 20);
        $client->runMonitor('mon 1');
        $client->listMonitorChecks('mon_1', 5);
        $client->getMonitorCheck('mon_1', 'chk_1');
        $client->deleteMonitor('mon_1');

        $this->assertSame(
            [
                ['GET', 'https://api.example.test/v1/web/monitors?limit=10&offset=20'],
                ['POST', 'https://api.example.test/v1/web/monitors/mon%201/run'],
                ['GET', 'https://api.example.test/v1/web/monitors/mon_1/checks?limit=5'],
                ['GET', 'https://api.example.test/v1/web/monitors/mon_1/checks/chk_1'],
                ['DELETE', 'https://api.example.test/v1/web/monitors/mon_1'],
            ],
            array_map(static fn (array $c) => [$c['method'], $c['url']], $this->calls),
        );
    }

    public function testRequiresAKey(): void
    {
        putenv('HYDRAFETCH_API_KEY');
        $this->expectException(HydrafetchException::class);
        new Client(null);
    }

    public function testUnwrapsTheDataEnvelope(): void
    {
        $client = $this->clientReturning(200, ['success' => true, 'data' => ['markdown' => '# hi']]);
        $this->assertSame('# hi', $client->scrape('https://example.com')['markdown']);
    }

    public function testOptionsRideAlongsideTheUrl(): void
    {
        $client = $this->clientReturning(200, ['success' => true, 'data' => []]);
        $client->scrape('https://example.com', ['formats' => ['markdown'], 'preferStructure' => true]);

        $this->assertSame([
            'url' => 'https://example.com',
            'formats' => ['markdown'],
            'preferStructure' => true,
        ], $this->lastBody());
    }

    public function testNullOptionsAreDropped(): void
    {
        $client = $this->clientReturning(200, ['success' => true, 'data' => []]);
        $client->scrape('https://example.com', ['timeout' => null, 'blockAds' => true]);

        $body = $this->lastBody();
        $this->assertArrayNotHasKey('timeout', $body);
        $this->assertTrue($body['blockAds']);
    }

    public function testASingleExtractUrlBecomesAList(): void
    {
        $client = $this->clientReturning(200, ['success' => true, 'data' => []]);
        $client->extract('https://example.com', ['prompt' => 'price']);

        $this->assertSame(['https://example.com'], $this->lastBody()['urls']);
    }

    public function testGetEndpointsUseQueryParameters(): void
    {
        $client = $this->clientReturning(200, ['success' => true, 'data' => []]);
        $client->logo('stripe.com', ['theme' => 'dark']);

        $this->assertStringContainsString('domain=stripe.com', $this->lastUrl());
        $this->assertStringContainsString('theme=dark', $this->lastUrl());
        $this->assertNull($this->calls[0]['payload']);
    }

    public function testStyleguideReadsADomainOrOnePage(): void
    {
        $client = $this->clientReturning(200, ['success' => true, 'data' => []]);
        $client->styleguide('https://stripe.com/pricing', ['maxAge' => 0]);

        $this->assertStringContainsString('url=https%3A%2F%2Fstripe.com%2Fpricing', $this->lastUrl());
        $this->assertStringContainsString('maxAge=0', $this->lastUrl());
        $this->assertStringNotContainsString('domain=', $this->lastUrl());
    }

    public function testErrorCarriesCodeStatusAndRequestId(): void
    {
        $client = $this->clientReturning(401, [
            'success' => false,
            'error' => ['code' => 'UNAUTHORIZED', 'message' => 'Invalid API key'],
            'meta' => ['requestId' => 'abc'],
        ]);

        try {
            $client->scrape('https://example.com');
            $this->fail('expected an exception');
        } catch (HydrafetchException $e) {
            $this->assertSame('UNAUTHORIZED', $e->errorCode);
            $this->assertSame(401, $e->status);
            $this->assertSame('abc', $e->requestId);
            $this->assertTrue($e->isAuth());
        }
    }

    /**
     * @dataProvider statusProvider
     */
    public function testStatusClassification(int $status, string $predicate): void
    {
        $client = $this->clientReturning($status, ['success' => false, 'error' => ['message' => 'x']]);

        try {
            $client->scrape('https://example.com');
            $this->fail('expected an exception');
        } catch (HydrafetchException $e) {
            $this->assertTrue($e->{$predicate}(), "status {$status} should answer {$predicate}");
        }
    }

    public static function statusProvider(): array
    {
        return [
            [401, 'isAuth'],
            [402, 'isOutOfCredits'],
            [422, 'isInvalidRequest'],
            [429, 'isRetryable'],
            [503, 'isRetryable'],
        ];
    }

    public function testDoesNotRetryValidationFailures(): void
    {
        $client = $this->clientReturning(422, ['success' => false, 'error' => ['message' => 'bad url']], 3);

        $this->expectException(HydrafetchException::class);

        try {
            $client->scrape('nope');
        } finally {
            $this->assertCount(1, $this->calls);
        }
    }

    public function testRetriesServerErrors(): void
    {
        $attempts = 0;
        $client = $this->clientWith(function () use (&$attempts): array {
            $attempts++;

            return $attempts < 3
                ? [503, json_encode(['success' => false, 'error' => ['message' => 'upstream']])]
                : [200, json_encode(['success' => true, 'data' => ['markdown' => 'ok']])];
        }, 3);

        $this->assertSame('ok', $client->scrape('https://example.com')['markdown']);
        $this->assertSame(3, $attempts);
    }

    public function testWaitsForRetryAfterBeforeRetrying(): void
    {
        $attempts = 0;
        $client = $this->clientWith(function () use (&$attempts): array {
            $attempts++;

            return $attempts === 1
                ? [429, json_encode(['success' => false, 'error' => ['message' => 'slow']]), ['retry-after' => '1']]
                : [200, json_encode(['success' => true, 'data' => ['markdown' => 'ok']])];
        }, 2);

        $started = microtime(true);
        $this->assertSame('ok', $client->scrape('https://example.com')['markdown']);
        $this->assertGreaterThanOrEqual(0.95, microtime(true) - $started);
    }

    public function testThrowsAtOnceWhenAskedToWaitTooLong(): void
    {
        $client = $this->clientReturning(
            503,
            ['success' => false, 'error' => ['message' => 'later', 'details' => ['retryAfterSeconds' => 900]]],
            3,
        );

        try {
            $client->scrape('https://example.com');
            $this->fail('expected an exception');
        } catch (HydrafetchException $e) {
            $this->assertSame(900, $e->retryAfter);
        }
        $this->assertCount(1, $this->calls);
    }

    public function testRetriesADroppedConnection(): void
    {
        $attempts = 0;
        $client = $this->clientWith(function () use (&$attempts): array {
            $attempts++;
            if ($attempts === 1) {
                throw new HydrafetchException('connection reset', 'TRANSPORT', 500);
            }

            return [200, json_encode(['success' => true, 'data' => ['markdown' => 'ok']])];
        }, 2);

        $this->assertSame('ok', $client->scrape('https://example.com')['markdown']);
    }

    public function testReusesOneIdempotencyKeyAcrossRetries(): void
    {
        $keys = [];
        $transport = function (string $method, string $url, ?string $payload, string $apiKey, ?string $key) use (&$keys): array {
            $keys[] = $key;

            return count($keys) === 1
                ? [503, json_encode(['success' => false, 'error' => ['message' => 'busy']])]
                : [200, json_encode(['success' => true, 'data' => ['markdown' => 'ok']])];
        };
        $client = new Client('hf_test', 'https://api.example.test', 120, 2, $transport);
        $client->scrape('https://example.com');
        $client->scrape('https://example.com');

        $this->assertCount(3, $keys);
        $this->assertNotNull($keys[0]);
        $this->assertSame($keys[0], $keys[1]);
        $this->assertNotSame($keys[1], $keys[2]);
    }

    public function testBatchIdComesFromTheTopLevel(): void
    {
        $client = $this->clientReturning(201, ['batchId' => 'b_1', 'status' => 'pending']);
        $this->assertSame('b_1', $client->startBatch(['https://a.example']));
    }

    public function testPerPageOptionsNestUnderScrapeOptions(): void
    {
        $client = $this->clientReturning(201, ['batchId' => 'b_1']);
        $client->startBatch(['https://a.example'], ['scrapeOptions' => ['formats' => ['markdown']]]);

        $body = $this->lastBody();
        $this->assertSame(['formats' => ['markdown']], $body['scrapeOptions']);
        $this->assertArrayNotHasKey('formats', $body);
    }

    public function testPollsProgressOnlyThenCollectsEveryPage(): void
    {
        $statuses = ['pending', 'running', 'completed'];
        $pagesAt = ['0' => [['a', 'b'], 2], '2' => [['c'], null]];
        $reads = [];
        $client = $this->clientWith(function (string $method, string $url) use (&$statuses, $pagesAt, &$reads): array {
            if ($method === 'POST') {
                return [201, json_encode(['batchId' => 'b_1'])];
            }
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $reads[] = $query;
            if (($query['limit'] ?? null) === '0') {
                $data = ['status' => array_shift($statuses) ?? 'completed', 'pages' => []];
            } else {
                [$pages, $following] = $pagesAt[$query['offset'] ?? '0'];
                $data = ['status' => 'completed', 'pages' => $pages, 'nextOffset' => $following];
            }

            return [200, json_encode(['success' => true, 'data' => $data])];
        });

        $seen = [];
        $job = $client->batch(
            ['https://a.example'],
            [],
            0.001,
            5.0,
            function (array $j) use (&$seen): void {
                $seen[] = $j['status'];
            },
        );

        $this->assertSame(['a', 'b', 'c'], $job['pages']);
        $this->assertNull($job['nextOffset']);
        $this->assertSame(['pending', 'running', 'completed'], $seen);
        $this->assertSame(['0', '0', '0'], array_map(fn ($q) => $q['limit'] ?? null, array_slice($reads, 0, 3)));
        $this->assertSame(['0', '2'], array_map(fn ($q) => $q['offset'] ?? null, array_slice($reads, 3)));
    }

    public function testPollingTimesOut(): void
    {
        $client = $this->clientWith(function (string $method): array {
            if ($method === 'POST') {
                return [201, json_encode(['batchId' => 'b_1'])];
            }

            return [200, json_encode(['success' => true, 'data' => ['status' => 'running']])];
        });

        $this->expectException(TimeoutException::class);
        $client->batch(['https://a.example'], [], 0.001, 0.005);
    }

    public function testRateResultPostsTheRatingForTheLastRequest(): void
    {
        $client = $this->clientWith(function (string $method, string $url) {
            if (str_ends_with($url, '/v1/web/feedback')) {
                return [200, json_encode(['success' => true, 'data' => ['id' => 'f1', 'requestId' => 'r1', 'rating' => 'bad']])];
            }

            return [200, json_encode(['success' => true, 'data' => []]), ['x-request-id' => 'r1']];
        });
        $client->scrape('https://example.com');
        $this->assertSame('r1', $client->lastRequestId());

        $out = $client->rateResult('bad', requestId: $client->lastRequestId(), reasons: ['missing_content'], note: 'no prices');

        $this->assertSame('f1', $out['id']);
        $this->assertSame('https://api.example.test/v1/web/feedback', $this->lastUrl());
        $this->assertSame(
            ['requestId' => 'r1', 'rating' => 'bad', 'reasons' => ['missing_content'], 'note' => 'no prices'],
            $this->lastBody(),
        );
    }

    public function testRateResultByUrlAndNeedsATarget(): void
    {
        $client = $this->clientReturning(200, ['success' => true, 'data' => ['id' => 'f2']]);
        $client->rateResult('good', url: 'https://example.com');
        $this->assertSame(['url' => 'https://example.com', 'rating' => 'good'], $this->lastBody());

        $this->expectException(HydrafetchException::class);
        $client->rateResult('good');
    }

    public function testSearchJobsPostsTheQueryAndReturnsTheList(): void
    {
        $client = $this->clientReturning(200, ['success' => true, 'data' => [['title' => 'Data Engineer', 'domain' => 'acme.com']]]);
        $jobs = $client->searchJobs('data engineer', ['location' => 'Berlin', 'limit' => 20]);

        $this->assertSame('Data Engineer', $jobs[0]['title']);
        $this->assertSame('https://api.example.test/v1/web/index/jobs/search', $this->lastUrl());
        $this->assertSame(['query' => 'data engineer', 'location' => 'Berlin', 'limit' => 20], $this->lastBody());
    }

    public function testHiringChangesTakesOneDomainOrManyAndADate(): void
    {
        $client = $this->clientReturning(200, ['success' => true, 'data' => []]);
        $client->hiringChanges('stripe.com', new \DateTimeImmutable('2026-10-01T00:00:00Z'));
        $this->assertSame('https://api.example.test/v1/web/index/jobs/changes', $this->lastUrl());
        $this->assertSame(['domains' => ['stripe.com'], 'since' => '2026-10-01T00:00:00+00:00'], $this->lastBody());

        $client->hiringChanges(['a.com', 'b.com'], '2026-10-01', ['includeDescriptions' => true]);
        $this->assertSame(
            ['domains' => ['a.com', 'b.com'], 'since' => '2026-10-01', 'includeDescriptions' => true],
            $this->lastBody(),
        );
    }

    public function testNewsPostsTheQueryAndWindow(): void
    {
        $client = $this->clientReturning(200, ['success' => true, 'data' => ['query' => 'acme raises', 'status' => 'ok', 'results' => [['title' => 'Acme raises $10M']]]]);
        $news = $client->news('acme raises', ['timeRange' => 'day', 'limit' => 5]);

        $this->assertSame('ok', $news['status']);
        $this->assertSame('https://api.example.test/v1/web/news', $this->lastUrl());
        $this->assertSame(['query' => 'acme raises', 'timeRange' => 'day', 'limit' => 5], $this->lastBody());
    }

    private function acceptedThen(array $job): Client
    {
        $client = $this->clientWith(function (string $method, string $url) use ($job): array {
            if (str_contains($url, '/v1/web/jobs/')) {
                return [200, json_encode($job)];
            }

            return [202, json_encode(['jobId' => 'j-1', 'status' => 'running', 'poll' => '/v1/web/jobs/j-1'])];
        });
        $client->setCallJobPollMicros(0);

        return $client;
    }

    public function testA202IsFollowedUntilTheJobCompletes(): void
    {
        $client = $this->acceptedThen(['jobId' => 'j-1', 'status' => 'completed', 'result' => ['data' => ['markdown' => '# hi']]]);

        $this->assertSame(['markdown' => '# hi'], $client->scrape('https://example.com'));
        $this->assertSame('https://api.example.test/v1/web/jobs/j-1', $this->lastUrl());
    }

    public function testAFailedJobThrowsTheErrorTheCallWouldHave(): void
    {
        $client = $this->acceptedThen([
            'jobId' => 'j-1',
            'status' => 'failed',
            'error' => ['code' => 'SERVICE_UNAVAILABLE', 'message' => 'walled', 'status' => 503],
        ]);

        try {
            $client->search('q');
            $this->fail('expected an exception');
        } catch (HydrafetchException $e) {
            $this->assertSame('SERVICE_UNAVAILABLE', $e->errorCode);
            $this->assertSame(503, $e->status);
        }
    }

    public function testEnrichCompanyReadsByDomainOrLinkedinPage(): void
    {
        $company = ['id' => 'org_1', 'domain' => 'stripe.com', 'name' => 'Stripe'];
        $client = $this->clientReturning(200, ['success' => true, 'data' => ['company' => $company, 'enriching' => false]]);

        $this->assertSame(['company' => $company, 'enriching' => false], $client->enrichCompany('stripe.com'));
        $this->assertSame('GET', $this->calls[0]['method']);
        $this->assertSame('https://api.example.test/v1/web/companies/enrich?domain=stripe.com', $this->lastUrl());
        $client->enrichCompany(linkedin: 'https://www.linkedin.com/company/stripe/');
        $this->assertSame(
            'https://api.example.test/v1/web/companies/enrich?linkedin=https%3A%2F%2Fwww.linkedin.com%2Fcompany%2Fstripe%2F',
            $this->lastUrl(),
        );
    }

    public function testANullDataAnswerIsNullNotAnArray(): void
    {
        $client = $this->clientReturning(200, ['success' => true, 'data' => null, 'meta' => ['requestId' => 'req_1']]);

        $this->assertNull($client->enrichCompany('nobody.example'));
        $this->assertNull($client->brand('nobody.example'));
    }

    public function testSearchCompaniesPostsTheFiltersAndReturnsThePage(): void
    {
        $page = ['results' => [['domain' => 'acme.de']], 'nextCursor' => 'eyJvIjoxfQ', 'total' => 184];
        $client = $this->clientReturning(200, ['success' => true, 'data' => $page]);

        $this->assertSame($page, $client->searchCompanies(['query' => 'payroll', 'countries' => ['DE'], 'includeTotal' => true, 'cursor' => null]));
        $this->assertSame('https://api.example.test/v1/web/companies/search', $this->lastUrl());
        $this->assertSame(['query' => 'payroll', 'countries' => ['DE'], 'includeTotal' => true], $this->lastBody());
    }

    public function testASearchWithNoFiltersSendsAnEmptyObject(): void
    {
        $client = $this->clientReturning(200, ['success' => true, 'data' => ['results' => [], 'nextCursor' => null]]);
        $client->searchCompanies();

        $this->assertSame('{}', $this->calls[0]['payload']);
    }

    public function testResolveCompanySendsTheNameWithItsHintsAndReturnsTheCandidates(): void
    {
        $candidates = [['company' => ['domain' => 'stripe.com'], 'score' => 1, 'matchedOn' => ['domain']]];
        $client = $this->clientReturning(200, ['success' => true, 'data' => ['candidates' => $candidates]]);

        $this->assertSame($candidates, $client->resolveCompany('Stripe', ['country' => 'US']));
        $this->assertSame('https://api.example.test/v1/web/companies/resolve', $this->lastUrl());
        $this->assertSame(['name' => 'Stripe', 'country' => 'US'], $this->lastBody());
    }

    public function testSearchInvestorsPostsTheFiltersAndReturnsThePage(): void
    {
        $page = ['results' => [['id' => 'inv_1', 'kind' => 'investor']], 'nextCursor' => 'eyJvIjoxfQ', 'total' => 96];
        $client = $this->clientReturning(200, ['success' => true, 'data' => $page]);

        $this->assertSame($page, $client->searchInvestors(['types' => ['vc'], 'sort' => 'portfolioSize', 'lastInvestedAfter' => '2026-01-01', 'cursor' => null]));
        $this->assertSame('POST', $this->calls[0]['method']);
        $this->assertSame('https://api.example.test/v1/web/investors/search', $this->lastUrl());
        $this->assertSame(['types' => ['vc'], 'sort' => 'portfolioSize', 'lastInvestedAfter' => '2026-01-01'], $this->lastBody());
    }

    public function testGetInvestorReadsOneInvestorAndNullForAnUnknownId(): void
    {
        $investor = ['id' => 'inv_1', 'kind' => 'company', 'portfolio' => ['companies' => 3]];
        $client = $this->clientReturning(200, ['success' => true, 'data' => ['investor' => $investor]]);

        $this->assertSame(['investor' => $investor], $client->getInvestor('inv_1'));
        $this->assertSame('GET', $this->calls[0]['method']);
        $this->assertSame('https://api.example.test/v1/web/investors/inv_1', $this->lastUrl());
        $this->assertNull($this->clientReturning(200, ['success' => true, 'data' => null])->getInvestor('nobody'));
    }

    public function testInvestorPortfolioSendsTheCursorAndLimit(): void
    {
        $page = ['companies' => [['company' => ['id' => 'org_1', 'domain' => 'northwind.ai'], 'rounds' => 2]], 'nextCursor' => null, 'total' => 1];
        $client = $this->clientReturning(200, ['success' => true, 'data' => $page]);

        $this->assertSame($page, $client->investorPortfolio('inv_1', 'eyJvIjoxMH0', 25));
        $this->assertSame('https://api.example.test/v1/web/investors/inv_1/portfolio?cursor=eyJvIjoxMH0&limit=25', $this->lastUrl());
        $client->investorPortfolio('inv_1');
        $this->assertSame('https://api.example.test/v1/web/investors/inv_1/portfolio', $this->lastUrl());
    }
}
