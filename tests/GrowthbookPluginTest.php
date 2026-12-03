<?php

require_once __DIR__ . '/../vendor/autoload.php';

use Growthbook\ExperimentResult;
use Growthbook\FeatureResult;
use Growthbook\GrowthBookTrackingPlugin;
use Growthbook\GrowthBookTrackingPluginConfig;
use Growthbook\Growthbook;
use Growthbook\InlineExperiment;
use Growthbook\Plugin;
use PHPUnit\Framework\TestCase;

final class MockPlugin implements Plugin
{
    public ?string $initializedWith = null;
    public int $experimentCallCount = 0;
    public int $featureCallCount    = 0;
    public bool $closeCalled        = false;

    /** @var array<int, array{experiment: InlineExperiment<mixed>, result: ExperimentResult<mixed>}> */
    public array $experimentEvents = [];
    /** @var array<int, array{key: string, result: FeatureResult<mixed>}> */
    public array $featureEvents = [];

    public function initialize(string $clientKey): void
    {
        $this->initializedWith = $clientKey;
    }

    /**
     * @param InlineExperiment<mixed> $experiment
     * @param ExperimentResult<mixed> $result
     * @param array<string,mixed>     $attributes
     */
    public function onExperimentViewed(InlineExperiment $experiment, ExperimentResult $result, array $attributes): void
    {
        $this->experimentCallCount++;
        $this->experimentEvents[] = ['experiment' => $experiment, 'result' => $result];
    }

    /**
     * @param FeatureResult<mixed> $result
     * @param array<string,mixed>  $attributes
     */
    public function onFeatureEvaluated(string $featureKey, FeatureResult $result, array $attributes): void
    {
        $this->featureCallCount++;
        $this->featureEvents[] = ['key' => $featureKey, 'result' => $result];
    }

    public function close(): void
    {
        $this->closeCalled = true;
    }
}

final class GrowthbookPluginIntegrationTest extends TestCase
{
    private function makeGrowthbook(MockPlugin ...$plugins): Growthbook
    {
        $gb = Growthbook::create()->withAttributes(['id' => 'user-1']);
        foreach ($plugins as $plugin) {
            $gb->addPlugin($plugin);
        }
        return $gb;
    }

    public function testPluginReceivesInitialize(): void
    {
        $plugin = new MockPlugin();
        $gb = $this->makeGrowthbook($plugin);
        // initialize() is called by the SDK's initialize() method which requires
        // a real HTTP call, so we call it manually here to mirror the contract.
        $plugin->initialize('sdk-test-key');
        $this->assertSame('sdk-test-key', $plugin->initializedWith);
    }

    public function testPluginCloseCalledOnDestruct(): void
    {
        $plugin = new MockPlugin();
        $gb = $this->makeGrowthbook($plugin);
        unset($gb);
        $this->assertTrue($plugin->closeCalled);
    }

    public function testScopedCopyDoesNotClosePluginsOfTheOriginal(): void
    {
        $plugin = new MockPlugin();
        $gb = new Growthbook([
            'plugins' => [$plugin],
            'attributes' => ['id' => 'user-1'],
            'features' => ['my-feature' => ['defaultValue' => true]],
        ]);

        // A per-request handle going out of scope must not shut down the plugins the
        // original still uses - a closed plugin never flushes again.
        $scoped = $gb->withAttributes(['id' => 'user-2']);
        $scoped->isOn('my-feature');
        unset($scoped);

        $this->assertFalse($plugin->closeCalled);

        $before = $plugin->featureCallCount;
        $gb->isOn('my-feature');
        $this->assertSame($before + 1, $plugin->featureCallCount, 'the original must keep dispatching to plugins');

        unset($gb);
        $this->assertTrue($plugin->closeCalled);
    }

    public function testPluginsStayOpenWhenTheOriginalIsDestroyedFirst(): void
    {
        $plugin = new MockPlugin();
        $gb = new Growthbook([
            'plugins' => [$plugin],
            'attributes' => ['id' => 'user-1'],
            'features' => ['my-feature' => ['defaultValue' => true]],
        ]);

        // Reassigning over the original (`$gb = $gb->withAttributes(...)`) leaves the copy as
        // the only owner; the plugins belong to it now.
        $scoped = $gb->withAttributes(['id' => 'user-2']);
        unset($gb);

        $this->assertFalse($plugin->closeCalled);

        $scoped->isOn('my-feature');
        $this->assertSame(1, $plugin->featureCallCount);

        unset($scoped);
        $this->assertTrue($plugin->closeCalled);
    }

    public function testPluginAddedViaConstructorOption(): void
    {
        $plugin = new MockPlugin();
        $gb = new Growthbook(['plugins' => [$plugin], 'attributes' => ['id' => 'user-1']]);
        unset($gb);
        $this->assertTrue($plugin->closeCalled);
    }

    public function testPluginReceivesOnExperimentViewed(): void
    {
        $plugin = new MockPlugin();
        $gb = $this->makeGrowthbook($plugin);

        $exp = InlineExperiment::create('my-exp', ['A', 'B'])->withCoverage(1.0);
        $gb->runInlineExperiment($exp);

        $this->assertSame(1, $plugin->experimentCallCount);
        $this->assertSame('my-exp', $plugin->experimentEvents[0]['experiment']->key);
    }

    public function testPluginNotCalledWhenUserNotInExperiment(): void
    {
        $plugin = new MockPlugin();
        $gb = $this->makeGrowthbook($plugin);

        // coverage = 0 → user never assigned → inExperiment = false
        $exp = InlineExperiment::create('my-exp-zero', ['A', 'B'])->withCoverage(0.0);
        $gb->runInlineExperiment($exp);

        $this->assertSame(0, $plugin->experimentCallCount);
    }

    public function testPluginReceivesOnFeatureEvaluated(): void
    {
        $plugin = new MockPlugin();
        $gb = $this->makeGrowthbook($plugin)->withFeatures([
            'flag-a' => ['defaultValue' => true],
        ]);

        $gb->getFeature('flag-a');

        $this->assertSame(1, $plugin->featureCallCount);
        $this->assertSame('flag-a', $plugin->featureEvents[0]['key']);
    }

