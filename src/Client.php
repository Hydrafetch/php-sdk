<?php

declare(strict_types=1);

namespace Hydrafetch;

class Client
{
    public const DEFAULT_BASE_URL = 'https://api.hydrafetch.com';

    private const TERMINAL_STATUSES = ['completed', 'failed', 'cancelled'];

    private const ACCEPTED = 202;

    private const CALL_JOB_TIMEOUT_S = 330;

    private const MAX_RETRY_WAIT_S = 30;

    private const BACKOFF_CAP_S = 8.0;

    private int $callJobPollMicros = 2_000_000;

    private string $apiKey;
    private string $baseUrl;
    private int $timeout;
    private int $maxRetries;
    private ?string $lastRequestId = null;

    /** @var callable|null */
    private $transport;

    public function __construct(
        ?string $apiKey = null,
        string $baseUrl = self::DEFAULT_BASE_URL,
        int $timeout = 120,
        int $maxRetries = 2,
        ?callable $transport = null,
    ) {
        $key = $apiKey ?? getenv('HYDRAFETCH_API_KEY') ?: null;
        if ($key === null || $key === '') {
            throw new HydrafetchException(
                'No API key. Pass one to the constructor or set HYDRAFETCH_API_KEY. '
                . 'Create a key at https://app.hydrafetch.com.',
                'MISSING_API_KEY',
                401,
            );
        }

        $this->apiKey = $key;
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->timeout = $timeout;
        $this->maxRetries = $maxRetries;
        $this->transport = $transport;
    }

    public function lastRequestId(): ?string
    {
        return $this->lastRequestId;
    }

    public function rateResult(
        string $rating,
        ?string $requestId = null,
        ?string $url = null,
        ?array $reasons = null,
        ?string $note = null,
    ): array {
        if ($requestId === null && $url === null) {
            throw new HydrafetchException(
                'Pass requestId or url to say which result you are rating.',
                'VALIDATION_ERROR',
                400,
            );
        }

        return $this->post('/v1/web/feedback', $this->compact([
            'requestId' => $requestId,
            'url' => $url,
            'rating' => $rating,
            'reasons' => $reasons,
            'note' => $note,
        ]));
    }

    public function scrape(string $url, array $options = []): array
    {
        return $this->post('/v1/web/scrape', ['url' => $url] + $options);
    }

    public function markdown(string $url, array $options = []): string
    {
        $page = $this->scrape($url, ['formats' => ['markdown']] + $options);

        return $page['markdown'] ?? '';
    }

    public function map(string $url, array $options = []): array
    {
        return $this->post('/v1/web/map', ['url' => $url] + $options);
    }

    public function search(string $query, array $options = []): array
    {
        return $this->post('/v1/web/search', ['query' => $query] + $options);
    }

    public function news(string $query, array $options = []): array
    {
        return $this->post('/v1/web/news', ['query' => $query] + $options);
    }

    public function searchJobs(string $query, array $options = []): array
    {
        return $this->post('/v1/web/index/jobs/search', ['query' => $query] + $options);
    }

    public function hiringChanges(string|array $domains, string|\DateTimeInterface $since, array $options = []): array
    {
        return $this->post('/v1/web/index/jobs/changes', [
            'domains' => is_string($domains) ? [$domains] : array_values($domains),
            'since' => $since instanceof \DateTimeInterface ? $since->format(\DateTimeInterface::ATOM) : $since,
        ] + $options);
    }

    public function enrichCompany(?string $domain = null, ?string $linkedin = null): ?array
    {
        return $this->get('/v1/web/companies/enrich', ['domain' => $domain, 'linkedin' => $linkedin]);
    }

    public function searchCompanies(array $filters = []): array
    {
        return $this->post('/v1/web/companies/search', $filters);
    }

    public function resolveCompany(string $name, array $hints = []): array
    {
        return $this->post('/v1/web/companies/resolve', ['name' => $name] + $hints)['candidates'];
    }

    public function searchInvestors(array $filters = []): array
    {
        return $this->post('/v1/web/investors/search', $filters);
    }

    public function getInvestor(string $id): ?array
    {
        return $this->get('/v1/web/investors/' . rawurlencode($id));
    }

