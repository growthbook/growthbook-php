<?php

require_once __DIR__ . '/../vendor/autoload.php';

use Growthbook\EventLoggingPlugin;
use Growthbook\ExperimentResult;
use Growthbook\FeatureResult;
use Growthbook\Growthbook;
use Growthbook\InlineExperiment;
use Growthbook\Interleave;
use Growthbook\InterleavedItem;
use Growthbook\InterleaveExposure;
use Growthbook\InterleaveResult;
use Growthbook\Plugin;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * Interleaving. The data-driven tests run tests/interleave-cases.json, the conformance cases
 * the Go SDK runs, which are not in the canonical cases.json yet.
 */
final class InterleaveTest extends TestCase
{
    private const FLAG = [
        'defaultValue' => 'popular',
        'rules' => [[
            'id' => '$interleave:search',
            'force' => ['interleave' => true],
            'coverage' => 1,
            'hashAttribute' => 'id',
            'seed' => 'search-seed',
            'hashVersion' => 2,
        ]],
    ];

    private const DEFINITION = [
        'trackingKey' => 'search-tk',
        'hashAttribute' => 'id',
        'seed' => 'search-seed',
        'variations' => [
            ['key' => 'popular', 'config' => ['list' => 'popular']],
            ['key' => 'buyers-pick', 'config' => ['list' => 'buyers']],
        ],
    ];

    private const LISTS = [
        'popular' => ['a', 'b', 'c', 'd', 'e'],
        'buyers' => ['a', 'x', 'c', 'y', 'z'],
        'fallback' => ['f1', 'f2', 'f3'],
    ];

    /** @var array<string,mixed>|null */
    private static $cases = null;

    /**
     * @return array<int|string,mixed[]>
     */
    private static function cases(string $section): array
    {
        if (self::$cases === null) {
            self::$cases = json_decode((string) file_get_contents(__DIR__ . '/interleave-cases.json'), true);
        }
        $out = [];
        foreach (self::$cases[$section] as $row) {
            $out[$row[0]] = array_slice($row, 1);
        }
        return $out;
    }

    /**
     * @return array<int|string,mixed[]>
     */
    public function teamDraftProvider(): array
    {
        return self::cases('teamDraft');
    }

    /**
     * @dataProvider teamDraftProvider
     * @param mixed[]             $a
     * @param mixed[]             $b
     * @param int[]               $firstPickers
     * @param int|null            $maxItems
     * @param array<string,mixed> $expected
     */
    public function testTeamDraft(array $a, array $b, array $firstPickers, ?int $maxItems, array $expected): void
    {
        $draft = Interleave::teamDraft(
            [$a, $b],
            ['A', 'B'],
            [Interleave::class, 'defaultItemId'],
            fn(int $round): int => $firstPickers[$round % count($firstPickers)],
            $maxItems
        );

        $this->assertSame($expected['items'], $draft['items']);
        $this->assertSame($expected['meta'], array_map(fn(InterleavedItem $i) => $i->toArray(), $draft['meta']));
    }

    /**
     * @return array<int|string,mixed[]>
     */
    public function interleaveProvider(): array
    {
        return self::cases('interleave');
    }

    /**
     * @dataProvider interleaveProvider
     * @param array<string,mixed> $env
     * @param array<string,mixed> $opts
     * @param array<string,mixed> $expected
     */
    public function testInterleave(array $env, array $opts, array $expected): void
    {
        $exposures = [];
        $gb = new Growthbook([
            'attributes' => $env['attributes'] ?? [],
            'enabled' => $env['enabled'] ?? true,
            'qaMode' => $env['qaMode'] ?? false,
            'features' => $env['payload']['features'] ?? [],
            'interleavings' => $env['payload']['interleavings'] ?? [],
            'interleaveExposureCallback' => function (InterleaveExposure $e) use (&$exposures) {
                $exposures[] = $e;
            },
        ]);
        $options = ['rankingId' => $opts['rankingId']];
        foreach (['maxItems', 'enabled'] as $key) {
            if (array_key_exists($key, $opts)) {
                $options[$key] = $opts[$key];
            }
        }
        $lists = $opts['lists'];
        $getList = function (array $config) use ($lists): array {
            if (!array_key_exists($config['list'], $lists)) {
                throw new \RuntimeException("no list {$config['list']}");
            }
            return $lists[$config['list']];
        };

        if ($expected['error'] ?? false) {
            try {
                $gb->interleave($opts['key'], $getList, $opts['fallbackConfig'], $options);
                $this->fail('Expected an exception');
            } catch (\RuntimeException $e) {
                $this->assertSame([], $exposures);
            }
            return;
        }

        $res = $gb->interleave($opts['key'], $getList, $opts['fallbackConfig'], $options);
        $this->assertSame($expected['result'], $res->result);
        $this->assertSame($expected['inExperiment'], $res->inExperiment);
        $this->assertSame($expected['variation'] ?? null, $res->variation);
        $this->assertSame($expected['trackingProps'], $res->trackingProps);
        $this->assertSame($opts['rankingId'], $res->rankingId);
        $this->assertSame($res->inExperiment, $res->reason === null);

        if ($expected['exposure'] === null) {
            $this->assertSame([], $exposures);
            return;
        }
        $this->assertCount(1, $exposures);
        $actual = $exposures[0]->toArray();
        $this->assertGreaterThan(0, $actual['timestamp']);
        unset($actual['timestamp']);
        $this->assertSame($expected['exposure'], $actual);
    }