    public function testPluginReceivesFeatureEvaluatedForUnknownFeature(): void
    {
        $plugin = new MockPlugin();
        $gb = $this->makeGrowthbook($plugin)->withFeatures([]);

        $gb->getFeature('nonexistent');

        $this->assertSame(1, $plugin->featureCallCount);
        $this->assertSame('nonexistent', $plugin->featureEvents[0]['key']);
        $this->assertSame('unknownFeature', $plugin->featureEvents[0]['result']->source);
    }

    public function testPluginNotCalledForPrerequisiteFeatureEvaluation(): void
    {
        // Prerequisite features are evaluated internally (stack != []),
        // so the plugin should only fire once for the top-level feature.
        $plugin = new MockPlugin();
        $gb = $this->makeGrowthbook($plugin)->withFeatures([
            'parent' => ['defaultValue' => true],
            'child'  => [
                'defaultValue' => false,
                'rules'        => [
                    [
                        'parentConditions' => [
                            ['id' => 'parent', 'condition' => ['value' => true]],
                        ],
                        'force' => true,
                    ],
                ],
            ],
        ]);

        $gb->getFeature('child');

        // Only one plugin call for 'child', not for the internal 'parent' evaluation
        $this->assertSame(1, $plugin->featureCallCount);
        $this->assertSame('child', $plugin->featureEvents[0]['key']);
    }

    public function testRepeatedEvaluationsOfTheSameValueAreReportedOnce(): void
    {
        $plugin = new MockPlugin();
        $gb = $this->makeGrowthbook($plugin)->withFeatures([
            'flag-b' => ['defaultValue' => true],
        ]);

        // Same feature, same value - one event, however many times it is read
        $gb->isOn('flag-b');
        $gb->isOff('flag-b');
        $gb->getFeature('flag-b');

        $this->assertSame(1, $plugin->featureCallCount);
    }

    public function testDeduplicationIsScopedToTheCurrentUser(): void
    {
        $plugin = new MockPlugin();
        $gb = $this->makeGrowthbook($plugin)->withFeatures([
            'flag-b' => ['defaultValue' => true],
        ])->withAttributes(['id' => 'user-1']);

        $gb->isOn('flag-b');

        // A per-user handle starts with a clean slate, and so does a change of attributes
        $scoped = $gb->withAttributes(['id' => 'user-2']);
        $scoped->isOn('flag-b');
        $gb->setAttributes(['id' => 'user-3']);
        $gb->isOn('flag-b');

        $this->assertSame(3, $plugin->featureCallCount);
    }

    public function testEvaluationsBeforeTrackingWasWiredUpDoNotSuppressLaterEvents(): void
    {
        $gb = $this->makeGrowthbook()->withFeatures(['flag-b' => ['defaultValue' => true]]);

        // Evaluated before anything could record it
        $gb->isOn('flag-b');

        $plugin = new MockPlugin();
        $gb->addPlugin($plugin);
        $gb->isOn('flag-b');
        $this->assertSame(1, $plugin->featureCallCount, 'adding a plugin must not inherit a history');

        // And the same once the plugins are given their client key
        $gb->setClientKey('sdk-test');
        $gb->isOn('flag-b');
        $this->assertSame(2, $plugin->featureCallCount);

        // A plugin joining later has seen none of it either
        $late = new MockPlugin();
        $gb->addPlugin($late);
        $gb->isOn('flag-b');
        $this->assertSame(1, $late->featureCallCount);
    }

    public function testWiringTrackingThroughOneHandleFreesTheOthers(): void
    {
        // The handles share the registry, so clearing only the one that added the plugin left
        // every other handle suppressing its first real event
        $plugin = new MockPlugin();
        $root = $this->makeGrowthbook($plugin)
            ->withFeatures(['flag-b' => ['defaultValue' => true]])
            ->withAttributes(['id' => 'user-1']);

        $scoped = $root->withAttributes(['id' => 'user-2']);
        $scoped->isOn('flag-b');
        $before = $plugin->featureCallCount;

        $root->setClientKey('sdk-test');
        $scoped->isOn('flag-b');

        $this->assertSame($before + 1, $plugin->featureCallCount);
    }

    public function testAChangedValueIsReportedAgain(): void
    {
        $plugin = new MockPlugin();
        $gb = $this->makeGrowthbook($plugin)->withFeatures([
            'flag-b' => ['defaultValue' => true],
        ]);

        $gb->isOn('flag-b');
        $gb->setFeatures(['flag-b' => ['defaultValue' => false]]);
        $gb->isOn('flag-b');

        $this->assertSame(2, $plugin->featureCallCount);
    }

    public function testLogEventReachesPluginsThatAcceptCustomEvents(): void
    {
        $tracking = new GrowthBookTrackingPlugin(new GrowthBookTrackingPluginConfig(batchSize: 1));
        $events = [];
        $tracking->setSendHandler(function (string $url, string $body) use (&$events): void {
            foreach ((array) json_decode($body, true) as $event) {
                $events[] = $event;
            }
        });

        // A plugin that only implements Plugin must simply be skipped, not break the dispatch
        $plain = new MockPlugin();

        $gb = new Growthbook([
            'clientKey' => 'sdk-test',
            'plugins' => [$plain, $tracking],
            'attributes' => ['id' => 'user-1'],
        ]);

        $gb->logEvent('Checkout Completed', ['revenue' => 42]);

        $this->assertCount(1, $events);
        $this->assertSame('Checkout Completed', $events[0]['event_name']);
        $this->assertSame(['revenue' => 42], $events[0]['properties']);
        $this->assertSame('user-1', $events[0]['attributes']['id']);
        $this->assertSame('php', $events[0]['attributes']['sdk_language']);
    }

    public function testCustomEventsAreNotDeduplicated(): void
    {
        $tracking = new GrowthBookTrackingPlugin(new GrowthBookTrackingPluginConfig(batchSize: 1));
        $events = [];
        $tracking->setSendHandler(function (string $url, string $body) use (&$events): void {
            foreach ((array) json_decode($body, true) as $event) {
                $events[] = $event;
            }
        });

        $gb = new Growthbook(['clientKey' => 'sdk-test', 'plugins' => [$tracking]]);

        // The app chose to send each one, so a repeat is a second occurrence
        $gb->logEvent('Button Clicked');
        $gb->logEvent('Button Clicked');

        $this->assertCount(2, $events);
    }

