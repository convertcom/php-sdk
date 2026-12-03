<?php

declare(strict_types=1);

namespace ConvertSdk\Tests;

use ConvertSdk\ApiManager;
use ConvertSdk\Config\DefaultConfig;
use ConvertSdk\Enums\LogLevel;
use ConvertSdk\Event\Interfaces\EventManagerInterface;
use ConvertSdk\Interfaces\LogManagerInterface;
use ConvertSdk\Interfaces\LogMethodMapInterface;
use ConvertSdk\Utils\ObjectUtils;
use Http\Mock\Client as MockHttpClient;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use OpenAPI\Client\Config;
use OpenAPI\Client\Model\ConfigResponseData;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Retry of a failed config fetch in {@see ApiManager::getConfig()}.
 *
 * getConfig makes up to 3 attempts and retries only a PSR-18 client exception
 * or an HTTP status of 500 to 599. getConfigForExperience makes 1 attempt.
 * Every failing run here sleeps the real back-off (about 0.4 s), which keeps
 * the tests on the production code path.
 */
class ApiManagerConfigRetryTest extends TestCase
{
    private const HOST = 'http://localhost';
    private const PORT = 8092;

    private MockHttpClient $mockHttpClient;
    private Psr17Factory $psr17Factory;
    private object $logger;
    private ApiManager $apiManager;

    protected function setUp(): void
    {
        $this->mockHttpClient = new MockHttpClient();
        $this->psr17Factory = new Psr17Factory();
        $this->logger = $this->buildRecordingLogger();

        $testConfig = json_decode((string) file_get_contents(__DIR__ . '/test-config.json'), true);
        $mergedConfig = ObjectUtils::objectDeepMerge($testConfig, DefaultConfig::getDefault());
        $overrides = [
            'api' => [
                'endpoint' => [
                    'config' => self::HOST . ':' . self::PORT,
                    'track' => self::HOST . ':' . self::PORT,
                ],
            ],
            'mapper' => null,
        ];
        $finalConfig = ObjectUtils::objectDeepMerge($mergedConfig, $overrides);
        unset($finalConfig['sdkKey']);
        $finalConfig['data'] = new ConfigResponseData($finalConfig['data']);

        $this->apiManager = new ApiManager(
            new Config($finalConfig),
            $this->createMock(EventManagerInterface::class),
            $this->logger,
            $this->mockHttpClient,
            $this->psr17Factory,
            $this->psr17Factory
        );
    }

    /**
     * A logger that records every call by level, so a test counts warn and
     * error calls exactly instead of relying on mock expectations.
     */
    private function buildRecordingLogger(): object
    {
        return new class () implements LogManagerInterface {
            /** @var array<string, list<array<int, mixed>>> */
            public array $calls = ['trace' => [], 'debug' => [], 'info' => [], 'warn' => [], 'error' => []];

            public function log(LogLevel $level, mixed ...$args): void
            {
            }

            public function trace(mixed ...$args): void
            {
                $this->calls['trace'][] = $args;
            }

            public function debug(mixed ...$args): void
            {
                $this->calls['debug'][] = $args;
            }

            public function info(mixed ...$args): void
            {
                $this->calls['info'][] = $args;
            }

            public function warn(mixed ...$args): void
            {
                $this->calls['warn'][] = $args;
            }

            public function error(mixed ...$args): void
            {
                $this->calls['error'][] = $args;
            }

            public function addClient(mixed $client = null, ?LogLevel $level = null, ?LogMethodMapInterface $methodMap = null): void
            {
            }

            public function setClientLevel(LogLevel $level, mixed $client = null): void
            {
            }
        };
    }

    private function networkException(): \Http\Client\Exception\NetworkException
    {
        return new \Http\Client\Exception\NetworkException(
            'Connection refused',
            $this->psr17Factory->createRequest('GET', self::HOST)
        );
    }