    /**
     * @return array<int|string,mixed[]>
     */
    public function reducePayloadProvider(): array
    {
        return self::cases('reducePayload');
    }

    /**
     * @dataProvider reducePayloadProvider
     * @param array<string,mixed> $input
     * @param array<string,mixed> $expected
     */
    public function testReducePayload(array $input, array $expected): void
    {
        $options = ['attributes' => $input['attributes'] ?? []];
        foreach (['include', 'exclude', 'prerequisites'] as $key) {
            if (array_key_exists($key, $input)) {
                $options[$key] = $input[$key];
            }
        }
        $reduced = json_decode((string) json_encode(Growthbook::reducePayload($input['payload'], $options)), true);
        $this->assertEquals($expected, $reduced);
    }

    public function testReducePayloadLeavesOutMissingInterleavings(): void
    {
        $reduced = Growthbook::reducePayload(['features' => ['f' => ['defaultValue' => 1]]]);
        $this->assertArrayNotHasKey('interleavings', $reduced);
    }

    public function testReducedInterleavingsEncodeAsAnObject(): void
    {
        $reduced = Growthbook::reducePayload(['features' => [], 'interleavings' => ['search' => self::DEFINITION]]);
        $this->assertStringContainsString('"interleavings":{}', (string) json_encode($reduced));
    }