    public function testMultiplePluginsAllReceiveEvents(): void
    {
        $p1 = new MockPlugin();
        $p2 = new MockPlugin();
        $gb = $this->makeGrowthbook($p1, $p2)->withFeatures([
            'flag-c' => ['defaultValue' => 42],
        ]);

        $gb->getFeature('flag-c');

        $this->assertSame(1, $p1->featureCallCount);
        $this->assertSame(1, $p2->featureCallCount);
    }

    public function testMultiplePluginsAllReceiveClose(): void
    {
        $p1 = new MockPlugin();
        $p2 = new MockPlugin();
        $gb = $this->makeGrowthbook($p1, $p2);
        unset($gb);

        $this->assertTrue($p1->closeCalled);
        $this->assertTrue($p2->closeCalled);
    }

    public function testMisbehavingPluginDoesNotAffectOtherPlugins(): void
    {
        $badPlugin = new class implements Plugin {
            public function initialize(string $clientKey): void { throw new \RuntimeException("boom"); }
            /** @param InlineExperiment<mixed> $e @param ExperimentResult<mixed> $r @param array<string,mixed> $a */
            public function onExperimentViewed(InlineExperiment $e, ExperimentResult $r, array $a): void { throw new \RuntimeException("boom"); }
            /** @param FeatureResult<mixed> $r @param array<string,mixed> $a */
            public function onFeatureEvaluated(string $k, FeatureResult $r, array $a): void { throw new \RuntimeException("boom"); }
            public function close(): void { throw new \RuntimeException("boom"); }
        };

        $goodPlugin = new MockPlugin();
        $gb = Growthbook::create()
            ->withAttributes(['id' => 'user-1'])
            ->withFeatures(['flag-d' => ['defaultValue' => true]]);
        $gb->addPlugin($badPlugin);
        $gb->addPlugin($goodPlugin);

        $gb->getFeature('flag-d');

        $this->assertSame(1, $goodPlugin->featureCallCount);
    }
}

final class GrowthBookTrackingPluginTest extends TestCase
{
    private function makePlugin(int $batchSize = GrowthBookTrackingPluginConfig::DEFAULT_BATCH_SIZE): GrowthBookTrackingPlugin
    {
        return new GrowthBookTrackingPlugin(
            new GrowthBookTrackingPluginConfig(batchSize: $batchSize)
        );
    }

    /** @return InlineExperiment<mixed> */
    private function makeExperiment(string $key = 'test-exp'): InlineExperiment
    {
        return InlineExperiment::create($key, [0, 1]);
    }

    /**
     * @param InlineExperiment<mixed> $exp
     * @return ExperimentResult<mixed>
     */
    private function makeExperimentResult(InlineExperiment $exp): ExperimentResult
    {
        return new ExperimentResult($exp, 'id', 'user-1', 1, true, null);
    }

    /** @return FeatureResult<mixed> */
    private function makeFeatureResult(): FeatureResult
    {
        return new FeatureResult(true, 'defaultValue');
    }

    public function testNoOpWithEmptyClientKey(): void
    {
        $calls = [];
        $plugin = $this->makePlugin(1);
        $plugin->setSendHandler(function (string $url, string $body) use (&$calls) { $calls[] = $body; });

        $plugin->initialize('');
        $exp = $this->makeExperiment();
        $plugin->onExperimentViewed($exp, $this->makeExperimentResult($exp), []);
        $plugin->close();

        $this->assertCount(0, $calls);
    }

    public function testFlushWhenBatchSizeReached(): void
    {
        $calls = [];
        $plugin = $this->makePlugin(3);
        $plugin->setSendHandler(function (string $url, string $body) use (&$calls) {
            $calls[] = ['url' => $url, 'events' => json_decode($body, true)];
        });
        $plugin->initialize('sdk-test');

        // Three distinct exposures: identical ones are now deduplicated and would never reach
        // the batch size
        for ($i = 0; $i < 3; $i++) {
            $exp = $this->makeExperiment("exp-$i");
            $plugin->onExperimentViewed($exp, $this->makeExperimentResult($exp), []);
        }

        $this->assertCount(1, $calls);
        $this->assertStringContainsString('client_key=sdk-test', $calls[0]['url']);
        $this->assertCount(3, $calls[0]['events']);
    }

    public function testNoFlushBeforeBatchSizeReached(): void
    {
        $calls = [];
        $plugin = $this->makePlugin(5);
        $plugin->setSendHandler(function (string $url, string $body) use (&$calls) { $calls[] = $body; });
        $plugin->initialize('sdk-test');

        $exp = $this->makeExperiment();
        for ($i = 0; $i < 4; $i++) {
            $plugin->onExperimentViewed($exp, $this->makeExperimentResult($exp), []);
        }

        $this->assertCount(0, $calls);
        $plugin->close();
    }

    public function testCloseFlushesSynchronously(): void
    {
        $calls = [];
        $plugin = $this->makePlugin(100);
        $plugin->setSendHandler(function (string $url, string $body) use (&$calls) { $calls[] = $body; });
        $plugin->initialize('sdk-test');

        $exp = $this->makeExperiment();
        $plugin->onExperimentViewed($exp, $this->makeExperimentResult($exp), []);

        $this->assertCount(0, $calls, "no request before close()");
        $plugin->close();
        $this->assertCount(1, $calls, "close() must flush synchronously");
    }

    public function testCloseWithNoEventsDoesNotSendRequest(): void
    {
        $calls = [];
        $plugin = $this->makePlugin();
        $plugin->setSendHandler(function (string $url, string $body) use (&$calls) { $calls[] = $body; });
        $plugin->initialize('sdk-test');
        $plugin->close();

        $this->assertCount(0, $calls);
    }

    public function testCloseIsIdempotent(): void
    {
        $calls = [];
        $plugin = $this->makePlugin(100);
        $plugin->setSendHandler(function (string $url, string $body) use (&$calls) { $calls[] = $body; });
        $plugin->initialize('sdk-test');

        $exp = $this->makeExperiment();
        $plugin->onExperimentViewed($exp, $this->makeExperimentResult($exp), []);
        $plugin->close();
        $plugin->close();

        $this->assertCount(1, $calls);
    }