    private function jsonResponse(int $status, string $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], $body);
    }

    private function queueStatuses(int $status, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->mockHttpClient->addResponse($this->jsonResponse($status, '{"error":"failed"}'));
        }
    }

    private function warnCount(): int
    {
        return count($this->logger->calls['warn']);
    }

    private function errorCount(): int
    {
        return count($this->logger->calls['error']);
    }

    #[Test]
    public function clientExceptionTwiceThenConfigReturnsAfterThreeRequests(): void
    {
        $this->mockHttpClient->addException($this->networkException());
        $this->mockHttpClient->addException($this->networkException());
        $this->mockHttpClient->addResponse($this->jsonResponse(200, (string) json_encode([
            'data' => [
                'account_id' => '999',
                'project' => ['id' => '888', 'key' => 'test-project'],
                'experiences' => [],
                'features' => [],
                'segments' => [],
                'audiences' => [],
                'goals' => [],
                'locations' => [],
            ],
        ])));

        $result = $this->apiManager->getConfig();

        $this->assertInstanceOf(ConfigResponseData::class, $result);
        $this->assertSame('999', (string) $result->getAccountId());
        $this->assertCount(3, $this->mockHttpClient->getRequests());
        $this->assertSame(2, $this->warnCount());
        $this->assertSame(0, $this->errorCount());
    }

    #[Test]
    public function status503OnEveryAttemptThrowsAfterThreeRequests(): void
    {
        $this->queueStatuses(503, 3);

        try {
            $this->apiManager->getConfig();
            $this->fail('Expected a RuntimeException after the third failed attempt');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Config fetch failed: HTTP 503', $e->getMessage());
            $this->assertSame(503, $e->getCode());
        }

        $this->assertCount(3, $this->mockHttpClient->getRequests());
        $this->assertSame(2, $this->warnCount());
        $this->assertSame(1, $this->errorCount());
    }

    #[Test]
    public function clientExceptionOnEveryAttemptThrowsTodaysExceptionAfterThreeRequests(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->mockHttpClient->addException($this->networkException());
        }

        try {
            $this->apiManager->getConfig();
            $this->fail('Expected a RuntimeException after the third failed attempt');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Failed to fetch config', $e->getMessage());
            $this->assertInstanceOf(\Http\Client\Exception\NetworkException::class, $e->getPrevious());
        }

        $this->assertCount(3, $this->mockHttpClient->getRequests());
        $this->assertSame(2, $this->warnCount());
        $this->assertSame(1, $this->errorCount());
    }

    #[Test]
    public function status404IsFinalAfterOneRequest(): void
    {
        $this->queueStatuses(404, 1);

        try {
            $this->apiManager->getConfig();
            $this->fail('Expected a RuntimeException for a 404');
        } catch (\RuntimeException $e) {
            $this->assertSame(404, $e->getCode());
        }

        $this->assertCount(1, $this->mockHttpClient->getRequests());
        $this->assertSame(0, $this->warnCount());
        $this->assertSame(1, $this->errorCount());
    }

    #[Test]
    public function status200WithInvalidJsonIsFinalAfterOneRequest(): void
    {
        $this->mockHttpClient->addResponse($this->jsonResponse(200, 'this is not json {'));

        $result = $this->apiManager->getConfig();

        // Today an undecodable body becomes an empty ConfigResponseData.
        $this->assertEquals(new ConfigResponseData([]), $result);
        $this->assertCount(1, $this->mockHttpClient->getRequests());
        $this->assertSame(0, $this->warnCount());
        $this->assertSame(0, $this->errorCount());
    }

    #[Test]
    public function getConfigForExperienceWith503MakesOneRequestAndLogsOneError(): void
    {
        $this->queueStatuses(503, 1);

        try {
            $this->apiManager->getConfigForExperience('exp-1');
            $this->fail('Expected a RuntimeException for a 503');
        } catch (\RuntimeException $e) {
            $this->assertSame(503, $e->getCode());
        }

        $this->assertCount(1, $this->mockHttpClient->getRequests());
        $this->assertSame(0, $this->warnCount());
        $this->assertSame(1, $this->errorCount());
    }

    #[Test]
    public function getConfigForExperienceWithClientExceptionMakesOneRequest(): void
    {
        $this->mockHttpClient->addException($this->networkException());

        try {
            $this->apiManager->getConfigForExperience('exp-1');
            $this->fail('Expected a RuntimeException for a client exception');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Failed to fetch config', $e->getMessage());
        }

        $this->assertCount(1, $this->mockHttpClient->getRequests());
        $this->assertSame(0, $this->warnCount());
        $this->assertSame(1, $this->errorCount());
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function retriedStatusProvider(): array
    {
        return [
            '500 lower bound' => [500],
            '502' => [502],
            '599 upper bound' => [599],
        ];
    }

    #[DataProvider('retriedStatusProvider')]
    public function testStatusInFiveHundredRangeIsRetried(int $status): void
    {
        $this->queueStatuses($status, 3);

        try {
            $this->apiManager->getConfig();
            $this->fail('Expected a RuntimeException');
        } catch (\RuntimeException $e) {
            $this->assertSame($status, $e->getCode());
        }

        $this->assertCount(3, $this->mockHttpClient->getRequests());
        $this->assertSame(2, $this->warnCount());
        $this->assertSame(1, $this->errorCount());
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function finalStatusProvider(): array
    {
        return [
            '301 redirect' => [301],
            '400' => [400],
            '429' => [429],
            '499 just below the range' => [499],
            '600 just above the range' => [600],
        ];
    }

    #[DataProvider('finalStatusProvider')]
    public function testStatusOutsideFiveHundredRangeIsFinal(int $status): void
    {
        $this->queueStatuses($status, 1);

        try {
            $this->apiManager->getConfig();
            $this->fail('Expected a RuntimeException');
        } catch (\RuntimeException $e) {
            $this->assertSame($status, $e->getCode());
        }

        $this->assertCount(1, $this->mockHttpClient->getRequests());
        $this->assertSame(0, $this->warnCount());
        $this->assertSame(1, $this->errorCount());
    }
}