    public function testDefaultRankingIdIsAUuid(): void
    {
        $res = $this->gb()->interleave('search', $this->getList(), ['list' => 'fallback']);
        $this->assertTrue($res->inExperiment);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $res->rankingId);
        $this->assertSame($res->rankingId, $res->trackingProps['ranking_id'] ?? null);
    }

    public function testSameRankingIdReplaysTheSameList(): void
    {
        $first = $this->gb()->interleave('search', $this->getList(), ['list' => 'fallback'], ['rankingId' => 'q-42']);
        $again = $this->gb()->interleave('search', $this->getList(), ['list' => 'fallback'], ['rankingId' => 'q-42']);
        $this->assertSame($first->result, $again->result);
    }

    public function testReasons(): void
    {
        $fallback = ['list' => 'fallback'];
        $this->assertSame(InterleaveResult::REASON_DISABLED, $this->gb()->interleave('search', $this->getList(), $fallback, ['enabled' => false])->reason);
        $this->assertSame(InterleaveResult::REASON_NO_EXPERIMENT, $this->gb()->interleave('nope', $this->getList(), $fallback)->reason);
        $this->assertSame(InterleaveResult::REASON_NO_HASH_ATTRIBUTE, $this->gb()->withAttributes([])->interleave('search', $this->getList(), $fallback)->reason);
        $this->assertSame(InterleaveResult::REASON_NOT_TARGETED, $this->gb()->withFeatures([])->interleave('search', $this->getList(), $fallback)->reason);

        $failing = function (array $config): array {
            if ($config['list'] === 'buyers') {
                throw new \RuntimeException('down');
            }
            return self::LISTS[$config['list']];
        };
        $this->assertSame(InterleaveResult::REASON_RANKER_FAILED, $this->gb()->interleave('search', $failing, $fallback)->reason);

        $noIds = fn(array $config): array => [['name' => 'no id']];
        $this->assertSame(InterleaveResult::REASON_NO_ITEM_ID, $this->gb()->interleave('search', $noIds, $fallback)->reason);
    }

    public function testCustomItemIdAndObjects(): void
    {
        $toProducts = fn(array $ids): array => array_map(function (string $sku) {
            $p = new \stdClass();
            $p->sku = $sku;
            return $p;
        }, $ids);
        $getList = fn(array $config): array => $toProducts(self::LISTS[$config['list']]);

        $res = $this->gb()->interleave('search', $getList, ['list' => 'fallback'], [
            'rankingId' => 'r1',
            'getItemId' => fn(\stdClass $p): string => $p->sku,
        ]);

        $this->assertTrue($res->inExperiment);
        $this->assertSame(['a', 'b', 'x', 'c', 'd', 'y', 'e', 'z'], array_map(fn($p) => $p->sku, $res->result));
    }

    public function testDefaultItemIdReadsIdFromObjectsAndArrays(): void
    {
        $object = new \stdClass();
        $object->id = 7;
        $this->assertSame('7', Interleave::defaultItemId($object));
        $this->assertSame('a', Interleave::defaultItemId(['id' => 'a']));
        $this->assertSame('1.5', Interleave::defaultItemId(1.5));
        $this->assertSame('2', Interleave::defaultItemId(2.0));
        $this->assertSame('', Interleave::defaultItemId(['name' => 'x']));
        $this->assertSame('', Interleave::defaultItemId(true));
        $this->assertSame('', Interleave::defaultItemId(null));
    }

    public function testGetListMayReturnATraversable(): void
    {
        $getList = fn(array $config) => new \ArrayIterator(self::LISTS[$config['list']]);
        $res = $this->gb()->interleave('search', $getList, ['list' => 'fallback'], ['rankingId' => 'r1']);
        $this->assertSame(['a', 'b', 'x', 'c', 'd', 'y', 'e', 'z'], $res->result);
    }

    public function testGetListMustReturnAList(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        // The wrong return type is the point
        // @phpstan-ignore-next-line
        $this->gb()->interleave('search', fn(array $config) => 'nope', ['list' => 'fallback']);
    }

    public function testEventProperties(): void
    {
        $res = $this->gb()->interleave('search', $this->getList(), ['list' => 'fallback'], ['rankingId' => 'r1']);
        $this->assertSame(
            ['item_id' => 'b', 'experiment_id' => 'search-tk', 'ranking_id' => 'r1'],
            $res->eventProperties('b')
        );

        $off = $this->gb()->interleave('search', $this->getList(), ['list' => 'fallback'], ['enabled' => false]);
        $this->assertSame(['item_id' => 'b'], $off->eventProperties('b'));
    }

    public function testExposureIsLoggedToEventLoggingPlugins(): void
    {
        $plugin = new InterleaveEventRecorder();
        $gb = $this->gb()->withInterleaveExposureCallback(null);
        $gb->addPlugin($plugin);

        $gb->interleave('search', $this->getList(), ['list' => 'fallback'], ['rankingId' => 'r1']);

        $this->assertCount(1, $plugin->events);
        [$name, $properties, $attributes] = $plugin->events[0];
        $this->assertSame(Interleave::EVENT_EXPOSURE, $name);
        $this->assertSame('search-tk', $properties['experimentId']);
        $this->assertSame('r1', $properties['rankingId']);
        $this->assertSame('u1', $properties['hashValue']);
        $this->assertCount(8, $properties['items']);
        $this->assertSame(['id' => 'u1'], $attributes);
    }

    public function testExposureCallbackExceptionNeverBreaksServing(): void
    {
        $gb = $this->gb()->withInterleaveExposureCallback(function () {
            throw new \RuntimeException('warehouse down');
        });
        // No logger: unlike the tracking callback, the exception is still swallowed
        $res = $gb->interleave('search', $this->getList(), ['list' => 'fallback'], ['rankingId' => 'r1']);
        $this->assertTrue($res->inExperiment);
    }

    public function testWarnsOnceWhenNothingRecordsExposures(): void
    {
        $property = new \ReflectionProperty(Growthbook::class, 'warnedNoInterleaveConsumer');
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $property->setValue(null, false);

        $logs = [];
        $logger = new class ($logs) extends AbstractLogger {
            /** @var array<int,string> */
            private $logs;

            /** @param array<int,string> $logs */
            public function __construct(array &$logs)
            {
                $this->logs = &$logs;
            }

            /**
             * @param mixed $level
             * @param string|\Stringable $message
             * @param array<mixed> $context
             */
            public function log($level, $message, array $context = []): void
            {
                $this->logs[] = "$level: $message";
            }
        };
        $gb = $this->gb()->withInterleaveExposureCallback(null);
        $gb->setLogger($logger);

        $gb->interleave('search', $this->getList(), ['list' => 'fallback']);
        $gb->interleave('search', $this->getList(), ['list' => 'fallback']);

        $warnings = array_filter($logs, fn($l) => str_contains($l, 'not being recorded'));
        $this->assertCount(1, $warnings);
    }

    public function testUnknownOptionRaisesANotice(): void
    {
        $notices = [];
        set_error_handler(function (int $errno, string $message) use (&$notices) {
            $notices[] = $message;
            return true;
        }, E_USER_NOTICE);
        try {
            $this->gb()->interleave('search', $this->getList(), ['list' => 'fallback'], ['maxitems' => 2]);
        } finally {
            restore_error_handler();
        }
        $this->assertSame(['Unknown interleave options: maxitems'], $notices);
    }

    public function testGetInterleaveRankers(): void
    {
        $gb = $this->gb()->withInterleavings([
            'search' => self::DEFINITION,
            'no-flag' => self::DEFINITION,
            'one-ranker' => ['variations' => [['key' => 'only']]] + self::DEFINITION,
        ])->withFeatures([
            '$interleave:search' => self::FLAG,
            '$interleave:one-ranker' => self::FLAG,
        ]);

        $expected = [
            ['key' => 'popular', 'config' => ['list' => 'popular']],
            ['key' => 'buyers-pick', 'config' => ['list' => 'buyers']],
        ];
        $this->assertSame(['search' => $expected], $gb->getInterleaveRankers());
        $this->assertSame($expected, $gb->getInterleaveRankersForKey('search'));
        $this->assertSame([], $gb->getInterleaveRankersForKey('no-flag'));
        $this->assertSame([], $gb->getInterleaveRankersForKey('one-ranker'));
        $this->assertSame([], $gb->getInterleaveRankersForKey('missing'));
    }

    public function testInitializeLoadsAndCachesInterleavings(): void
    {
        $cache = new InterleaveArrayCache();
        [$client, $factory] = $this->makeHttp((string) json_encode([
            'features' => ['$interleave:search' => self::FLAG],
            'interleavings' => ['search' => self::DEFINITION],
        ]));

        $gb = new Growthbook(['httpClient' => $client, 'requestFactory' => $factory, 'cache' => $cache, 'attributes' => ['id' => 'u1']]);
        $gb->initialize('sdk-abc');
        $this->assertSame(['search' => self::DEFINITION], $gb->getInterleavings());
        $this->assertTrue($gb->interleave('search', $this->getList(), ['list' => 'fallback'])->inExperiment);

        // A fresh cache entry is loaded without a request
        $cached = new Growthbook(['cache' => $cache]);
        $cached->initialize('sdk-abc');
        $this->assertSame(['search' => self::DEFINITION], $cached->getInterleavings());
    }

    public function testInitializeDecryptsInterleavings(): void
    {
        $key = base64_encode(random_bytes(16));
        $encrypt = function (array $data) use ($key): string {
            $iv = random_bytes(16);
            return base64_encode($iv) . '.' . openssl_encrypt((string) json_encode($data), 'aes-128-cbc', (string) base64_decode($key), 0, $iv);
        };
        [$client, $factory] = $this->makeHttp((string) json_encode([
            'features' => [],
            'encryptedFeatures' => $encrypt(['$interleave:search' => self::FLAG]),
            'encryptedInterleavings' => $encrypt(['search' => self::DEFINITION]),
        ]));

        $gb = new Growthbook(['httpClient' => $client, 'requestFactory' => $factory]);
        $gb->initialize('sdk-abc', '', $key);
        $this->assertSame(['search' => self::DEFINITION], $gb->getInterleavings());
    }

    public function testUndecryptableInterleavingsDoNotFailTheFeatures(): void
    {
        [$client, $factory] = $this->makeHttp((string) json_encode([
            'features' => ['$interleave:search' => self::FLAG],
            'encryptedInterleavings' => 'garbage',
        ]));

        $gb = new Growthbook(['httpClient' => $client, 'requestFactory' => $factory, 'interleavings' => ['old' => self::DEFINITION]]);
        $gb->initialize('sdk-abc', '', base64_encode(random_bytes(16)));
        $this->assertArrayHasKey('$interleave:search', $gb->getFeatures());
        $this->assertSame([], $gb->getInterleavings());
    }

    public function testAPayloadWithoutInterleavingsClearsThem(): void
    {
        [$client, $factory] = $this->makeHttp((string) json_encode(['features' => []]));
        $gb = new Growthbook(['httpClient' => $client, 'requestFactory' => $factory, 'interleavings' => ['search' => self::DEFINITION]]);
        $gb->initialize('sdk-abc');
        $this->assertSame([], $gb->getInterleavings());
    }

    public function testDefaultItemIdUsesAPublicGetId(): void
    {
        $entity = new class () {
            /** @var string */
            private $id = 'sku-1';

            public function getId(): string
            {
                return $this->id;
            }
        };
        $this->assertSame('sku-1', Interleave::defaultItemId($entity));
    }

    public function testInterleavingsDecodedAsObjectsWork(): void
    {
        $definitions = json_decode((string) json_encode(['search' => self::DEFINITION]));
        $this->assertInstanceOf(\stdClass::class, $definitions);
        $gb = $this->gb()->withInterleavings($definitions);

        $this->assertSame(['search' => self::DEFINITION], $gb->getInterleavings());
        $this->assertTrue($gb->interleave('search', $this->getList(), ['list' => 'fallback'])->inExperiment);
    }

    /**
     * @return array<string,array{0:float,1:string}>
     */
    public function jsNumberProvider(): array
    {
        // Expected values are what JS String() gives
        return [
            'integral' => [100.0, '100'],
            'fraction' => [0.1 + 0.2, '0.30000000000000004'],
            'small plain' => [0.000001, '0.000001'],
            'small exponent' => [1e-7, '1e-7'],
            'small exponent with digits' => [-2.5e-8, '-2.5e-8'],
            'large plain' => [1e20, '100000000000000000000'],
            'large rounded' => [123456789012345680000.0, '123456789012345680000'],
            'large exponent' => [1.5e21, '1.5e+21'],
            'denormal' => [5e-324, '5e-324'],
        ];
    }

    /**
     * @dataProvider jsNumberProvider
     */
    public function testNumbersFormatLikeJs(float $value, string $expected): void
    {
        $this->assertSame($expected, Interleave::defaultItemId($value));
        $this->assertSame($expected, Interleave::hashValue($value));
    }

    /**
     * @dataProvider jsNumberProvider
     */
    public function testFloatHashAttributesBucketLikeJs(float $value, string $expected): void
    {
        $gb = new Growthbook([
            'attributes' => ['id' => $value],
            'features' => ['f' => ['defaultValue' => 0, 'rules' => [['variations' => [0, 1], 'hashVersion' => 2, 'seed' => 's']]]],
        ]);
        $this->assertSame($expected, $gb->getFeature('f')->experimentResult?->hashValue);
    }

    public function testInitializeIgnoresACacheEntryFromBeforeInterleavings(): void
    {
        $url = 'https://cdn.growthbook.io/api/features/sdk-abc';
        $cache = new InterleaveArrayCache();
        // What the previous SDK version cached, under its key
        $cache->set(md5($url . 'v2'), json_encode(['features' => [], 'savedGroups' => [], 'expiresAt' => time() + 60]));
        [$client, $factory] = $this->makeHttp((string) json_encode([
            'features' => ['$interleave:search' => self::FLAG],
            'interleavings' => ['search' => self::DEFINITION],
        ]));

        $gb = new Growthbook(['httpClient' => $client, 'requestFactory' => $factory, 'cache' => $cache]);
        $gb->initialize('sdk-abc');
        $this->assertSame(['search' => self::DEFINITION], $gb->getInterleavings());
    }

    public function testRemoteEvalCachesAndClearsInterleavings(): void
    {
        $cache = new InterleaveArrayCache();
        [$client, $factory] = $this->makeHttp((string) json_encode([
            'features' => ['$interleave:search' => self::FLAG],
            'interleavings' => ['search' => self::DEFINITION],
        ]));
        $options = ['httpClient' => $client, 'requestFactory' => $factory, 'cache' => $cache, 'remoteEval' => true, 'attributes' => ['id' => 'u1']];

        $gb = new Growthbook($options);
        $gb->initialize('sdk-abc', 'https://proxy.example');
        $this->assertSame(['search' => self::DEFINITION], $gb->getInterleavings());

        // A cache hit restores them
        $cached = new Growthbook(['cache' => $cache, 'remoteEval' => true, 'attributes' => ['id' => 'u1']]);
        $cached->initialize('sdk-abc', 'https://proxy.example');
        $this->assertSame(['search' => self::DEFINITION], $cached->getInterleavings());

        // A response with features and no interleavings clears them
        [$client, $factory] = $this->makeHttp((string) json_encode(['features' => []]));
        $gb->setHttpClient($client, $factory);
        $gb->setCache(new InterleaveArrayCache());
        $gb->setAttributes(['id' => 'u2']);
        $this->assertSame([], $gb->getInterleavings());
    }

    public function testWithInterleavingsLeavesTheOriginalAlone(): void
    {
        $gb = new Growthbook();
        $copy = $gb->withInterleavings(['search' => self::DEFINITION]);
        $this->assertSame([], $gb->getInterleavings());
        $this->assertSame(['search' => self::DEFINITION], $copy->getInterleavings());
    }

    private function gb(): Growthbook
    {
        return new Growthbook([
            'attributes' => ['id' => 'u1'],
            'features' => ['$interleave:search' => self::FLAG],
            'interleavings' => ['search' => self::DEFINITION],
            'interleaveExposureCallback' => function () {},
        ]);
    }

    /**
     * @return \Closure(array<mixed>):array<int,string>
     */
    private function getList(): \Closure
    {
        return fn(array $config): array => self::LISTS[$config['list']];
    }

    /**
     * @return array{0:\Psr\Http\Client\ClientInterface,1:\Psr\Http\Message\RequestFactoryInterface}
     */
    private function makeHttp(string $body): array
    {
        $stream = $this->createMock(\Psr\Http\Message\StreamInterface::class);
        $stream->method('getContents')->willReturn($body);

        $response = $this->createMock(\Psr\Http\Message\ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('getBody')->willReturn($stream);
        $response->method('hasHeader')->willReturn(false);

        $client = $this->createMock(\Psr\Http\Client\ClientInterface::class);
        $client->method('sendRequest')->willReturn($response);

        $request = $this->createMock(\Psr\Http\Message\RequestInterface::class);
        $request->method('withHeader')->willReturnSelf();
        // Set explicitly: psr/http-message 1.0 (the --prefer-lowest CI job) declares no return
        // types, so an unconfigured getBody() returns null and remote eval's body write throws
        $request->method('getBody')->willReturn($this->createMock(\Psr\Http\Message\StreamInterface::class));
        $factory = $this->createMock(\Psr\Http\Message\RequestFactoryInterface::class);
        $factory->method('createRequest')->willReturn($request);

        return [$client, $factory];
    }
}