    public function investorPortfolio(string $id, ?string $cursor = null, ?int $limit = null): ?array
    {
        return $this->get('/v1/web/investors/' . rawurlencode($id) . '/portfolio', ['cursor' => $cursor, 'limit' => $limit]);
    }

    public function extract(string|array $urls, array $options = []): array
    {
        $list = is_string($urls) ? [$urls] : array_values($urls);

        return $this->post('/v1/web/extract', ['urls' => $list] + $options);
    }

    public function brand(string $domain): ?array
    {
        return $this->get('/v1/web/brand', ['domain' => $domain]);
    }

    public function logo(string $domain, array $options = []): ?array
    {
        return $this->get('/v1/web/brand/logo', ['domain' => $domain] + $options);
    }

    public function styleguide(string $domainOrUrl, array $options = []): ?array
    {
        $key = preg_match('#^https?://#i', $domainOrUrl) ? 'url' : 'domain';
        return $this->get('/v1/web/styleguide', [$key => $domainOrUrl] + $options);
    }

    public function screenshot(string $url, array $options = []): array
    {
        return $this->post('/v1/web/screenshot', ['url' => $url] + $options);
    }

    public function images(string $url, array $options = []): array
    {
        return $this->post('/v1/web/images', ['url' => $url] + $options);
    }

    public function links(string $url, array $options = []): array
    {
        return $this->post('/v1/web/links', ['url' => $url] + $options);
    }

    public function startCrawl(string $url, array $options = []): string
    {
        return $this->jobId($this->post('/v1/web/crawl', ['url' => $url] + $options), 'crawlId');
    }

    public function crawlStatus(string $id, ?int $offset = null, ?int $limit = null): array
    {
        return $this->get('/v1/web/crawl/' . rawurlencode($id), ['offset' => $offset, 'limit' => $limit]);
    }

    public function startBatch(array $urls, array $options = []): string
    {
        return $this->submitBatch($urls, $options)['batchId'];
    }

    public function submitBatch(array $urls, array $options = []): array
    {
        $payload = $this->post('/v1/web/batch', ['urls' => array_values($urls)] + $options);

        return ['batchId' => $this->jobId($payload, 'batchId')] + $payload;
    }

    public function batchStatus(string $id, ?int $offset = null, ?int $limit = null): array
    {
        return $this->get('/v1/web/batch/' . rawurlencode($id), ['offset' => $offset, 'limit' => $limit]);
    }

    public function cancelCrawl(string $id): array
    {
        return $this->request('DELETE', '/v1/web/crawl/' . rawurlencode($id), null, []);
    }

    public function cancelBatch(string $id): array
    {
        return $this->request('DELETE', '/v1/web/batch/' . rawurlencode($id), null, []);
    }

    public function createMonitor(string $name, array $targets, string $every, array $options = []): array
    {
        return $this->post(
            '/v1/web/monitors',
            ['name' => $name, 'schedule' => ['every' => $every], 'targets' => array_values($targets)] + $options,
        );
    }

    public function listMonitors(?int $limit = null, ?int $offset = null): array
    {
        return $this->get('/v1/web/monitors', ['limit' => $limit, 'offset' => $offset]);
    }

    public function getMonitor(string $id): array
    {
        return $this->get('/v1/web/monitors/' . rawurlencode($id));
    }

    public function updateMonitor(string $id, array $changes): array
    {
        $body = $this->compact($changes);
        if (isset($body['every'])) {
            $body['schedule'] = ['every' => $body['every']];
            unset($body['every']);
        }

        return $this->request('PATCH', '/v1/web/monitors/' . rawurlencode($id), $body, []);
    }

    public function deleteMonitor(string $id): void
    {
        $this->request('DELETE', '/v1/web/monitors/' . rawurlencode($id), null, []);
    }

    public function runMonitor(string $id): array
    {
        return $this->request('POST', '/v1/web/monitors/' . rawurlencode($id) . '/run', null, []);
    }

    public function listMonitorChecks(string $id, ?int $limit = null, ?int $offset = null): array
    {
        return $this->get('/v1/web/monitors/' . rawurlencode($id) . '/checks', ['limit' => $limit, 'offset' => $offset]);
    }