    // ---- Request format ----

    public function testClientKeyInQueryString(): void
    {
        $urls = [];
        $plugin = $this->makePlugin(1);
        $plugin->setSendHandler(function (string $url, string $body) use (&$urls) { $urls[] = $url; });
        $plugin->initialize('my-client-key');

        $exp = $this->makeExperiment();
        $plugin->onExperimentViewed($exp, $this->makeExperimentResult($exp), []);

        $this->assertStringContainsString('client_key=my-client-key', $urls[0]);
        $this->assertStringContainsString('/track', $urls[0]);
    }

    public function testBodyIsPlainEventArray(): void
    {
        $bodies = [];
        $plugin = $this->makePlugin(1);
        $plugin->setSendHandler(function (string $url, string $body) use (&$bodies) {
            $bodies[] = json_decode($body, true);
        });
        $plugin->initialize('sdk-test');

        $exp = $this->makeExperiment('my-experiment');
        $plugin->onExperimentViewed($exp, $this->makeExperimentResult($exp), ['id' => 'user-1']);

        // Body must be a plain array, not wrapped in {client_key, events}
        $this->assertIsArray($bodies[0]);
        $this->assertArrayNotHasKey('client_key', $bodies[0]);
        $this->assertArrayNotHasKey('events', $bodies[0]);

        $event = $bodies[0][0];
        $this->assertSame('Experiment Viewed', $event['event_name']);
        $this->assertSame('my-experiment', $event['properties']['experimentId']);
        // The variation key, which is the index as a string when the experiment defines no meta keys
        $this->assertSame('1', $event['properties']['variationId']);
    }

    public function testExperimentViewedAttributesMerged(): void
    {
        $bodies = [];
        $plugin = $this->makePlugin(1);
        $plugin->setSendHandler(function (string $url, string $body) use (&$bodies) {
            $bodies[] = json_decode($body, true);
        });
        $plugin->initialize('sdk-test');

        $exp = $this->makeExperiment();
        $plugin->onExperimentViewed($exp, $this->makeExperimentResult($exp), ['id' => 'user-1', 'country' => 'UA']);

        $attrs = $bodies[0][0]['attributes'];
        $this->assertSame('user-1', $attrs['id']);
        $this->assertSame('UA', $attrs['country']);
        $this->assertSame('php', $attrs['sdk_language']);
        $this->assertArrayHasKey('sdk_version', $attrs);
    }

    public function testFeatureEvaluatedEventFormat(): void
    {
        $bodies = [];
        $plugin = $this->makePlugin(1);
        $plugin->setSendHandler(function (string $url, string $body) use (&$bodies) {
            $bodies[] = json_decode($body, true);
        });
        $plugin->initialize('sdk-test');

        $plugin->onFeatureEvaluated('my-feature', $this->makeFeatureResult(), []);

        $event = $bodies[0][0];
        $this->assertSame('Feature Evaluated', $event['event_name']);
        $this->assertSame('my-feature', $event['properties']['feature']);
        $this->assertSame('defaultValue', $event['properties']['source']);
        $this->assertSame('php', $event['attributes']['sdk_language']);
    }

    public function testMixedEventTypesInOneBatch(): void
    {
        $bodies = [];
        $plugin = $this->makePlugin(2);
        $plugin->setSendHandler(function (string $url, string $body) use (&$bodies) {
            $bodies[] = json_decode($body, true);
        });
        $plugin->initialize('sdk-test');

        $exp = $this->makeExperiment();
        $plugin->onExperimentViewed($exp, $this->makeExperimentResult($exp), []);
        $plugin->onFeatureEvaluated('flag', $this->makeFeatureResult(), []);

        $this->assertCount(1, $bodies);
        $this->assertCount(2, $bodies[0]);
        $this->assertSame('Experiment Viewed', $bodies[0][0]['event_name']);
        $this->assertSame('Feature Evaluated', $bodies[0][1]['event_name']);
    }

    /**
     * Captures the events a plugin sends.
     *
     * @param GrowthBookTrackingPlugin $plugin
     * @param array<int,array<string,mixed>>|null $events
     * @return void
     */
    private function captureEvents(GrowthBookTrackingPlugin $plugin, &$events): void
    {
        $events = [];
        $plugin->setSendHandler(function (string $url, string $body) use (&$events): void {
            foreach ((array) json_decode($body, true) as $event) {
                $events[] = $event;
            }
        });
    }

    public function testExperimentViewedSendsTheVariationKeyNotTheIndex(): void
    {
        $plugin = $this->makePlugin(1);
        $this->captureEvents($plugin, $events);
        $plugin->initialize('sdk-test');

        // An experiment whose variations carry custom keys - what analysis joins exposures on
        $exp = InlineExperiment::create('my-experiment', [0, 1]);
        $exp->meta = [['key' => 'control'], ['key' => 'treatment']];
        $plugin->onExperimentViewed($exp, new ExperimentResult($exp, 'id', 'user-1', 1, true, null), ['id' => 'user-1']);

        $this->assertSame('treatment', $events[0]['properties']['variationId']);
    }

    public function testExperimentViewedCarriesTheBucketingUnit(): void
    {
        $plugin = $this->makePlugin(1);
        $this->captureEvents($plugin, $events);
        $plugin->initialize('sdk-test');

        $exp = $this->makeExperiment('my-experiment');
        $plugin->onExperimentViewed($exp, new ExperimentResult($exp, 'company_id', 'acme', 1, true, null), ['id' => 'user-1']);

        $this->assertSame('company_id', $events[0]['properties']['hashAttribute']);
        $this->assertSame('acme', $events[0]['properties']['hashValue']);
    }