final class InterleaveEventRecorder implements Plugin, EventLoggingPlugin
{
    /** @var array<int,array{0:string,1:array<string,mixed>,2:array<string,mixed>}> */
    public $events = [];

    public function initialize(string $clientKey): void {}

    public function onExperimentViewed(InlineExperiment $experiment, ExperimentResult $result, array $attributes): void {}

    public function onFeatureEvaluated(string $featureKey, FeatureResult $result, array $attributes): void {}

    public function onLogEvent(string $eventName, array $properties, array $attributes): void
    {
        $this->events[] = [$eventName, $properties, $attributes];
    }

    public function close(): void {}
}

final class InterleaveArrayCache implements \Psr\SimpleCache\CacheInterface
{
    /** @var array<string,mixed> */
    private $data = [];

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->data[$key] ?? $default;
    }

    public function set(string $key, mixed $value, int|\DateInterval|null $ttl = null): bool
    {
        $this->data[$key] = $value;
        return true;
    }

    public function delete(string $key): bool
    {
        unset($this->data[$key]);
        return true;
    }

    public function clear(): bool
    {
        $this->data = [];
        return true;
    }

    /**
     * @param iterable<string> $keys
     * @return iterable<string,mixed>
     */
    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $out = [];
        foreach ($keys as $key) {
            $out[$key] = $this->get($key, $default);
        }
        return $out;
    }

    /**
     * @param iterable<string,mixed> $values
     */
    public function setMultiple(iterable $values, int|\DateInterval|null $ttl = null): bool
    {
        foreach ($values as $key => $value) {
            $this->set($key, $value);
        }
        return true;
    }

    /**
     * @param iterable<string> $keys
     */
    public function deleteMultiple(iterable $keys): bool
    {
        foreach ($keys as $key) {
            $this->delete($key);
        }
        return true;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->data);
    }
}