    public function getMonitorCheck(string $id, string $checkId): array
    {
        return $this->get('/v1/web/monitors/' . rawurlencode($id) . '/checks/' . rawurlencode($checkId));
    }

    public function crawl(
        string $url,
        array $options = [],
        float $pollInterval = 2.0,
        float $jobTimeout = 300.0,
        ?callable $onProgress = null,
    ): array {
        $id = $this->startCrawl($url, $options);

        return $this->wait(
            fn (?int $offset = null, ?int $limit = null) => $this->crawlStatus($id, $offset, $limit),
            $pollInterval,
            $jobTimeout,
            $onProgress,
        );
    }

    public function batch(
        array $urls,
        array $options = [],
        float $pollInterval = 2.0,
        float $jobTimeout = 300.0,
        ?callable $onProgress = null,
    ): array {
        $id = $this->startBatch($urls, $options);

        return $this->wait(
            fn (?int $offset = null, ?int $limit = null) => $this->batchStatus($id, $offset, $limit),
            $pollInterval,
            $jobTimeout,
            $onProgress,
        );
    }

    private function wait(callable $status, float $pollInterval, float $jobTimeout, ?callable $onProgress): array
    {
        $deadline = microtime(true) + $jobTimeout;

        while (true) {
            $job = $status(null, 0);
            if ($onProgress !== null) {
                $onProgress($job);
            }
            if (in_array((string) ($job['status'] ?? ''), self::TERMINAL_STATUSES, true)) {
                return $this->everyPage($status);
            }
            if (microtime(true) + $pollInterval > $deadline) {
                throw new TimeoutException(sprintf(
                    'Job did not finish within %ss. It is still running server-side; '
                    . 'poll its status directly, or pass a webhook.',
                    $jobTimeout,
                ));
            }
            usleep((int) ($pollInterval * 1_000_000));
        }
    }

    private function everyPage(callable $status): array
    {
        $pages = [];
        $offset = 0;

        while (true) {
            $job = $status($offset, null);
            array_push($pages, ...($job['pages'] ?? []));
            $following = $job['nextOffset'] ?? null;
            if (!is_int($following) || $following <= $offset) {
                return ['pages' => $pages, 'offset' => 0, 'nextOffset' => null] + $job;
            }
            $offset = $following;
        }
    }