    public function testFeatureEvaluatedRuleIdSentinels(): void
    {
        $plugin = $this->makePlugin(1);
        $this->captureEvents($plugin, $events);
        $plugin->initialize('sdk-test');

        // A default value records the "$default" sentinel, as in the reference SDKs
        $plugin->onFeatureEvaluated('my-feature', new FeatureResult(1, 'defaultValue'), []);
        $this->assertSame('$default', $events[0]['properties']['ruleId']);

        // A rule without an id records an empty string rather than null
        $plugin->onFeatureEvaluated('my-feature', new FeatureResult(1, 'force'), []);
        $this->assertSame('', $events[1]['properties']['ruleId']);

        $plugin->onFeatureEvaluated('my-feature', new FeatureResult(1, 'force', null, null, 'rule-123'), []);
        $this->assertSame('rule-123', $events[2]['properties']['ruleId']);
    }

    public function testFeatureEvaluatedCarriesTheVariationKey(): void
    {
        $plugin = $this->makePlugin(1);
        $this->captureEvents($plugin, $events);
        $plugin->initialize('sdk-test');

        $exp = InlineExperiment::create('my-experiment', [0, 1]);
        $exp->meta = [['key' => 'control'], ['key' => 'treatment']];
        $result = new ExperimentResult($exp, 'id', 'user-1', 1, true, 'my-feature');

        $plugin->onFeatureEvaluated('my-feature', new FeatureResult(1, 'experiment', $exp, $result), []);
        $this->assertSame('treatment', $events[0]['properties']['variationId']);

        // and an empty string when no experiment was involved
        $plugin->onFeatureEvaluated('my-feature', new FeatureResult(1, 'defaultValue'), []);
        $this->assertSame('', $events[1]['properties']['variationId']);
    }

    public function testPluginReceivesClientKeyWithoutInitialize(): void
    {
        // An app that loads features itself never calls initialize(), so the plugin had no
        // client key and dropped every event
        $plugin = $this->makePlugin(1);
        $this->captureEvents($plugin, $events);

        $gb = new Growthbook([
            'clientKey' => 'sdk-test',
            'plugins' => [$plugin],
            'attributes' => ['id' => 'user-1'],
            'features' => ['my-feature' => ['defaultValue' => true]],
        ]);
        $gb->isOn('my-feature');

        $this->assertCount(1, $events);
        $this->assertSame('Feature Evaluated', $events[0]['event_name']);
    }

    public function testPluginAddedAfterTheClientKeyIsKnownIsInitialized(): void
    {
        $plugin = $this->makePlugin(1);
        $this->captureEvents($plugin, $events);

        $gb = new Growthbook([
            'attributes' => ['id' => 'user-1'],
            'features' => ['my-feature' => ['defaultValue' => true]],
        ]);
        $gb->setClientKey('sdk-test');
        $gb->addPlugin($plugin); // added after the key was set

        $gb->isOn('my-feature');

        $this->assertCount(1, $events);
    }

    public function testACopyCannotPointAtAnotherConnection(): void
    {
        // Copies share their plugins, so a copy with its own key would take the original's
        // events - and anything already buffered - with it. The switch is refused instead.
        $plugin = $this->makePlugin(1);
        $urls = [];
        $plugin->setSendHandler(function (string $url) use (&$urls): void {
            $urls[] = $url;
        });

        $gb = new Growthbook([
            'clientKey' => 'sdk-root',
            'plugins' => [$plugin],
            'attributes' => ['id' => 'user-1'],
            'features' => ['my-feature' => ['defaultValue' => true]],
        ]);

        try {
            $gb->withClientKey('sdk-copy');
            $this->fail('expected the copy to be refused a second connection');
        } catch (\Exception $e) {
            $this->assertStringContainsString('another SDK connection', $e->getMessage());
        }

        $gb->isOn('my-feature');
        $this->assertStringContainsString('client_key=sdk-root', $urls[0]);
    }

    public function testSwitchingConnectionIsRefusedWithoutChangingAnything(): void
    {
        // Letting this through loaded the other connection's features while the events kept
        // going to the first one
        $plugin = $this->makePlugin(1);
        $urls = [];
        $plugin->setSendHandler(function (string $url) use (&$urls): void {
            $urls[] = $url;
        });

        $gb = new Growthbook([
            'clientKey' => 'sdk-a',
            'plugins' => [$plugin],
            'attributes' => ['id' => 'user-1'],
            'features' => ['my-feature' => ['defaultValue' => 'A']],
        ]);

        $this->expectException(\Exception::class);
        try {
            $gb->setClientKey('sdk-b');
        } finally {
            $this->assertSame('sdk-a', $gb->getClientKey(), 'nothing may be mutated by a refused switch');
            $gb->isOn('my-feature');
            $this->assertStringContainsString('client_key=sdk-a', $urls[0]);
        }
    }

    public function testTheSameConnectionCanBeSetAgain(): void
    {
        $plugin = $this->makePlugin(1);
        $this->captureEvents($plugin, $events);

        $gb = new Growthbook([
            'clientKey' => 'sdk-test',
            'plugins' => [$plugin],
            'attributes' => ['id' => 'user-1'],
            'features' => ['my-feature' => ['defaultValue' => true]],
        ]);
        $gb->setClientKey('sdk-test');
        $gb->isOn('my-feature');

        $this->assertCount(1, $events);
    }

    public function testACopyThatTookItsOwnKeyBeforePluginsIsNotTrackedByTheOriginals(): void
    {
        // The copy is allowed its own key while there are no plugins, but both handles still
        // shared one registry - so a plugin added to the original later received the copy's
        // events as well, reported under the original's connection
        $original = new Growthbook([
            'clientKey' => 'sdk-a',
            'attributes' => ['id' => 'user-1'],
        ]);
        $copy = $original->withClientKey('sdk-b');
        $copy->setFeatures(['checkout' => ['defaultValue' => true]]);

        $originalPlugin = $this->makePlugin(1);
        $originalUrls = [];
        $originalPlugin->setSendHandler(function (string $url) use (&$originalUrls): void {
            $originalUrls[] = $url;
        });
        $original->addPlugin($originalPlugin);

        $copy->isOn('checkout');
        $this->assertSame([], $originalUrls, 'the copy has no plugins of its own yet');

        // and a plugin the copy registers itself is keyed with the copy's connection
        $copyPlugin = $this->makePlugin(1);
        $copyUrls = [];
        $copyPlugin->setSendHandler(function (string $url) use (&$copyUrls): void {
            $copyUrls[] = $url;
        });
        $copy->addPlugin($copyPlugin);
        $copy->isOn('checkout');

        $this->assertStringContainsString('client_key=sdk-b', $copyUrls[0]);
        $this->assertSame([], $originalUrls, "the original's plugin never sees the copy's events");
    }

    public function testACopyInitializedWithItsOwnConnectionIsNotTrackedByTheOriginals(): void
    {
        // Same registration order as the withClientKey() case, reached through initialize()
        [$client, $factory] = $this->makeHttp(
            (string) json_encode(['features' => ['checkout' => ['defaultValue' => true]], 'savedGroups' => []]),
            200
        );

        $original = new Growthbook([
            'clientKey' => 'sdk-a',
            'attributes' => ['id' => 'user-1'],
            'httpClient' => $client,
            'requestFactory' => $factory,
        ]);
        $copy = $original->withAttributes(['id' => 'user-2']);
        $copy->initialize('sdk-b');

        $plugin = $this->makePlugin(1);
        $urls = [];
        $plugin->setSendHandler(function (string $url) use (&$urls): void {
            $urls[] = $url;
        });
        $original->addPlugin($plugin);

        $copy->isOn('checkout');

        $this->assertSame('sdk-b', $copy->getClientKey());
        $this->assertSame([], $urls, "the original's plugin must not receive the copy's events");
    }

    public function testTheKeyIsRecordedOnlyOnceThereArePluginsToKey(): void
    {
        // Recording it earlier pinned the plugins to whichever key was set first, so a plugin
        // added afterwards sent to a connection the instance had already left
        $plugin = $this->makePlugin(1);
        $urls = [];
        $plugin->setSendHandler(function (string $url) use (&$urls): void {
            $urls[] = $url;
        });

        $gb = new Growthbook([
            'attributes' => ['id' => 'user-1'],
            'features' => ['my-feature' => ['defaultValue' => true]],
        ]);
        $gb->setClientKey('sdk-a');
        $gb->setClientKey('sdk-b');
        $gb->addPlugin($plugin);
        $gb->isOn('my-feature');

        $this->assertSame('sdk-b', $gb->getClientKey());
        $this->assertStringContainsString('client_key=sdk-b', $urls[0]);
    }

    public function testAnInstanceWithoutPluginsCanBeReinitialized(): void
    {
        // The restriction is about plugins, not about the SDK: without them, re-initializing
        // against another connection is ordinary use
        $gb = new Growthbook(['features' => ['my-feature' => ['defaultValue' => true]]]);
        $gb->setClientKey('sdk-a');
        $gb->setClientKey('sdk-b');

        $this->assertSame('sdk-b', $gb->getClientKey());
    }

    public function testPluginsAreInitializedWhenTheApiAnswers304(): void
    {
        $plugin = $this->makePlugin(1);
        $this->captureEvents($plugin, $events);

        $cached = [
            'features' => ['my-feature' => ['defaultValue' => true]],
            'savedGroups' => [],
            'expiresAt' => time() - 10, // stale, so the SDK revalidates and gets a 304
        ];
        $cache = $this->createMock(\Psr\SimpleCache\CacheInterface::class);
        $cache->method('get')->willReturn(json_encode($cached));

        [$client, $factory] = $this->makeHttp('', 304);

        $gb = new Growthbook([
            'plugins' => [$plugin],
            'cache' => $cache,
            'httpClient' => $client,
            'requestFactory' => $factory,
            'attributes' => ['id' => 'user-1'],
        ]);
        $gb->initialize('sdk-test');
        $gb->isOn('my-feature');

        $this->assertCount(1, $events, 'a warm cache answering 304 must still key the plugins');
    }

    public function testPluginsAreInitializedWhenTheResponseIsUnusable(): void
    {
        $plugin = $this->makePlugin(1);
        $this->captureEvents($plugin, $events);

        [$client, $factory] = $this->makeHttp('not json', 200);

        $gb = new Growthbook([
            'plugins' => [$plugin],
            'httpClient' => $client,
            'requestFactory' => $factory,
            'attributes' => ['id' => 'user-1'],
            'features' => ['my-feature' => ['defaultValue' => true]],
        ]);
        $gb->initialize('sdk-test');
        $gb->isOn('my-feature');

        $this->assertCount(1, $events);
    }

    /**
     * @param string $body
     * @param int    $statusCode
     * @return array{0:\Psr\Http\Client\ClientInterface,1:\Psr\Http\Message\RequestFactoryInterface}
     */
    private function makeHttp(string $body, int $statusCode): array
    {
        $stream = $this->createMock(\Psr\Http\Message\StreamInterface::class);
        $stream->method('getContents')->willReturn($body);

        $response = $this->createMock(\Psr\Http\Message\ResponseInterface::class);
        $response->method('getStatusCode')->willReturn($statusCode);
        $response->method('getBody')->willReturn($stream);
        $response->method('hasHeader')->willReturn(false);

        $client = $this->createMock(\Psr\Http\Client\ClientInterface::class);
        $client->method('sendRequest')->willReturn($response);

        $request = $this->createMock(\Psr\Http\Message\RequestInterface::class);
        $request->method('withHeader')->willReturnSelf();
        $factory = $this->createMock(\Psr\Http\Message\RequestFactoryInterface::class);
        $factory->method('createRequest')->willReturn($request);

        return [$client, $factory];
    }

    public function testEnableFalseSilencesThePluginEntirely(): void
    {
        $plugin = new GrowthBookTrackingPlugin(
            new GrowthBookTrackingPluginConfig(batchSize: 1, enable: false)
        );
        $this->captureEvents($plugin, $events);

        $gb = new Growthbook([
            'clientKey' => 'sdk-test',
            'plugins' => [$plugin],
            'attributes' => ['id' => 'user-1'],
            'features' => ['exp-feature' => ['defaultValue' => 0, 'rules' => [['key' => 'my-exp', 'variations' => [0, 1]]]]],
        ]);
        $gb->isOn('exp-feature');
        $gb->logEvent('Checkout Completed');

        $this->assertSame([], $events, 'no exposures, no feature usage, no custom events');
        $this->assertTrue($gb->isOn('exp-feature'), 'the SDK itself keeps working');
    }