    private function jobId(array $payload, string $key): string
    {
        foreach ([$key, 'id'] as $candidate) {
            $value = $payload[$candidate] ?? null;
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        throw new HydrafetchException('Job accepted but returned no id.', 'NO_JOB_ID', 502);
    }

    private function get(string $path, array $query = []): ?array
    {
        return $this->request('GET', $path, null, $this->compact($query));
    }

    private function post(string $path, array $body): ?array
    {
        return $this->request('POST', $path, $this->compact($body), []);
    }

    private function compact(array $values): array
    {
        return array_filter($values, static fn ($v) => $v !== null);
    }

    private function request(string $method, string $path, ?array $body, array $query): ?array
    {
        $url = $this->baseUrl . $path;
        if ($query !== []) {
            $url .= '?' . http_build_query($query);
        }

        $payload = match (true) {
            $body === null => null,
            $body === [] => '{}',
            default => json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        };

        $idempotencyKey = $method === 'POST' ? bin2hex(random_bytes(16)) : null;

        for ($attempt = 0; ; $attempt++) {
            try {
                $response = $this->send($method, $url, $payload, $idempotencyKey);
                [$status, $raw] = $response;
                $headers = $response[2] ?? [];
                $this->lastRequestId = $headers['x-request-id'] ?? $this->lastRequestId;
                $result = $this->unwrap($status, $raw, $headers);
            } catch (HydrafetchException $e) {
                $wait = $this->retryWait($e, $attempt);
                if (! $e->isRetryable() || $attempt >= $this->maxRetries || $wait === null) {
                    throw $e;
                }
                usleep((int) ($wait * 1_000_000));
                continue;
            }

            $poll = $status === self::ACCEPTED ? ($result['poll'] ?? null) : null;

            return is_string($poll) ? $this->followCallJob($poll) : $result;
        }
    }

    public function setCallJobPollMicros(int $micros): void
    {
        $this->callJobPollMicros = $micros;
    }

    private function followCallJob(string $poll): ?array
    {
        $deadline = microtime(true) + self::CALL_JOB_TIMEOUT_S;
        while (true) {
            usleep($this->callJobPollMicros);
            $job = $this->request('GET', $poll, null, []);
            $state = $job['status'] ?? null;
            if ($state === 'completed') {
                $result = $job['result'] ?? [];

                if (is_array($result) && array_key_exists('data', $result) && ($result['data'] === null || is_array($result['data']))) {
                    return $result['data'];
                }

                return is_array($result) ? $result : [];
            }
            if ($state === 'failed') {
                $error = $job['error'] ?? [];
                throw new HydrafetchException(
                    $error['message'] ?? 'The job failed.',
                    $error['code'] ?? 'JOB_FAILED',
                    (int) ($error['status'] ?? 500),
                    $job['jobId'] ?? null,
                    $error['details'] ?? null,
                );
            }
            if (microtime(true) + $this->callJobPollMicros / 1_000_000 > $deadline) {
                throw new TimeoutException(sprintf('The job did not finish in time; poll %s for its result.', $poll));
            }
        }
    }

    private function send(string $method, string $url, ?string $payload, ?string $idempotencyKey = null): array
    {
        if ($this->transport !== null) {
            return ($this->transport)($method, $url, $payload, $this->apiKey, $idempotencyKey);
        }

        $handle = curl_init($url);
        $headers = [
            'X-API-Key: ' . $this->apiKey,
            'Accept: application/json',
        ];
        if ($payload !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        if ($idempotencyKey !== null) {
            $headers[] = 'Idempotency-Key: ' . $idempotencyKey;
        }

        $responseHeaders = [];
        curl_setopt_array($handle, [
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return strlen($line);
            },
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => $this->timeout,
        ]);
        if ($payload !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $payload);
        }

        $raw = curl_exec($handle);
        $errno = curl_errno($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);
        curl_close($handle);

        if ($errno === CURLE_OPERATION_TIMEDOUT) {
            throw new TimeoutException(sprintf(
                'Request to %s timed out after %ds. Raise the timeout, or use the crawl and batch job endpoints.',
                $url,
                $this->timeout,
            ));
        }
        if ($errno !== 0) {
            throw new HydrafetchException($error, 'TRANSPORT', 500);
        }

        return [$status, is_string($raw) ? $raw : '', $responseHeaders];
    }

    private function retryWait(HydrafetchException $e, int $attempt): ?float
    {
        if ($e->retryAfter === null) {
            return mt_rand() / mt_getrandmax() * min(self::BACKOFF_CAP_S, 0.5 * 2 ** $attempt);
        }

        return $e->retryAfter > self::MAX_RETRY_WAIT_S ? null : (float) $e->retryAfter;
    }

    private function retryAfter(array $headers, mixed $details): ?int
    {
        $header = trim((string) ($headers['retry-after'] ?? ''));
        if ($header !== '' && ctype_digit($header)) {
            return (int) $header;
        }
        if (is_array($details)) {
            foreach (['retryAfterSeconds', 'retryAfter'] as $key) {
                if (is_int($details[$key] ?? null) && $details[$key] >= 0) {
                    return $details[$key];
                }
            }
        }

        return null;
    }

    private function unwrap(int $status, string $raw, array $headers = []): ?array
    {
        $payload = null;
        if ($raw !== '') {
            $decoded = json_decode($raw, true);
            $payload = is_array($decoded) ? $decoded : null;
        }

        $failed = $status >= 400 || (is_array($payload) && ($payload['success'] ?? null) === false);
        if ($failed) {
            $error = $payload['error'] ?? [];
            throw new HydrafetchException(
                $error['message'] ?? substr($raw, 0, 300),
                $error['code'] ?? 'HTTP_' . $status,
                $status,
                $payload['meta']['requestId'] ?? null,
                $error['details'] ?? null,
                $this->retryAfter($headers, $error['details'] ?? null),
            );
        }

        if (is_array($payload) && array_key_exists('data', $payload)) {
            if ($payload['data'] === null) {
                return null;
            }

            return is_array($payload['data']) ? $payload['data'] : ['data' => $payload['data']];
        }

        return $payload ?? [];
    }
}