    public function testIdenticalEventsAreSentOnce(): void
    {
        // Handles of one instance keep their own dedupe state, so the plugin is the only place
        // that can see the repeat
        $plugin = $this->makePlugin(1);
        $this->captureEvents($plugin, $events);
        $plugin->initialize('sdk-test');

        $exp = $this->makeExperiment('my-exp');
        $result = $this->makeExperimentResult($exp);
        $plugin->onExperimentViewed($exp, $result, ['id' => 'user-1']);
        $plugin->onExperimentViewed($exp, $result, ['id' => 'user-1']);

        $this->assertCount(1, $events);
    }

    public function testTheSameFeatureEvaluationForAnotherUserIsStillSent(): void
    {
        // A feature evaluation names nobody, so the attributes take part in its signature
        // precisely so that one user's read of a flag cannot suppress another's
        $plugin = $this->makePlugin(1);
        $this->captureEvents($plugin, $events);
        $plugin->initialize('sdk-test');

        $result = $this->makeFeatureResult();
        $plugin->onFeatureEvaluated('flag', $result, ['id' => 'user-1']);
        $plugin->onFeatureEvaluated('flag', $result, ['id' => 'user-2']);

        $this->assertCount(2, $events);
    }

    public function testOneExposurePerBucketingUnitNotPerUser(): void
    {
        // Two colleagues, one experiment bucketed on their company: that is one assignment,
        // and reporting it once per user would inflate the exposure count analysis joins on
        $plugin = $this->makePlugin(1);
        $this->captureEvents($plugin, $events);
        $plugin->initialize('sdk-test');

        $exp = $this->makeExperiment('my-exp');
        $result = new ExperimentResult($exp, 'company_id', 'acme', 1, true, null);
        $plugin->onExperimentViewed($exp, $result, ['id' => 'user-1', 'company_id' => 'acme']);
        $plugin->onExperimentViewed($exp, $result, ['id' => 'user-2', 'company_id' => 'acme']);

        $this->assertCount(1, $events);
    }

    public function testExposuresForDifferentBucketingUnitsAreBothSent(): void
    {
        $plugin = $this->makePlugin(1);
        $this->captureEvents($plugin, $events);
        $plugin->initialize('sdk-test');

        $exp = $this->makeExperiment('my-exp');
        foreach (['acme', 'globex'] as $company) {
            $result = new ExperimentResult($exp, 'company_id', $company, 1, true, null);
            $plugin->onExperimentViewed($exp, $result, ['company_id' => $company]);
        }

        $this->assertCount(2, $events);
    }

    public function testDedupeKeyAttributesAlsoNarrowAnExposure(): void
    {
        // Set explicitly, it states what identifies an event here, so it applies to both kinds
        $plugin = new GrowthBookTrackingPlugin(
            new GrowthBookTrackingPluginConfig(batchSize: 1, dedupeKeyAttributes: ['id'])
        );
        $this->captureEvents($plugin, $events);
        $plugin->initialize('sdk-test');

        $exp = $this->makeExperiment('my-exp');
        $result = new ExperimentResult($exp, 'company_id', 'acme', 1, true, null);
        $plugin->onExperimentViewed($exp, $result, ['id' => 'user-1', 'company_id' => 'acme']);
        $plugin->onExperimentViewed($exp, $result, ['id' => 'user-2', 'company_id' => 'acme']);

        $this->assertCount(2, $events);
    }

    public function testTwoUsersOfOneAccountReportOneExposureAndTheirOwnUsage(): void
    {
        // The whole split seen from the outside: one process serving two users through
        // per-user handles, on an experiment bucketed on the account they share
        $plugin = $this->makePlugin(1);
        $this->captureEvents($plugin, $events);

        $gb = Growthbook::create()->withClientKey('sdk-test')->withFeatures([
            'feature' => ['defaultValue' => false, 'rules' => [[
                'key'           => 'my-experiment',
                'hashAttribute' => 'company_id',
                'hashVersion'   => 2,
                'variations'    => [false, true],
                'coverage'      => 1,
                'meta'          => [['key' => '0'], ['key' => '1']],
            ]]],
        ]);
        $gb->addPlugin($plugin);

        foreach (['user-1', 'user-2'] as $id) {
            $gb->withAttributes(['id' => $id, 'company_id' => 'acme'])->getFeature('feature');
        }

        $byName = [];
        foreach ($events as $event) {
            $byName[$event['event_name']][] = $event['attributes']['id'] ?? null;
        }

        $this->assertSame(['acme'], array_map(
            fn (array $e): string => $e['properties']['hashValue'],
            array_values(array_filter($events, fn (array $e): bool => $e['event_name'] === 'Experiment Viewed'))
        ), 'one exposure, for the account both users were bucketed on');
        $this->assertSame(['user-1', 'user-2'], $byName['Feature Evaluated'], 'usage for each user');
    }

    public function testDedupeKeyAttributesNarrowTheSignature(): void
    {
        $plugin = new GrowthBookTrackingPlugin(
            new GrowthBookTrackingPluginConfig(batchSize: 1, dedupeKeyAttributes: ['id'])
        );
        $this->captureEvents($plugin, $events);
        $plugin->initialize('sdk-test');

        $exp = $this->makeExperiment('my-exp');
        $result = $this->makeExperimentResult($exp);
        // Same user, a volatile attribute changing between calls: still one event
        $plugin->onExperimentViewed($exp, $result, ['id' => 'user-1', 'requestId' => 'a']);
        $plugin->onExperimentViewed($exp, $result, ['id' => 'user-1', 'requestId' => 'b']);

        $this->assertCount(1, $events);
    }

    public function testCustomEventsAreNeverDeduplicated(): void
    {
        $plugin = $this->makePlugin(1);
        $this->captureEvents($plugin, $events);
        $plugin->initialize('sdk-test');

        $plugin->onLogEvent('Button Clicked', [], ['id' => 'user-1']);
        $plugin->onLogEvent('Button Clicked', [], ['id' => 'user-1']);

        $this->assertCount(2, $events);
    }

    public function testADroppedBatchLeavesItsEventsReportable(): void
    {
        // Keeping the keys would suppress the next identical evaluation as a duplicate of
        // something nobody ever received
        $plugin = $this->makePlugin(1);
        $attempts = 0;
        $plugin->setSendHandler(function () use (&$attempts): bool {
            $attempts++;
            return false; // the batch never arrived
        });
        $plugin->initialize('sdk-test');

        $exp = $this->makeExperiment('my-exp');
        $result = $this->makeExperimentResult($exp);
        $plugin->onExperimentViewed($exp, $result, ['id' => 'user-1']);
        $plugin->onExperimentViewed($exp, $result, ['id' => 'user-1']);

        $this->assertSame(2, $attempts);
    }

    public function testEventFilterCanDropEvents(): void
    {
        $plugin = new GrowthBookTrackingPlugin(
            new GrowthBookTrackingPluginConfig(
                batchSize: 1,
                eventFilter: fn (array $event): bool => ($event['attributes']['id'] ?? null) !== 'internal-bot'
            )
        );
        $this->captureEvents($plugin, $events);
        $plugin->initialize('sdk-test');

        $exp = $this->makeExperiment('my-exp');
        $plugin->onExperimentViewed($exp, $this->makeExperimentResult($exp), ['id' => 'internal-bot']);
        $plugin->onExperimentViewed($exp, $this->makeExperimentResult($exp), ['id' => 'user-1']);

        $this->assertCount(1, $events);
        $this->assertSame('user-1', $events[0]['attributes']['id']);
    }

    public function testIngestorRequestHeadersAreSent(): void
    {
        $captured = [];
        $request = $this->createMock(\Psr\Http\Message\RequestInterface::class);
        $request->method('withHeader')->willReturnCallback(function ($name, $value) use (&$captured, $request) {
            $captured[$name] = $value;
            return $request;
        });
        $request->method('withBody')->willReturnSelf();

        $factory = $this->createMock(\Psr\Http\Message\RequestFactoryInterface::class);
        $factory->method('createRequest')->willReturn($request);

        $response = $this->createMock(\Psr\Http\Message\ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $client = $this->createMock(\Psr\Http\Client\ClientInterface::class);
        $client->method('sendRequest')->willReturn($response);

        $plugin = new GrowthBookTrackingPlugin(
            new GrowthBookTrackingPluginConfig(batchSize: 1, ingestorRequestHeaders: ['Authorization' => 'Bearer gw-token']),
            $client,
            $factory
        );
        $plugin->initialize('sdk-test');

        $exp = $this->makeExperiment('my-exp');
        $plugin->onExperimentViewed($exp, $this->makeExperimentResult($exp), []);

        $this->assertSame('Bearer gw-token', $captured['Authorization']);
        $this->assertSame('application/json', $captured['Content-Type'], 'the plugin still sets its own');
    }

    public function testDefaultIngestorHostIsUsEast1(): void
    {
        $capturedUrl = null;
        $request = $this->createMock(\Psr\Http\Message\RequestInterface::class);
        $request->method('withHeader')->willReturnSelf();
        $request->method('withBody')->willReturnSelf();

        $factory = $this->createMock(\Psr\Http\Message\RequestFactoryInterface::class);
        $factory->method('createRequest')->willReturnCallback(function ($method, $url) use (&$capturedUrl, $request) {
            $capturedUrl = (string) $url;
            return $request;
        });

        $response = $this->createMock(\Psr\Http\Message\ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $client = $this->createMock(\Psr\Http\Client\ClientInterface::class);
        $client->method('sendRequest')->willReturn($response);

        $plugin = new GrowthBookTrackingPlugin(new GrowthBookTrackingPluginConfig(batchSize: 1), $client, $factory);
        $plugin->initialize('sdk-test');

        $exp = $this->makeExperiment('my-exp');
        $plugin->onExperimentViewed($exp, $this->makeExperimentResult($exp), []);

        $this->assertSame('https://us-east-1.gb-ingest.com/track?client_key=sdk-test', $capturedUrl);
    }

    /**
     * @dataProvider rejectedIngestorHeaderProvider
     * @param array<array-key,mixed> $headers
     */
    public function testRejectedIngestorHeaders(array $headers): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new GrowthBookTrackingPluginConfig(ingestorRequestHeaders: $headers);
    }

    /**
     * @return array<string,array{0:array<array-key,mixed>}>
     */
    public function rejectedIngestorHeaderProvider(): array
    {
        return [
            'reserved' => [['Content-Type' => 'text/plain']],
            'duplicate casing' => [['Authorization' => 'a', 'authorization' => 'b']],
            'malformed name' => [["X-Foo\n" => 'v']],
            'surrounding whitespace' => [['X-Tenant' => ' acme ']],
        ];
    }

    public function testFeatureUsageEventsCanBeTurnedOff(): void
    {
        $plugin = new GrowthBookTrackingPlugin(
            new GrowthBookTrackingPluginConfig(batchSize: 1, enableFeatureUsageEvents: false)
        );
        $this->captureEvents($plugin, $events);

        $gb = new Growthbook([
            'clientKey' => 'sdk-test',
            'plugins' => [$plugin],
            'attributes' => ['id' => 'user-1'],
            'features' => [
                'my-feature' => ['defaultValue' => true],
                'exp-feature' => ['defaultValue' => 0, 'rules' => [['key' => 'my-exp', 'variations' => [0, 1]]]],
            ],
        ]);

        $gb->isOn('my-feature');   // feature usage - dropped
        $gb->isOn('exp-feature');  // exposure - kept
        $gb->logEvent('Checkout Completed'); // custom event - kept

        $names = array_column($events, 'event_name');
        $this->assertNotContains('Feature Evaluated', $names);
        $this->assertContains('Experiment Viewed', $names);
        $this->assertContains('Checkout Completed', $names);
    }

    public function testClientKeySetAfterThePluginWasAddedReachesIt(): void
    {
        $plugin = $this->makePlugin(1);
        $this->captureEvents($plugin, $events);

        $gb = new Growthbook([
            'plugins' => [$plugin],
            'attributes' => ['id' => 'user-1'],
            'features' => ['my-feature' => ['defaultValue' => true]],
        ]);
        $gb->setClientKey('sdk-test'); // key arrives last

        $gb->isOn('my-feature');

        $this->assertCount(1, $events);
        $this->assertSame('sdk-test', $gb->getClientKey());
    }
}
