<?php

declare(strict_types=1);

namespace Wolfcharaa\MessageBus\Tests;

use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\Console\Application;
use Wolfcharaa\MessageBus\Adapter\Postgres\PostgresDeliveryBackend;
use Wolfcharaa\MessageBus\Adapter\Postgres\PostgresRuntime;
use Wolfcharaa\MessageBus\Adapter\Postgres\PostgresSchemaManager;
use Wolfcharaa\MessageBus\Adapter\Postgres\PostgresWorkerControl;
use Wolfcharaa\MessageBus\Adapter\Psr\Container\PsrContainerHandlerServiceResolver;
use Wolfcharaa\MessageBus\Adapter\Symfony\Console;
use Wolfcharaa\MessageBus\Attribute\Delivery;
use Wolfcharaa\MessageBus\Attribute\Handler;
use Wolfcharaa\MessageBus\Attribute\MessageName;
use Wolfcharaa\MessageBus\Attribute\Payload;
use Wolfcharaa\MessageBus\Codec\EncodedPayload;
use Wolfcharaa\MessageBus\Codec\JsonMessageCodec;
use Wolfcharaa\MessageBus\Codec\MessageCodec;
use Wolfcharaa\MessageBus\Codec\MessageCodecs;
use Wolfcharaa\MessageBus\Codec\MessageUpcaster;
use Wolfcharaa\MessageBus\Codec\PayloadLimits;
use Wolfcharaa\MessageBus\Codec\PhpNativeMessageCodec;
use Wolfcharaa\MessageBus\Codec\PhpNativeTypeGraphCompiler;
use Wolfcharaa\MessageBus\Codec\UpcastingJsonMessageCodec;
use Wolfcharaa\MessageBus\Contract\Command;
use Wolfcharaa\MessageBus\Contract\Message;
use Wolfcharaa\MessageBus\Delivery\DeliveryMaintenance;
use Wolfcharaa\MessageBus\Delivery\DeliveryOperations;
use Wolfcharaa\MessageBus\Delivery\DeliveryPolicies;
use Wolfcharaa\MessageBus\Delivery\DeliveryPolicy;
use Wolfcharaa\MessageBus\Exception\InvalidMessageBusConfiguration;
use Wolfcharaa\MessageBus\Exception\PayloadCodecMismatch;
use Wolfcharaa\MessageBus\Exception\PayloadDepthExceeded;
use Wolfcharaa\MessageBus\Exception\PayloadObjectGraphMismatch;
use Wolfcharaa\MessageBus\Exception\PayloadSizeExceeded;
use Wolfcharaa\MessageBus\HandlerServices;
use Wolfcharaa\MessageBus\Registry\CompiledRegistry;
use Wolfcharaa\MessageBus\Registry\ExplicitClassSource;
use Wolfcharaa\MessageBus\Registry\RegistryCompiler;
use Wolfcharaa\MessageBus\Routing\DeliveryRoute;
use Wolfcharaa\MessageBus\Routing\DeliveryRoutes;
use Wolfcharaa\MessageBus\Worker\DeliveryWorkerRuntime;
use Wolfcharaa\MessageBus\Worker\WorkerProfile;
use Wolfcharaa\MessageBus\Worker\WorkerProfiles;

final class IntegrationCompositionTest extends TestCase
{
    public function testPsrContainerResolverPreservesTheExactContainerFailure(): void
    {
        $containerFailure = new CompositionContainerFailure('autowiring detail');
        $container = new readonly class ($containerFailure) implements ContainerInterface {
            public function __construct(private \Throwable $failure) {}

            public function get(string $id): mixed
            {
                throw $this->failure;
            }

            public function has(string $id): bool
            {
                return true;
            }
        };
        $resolver = new PsrContainerHandlerServiceResolver($container);

        try {
            $resolver->get(CompositionJsonHandler::class);
            self::fail('PSR-11 container failure was not rethrown.');
        } catch (CompositionContainerFailure $failure) {
            self::assertSame($containerFailure, $failure);
        }
    }

    public function testPsrContainerResolverPreservesTheExactHasFailure(): void
    {
        $containerFailure = new CompositionContainerFailure('definition lookup detail');
        $container = new readonly class ($containerFailure) implements ContainerInterface {
            public function __construct(private \Throwable $failure) {}

            public function get(string $id): mixed
            {
                return new CompositionJsonHandler();
            }

            public function has(string $id): bool
            {
                throw $this->failure;
            }
        };
        $resolver = new PsrContainerHandlerServiceResolver($container);

        try {
            $resolver->has(CompositionJsonHandler::class);
            self::fail('PSR-11 container has() failure was not rethrown.');
        } catch (CompositionContainerFailure $failure) {
            self::assertSame($containerFailure, $failure);
        }
    }

    public function testPsrContainerResolverIdentifiesAnIncompatibleReturnedValue(): void
    {
        $container = new class implements ContainerInterface {
            public function get(string $id): mixed
            {
                return new \stdClass();
            }

            public function has(string $id): bool
            {
                return true;
            }
        };
        $resolver = new PsrContainerHandlerServiceResolver($container);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(
            'PSR-11 container returned stdClass for requested service ' . CompositionJsonHandler::class
            . '; expected an instance of ' . CompositionJsonHandler::class . '.',
        );

        $resolver->get(CompositionJsonHandler::class);
    }

    public function testCommandBindingIdBecomesTheStableCompiledTarget(): void
    {
        $registry = $this->registry();

        self::assertSame(
            'command.composition-json',
            $registry->handlersFor(new CompositionJsonCommand('value'))[0]->id,
        );
    }

    public function testStandardCodecsAreBuiltFromTheCompiledRegistry(): void
    {
        $codecs = MessageCodecs::fromRegistry(
            $this->registry(),
            limits: new PayloadLimits(
                maximumBytes: 10_000,
                maximumJsonDepth: 16,
                maximumNativeDepth: 16,
            ),
        );

        $json = new CompositionJsonCommand('json');
        $encodedJson = $codecs->encode($json);
        self::assertSame('composition.json', $encodedJson->messageName);
        self::assertSame(2, $encodedJson->version);
        self::assertEquals($json, $codecs->decode($encodedJson));

        $native = new CompositionNativeCommand(new CompositionNativeValue('native'));
        $encodedNative = $codecs->encode($native);
        self::assertSame('php-native', $encodedNative->codec);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', (string) $encodedNative->objectGraphFingerprint);
        self::assertEquals($native, $codecs->decode($encodedNative));
    }

    public function testPersistedCodecIdentityAndFingerprintAreVerifiedBeforeDecoderInvocation(): void
    {
        $codecs = MessageCodecs::fromRegistry($this->registry());
        $native = new CompositionNativeCommand(new CompositionNativeValue('native'));
        $encoded = $codecs->encode($native);

        try {
            $codecs->decode(new EncodedPayload(
                $encoded->messageName,
                $encoded->version,
                'json',
                $encoded->bytes,
                $encoded->objectGraphFingerprint,
            ));
            self::fail('A persisted codec mismatch was accepted.');
        } catch (PayloadCodecMismatch $failure) {
            self::assertSame('composition.native', $failure->messageName);
            self::assertSame(1, $failure->payloadVersion);
            self::assertSame('php-native', $failure->expectedCodec);
            self::assertSame('json', $failure->actualCodec);
            self::assertSame(
                'Stored payload codec mismatch for message "composition.native" v1: expected '
                . '"php-native", got "json"; decoder was not invoked.',
                $failure->getMessage(),
            );
        }

        foreach ([null, str_repeat('0', 64)] as $actualFingerprint) {
            try {
                $codecs->decode(new EncodedPayload(
                    $encoded->messageName,
                    $encoded->version,
                    $encoded->codec,
                    $encoded->bytes,
                    $actualFingerprint,
                ));
                self::fail('A persisted object graph mismatch was accepted.');
            } catch (PayloadObjectGraphMismatch $failure) {
                self::assertSame($encoded->objectGraphFingerprint, $failure->expectedFingerprint);
                self::assertSame($actualFingerprint, $failure->actualFingerprint);
                self::assertStringContainsString('decoder was not invoked', $failure->getMessage());
            }
        }

        $json = $codecs->encode(new CompositionJsonCommand('json'));
        $this->expectException(PayloadObjectGraphMismatch::class);
        $this->expectExceptionMessage(
            'Stored payload object graph fingerprint mismatch for message "composition.json" v2 with codec '
            . '"json": expected none, got "' . str_repeat('f', 64) . '"; decoder was not invoked.',
        );
        $codecs->decode(new EncodedPayload(
            $json->messageName,
            $json->version,
            $json->codec,
            $json->bytes,
            str_repeat('f', 64),
        ));
    }

    public function testPersistedCompatibilityMismatchDoesNotInvokeCustomDecoder(): void
    {
        $fingerprint = str_repeat('a', 64);
        $codec = new CompositionCustomCodec($fingerprint);
        $codecs = new MessageCodecs(
            [CompositionCustomCommand::class => $codec],
            ['composition.custom' => [1 => $codec]],
        );

        foreach ([
            new EncodedPayload('composition.custom', 1, 'json', '{}', $fingerprint),
            new EncodedPayload('composition.custom', 1, 'custom', '{}', str_repeat('b', 64)),
        ] as $payload) {
            try {
                $codecs->decode($payload);
                self::fail('A persisted compatibility mismatch was accepted.');
            } catch (PayloadCodecMismatch|PayloadObjectGraphMismatch) {
                self::assertSame(0, $codec->decodeCalls);
            }
        }
    }

    public function testPayloadLimitsRejectOversizedBytesBeforeAcceptanceOrDecoderInvocation(): void
    {
        $codec = new CompositionCustomCodec();
        $codecs = new MessageCodecs(
            [CompositionCustomCommand::class => $codec],
            ['composition.custom' => [1 => $codec]],
            new PayloadLimits(maximumBytes: 1),
        );

        try {
            $codecs->encode(new CompositionCustomCommand());
            self::fail('An oversized encoded payload was accepted.');
        } catch (PayloadSizeExceeded $failure) {
            self::assertSame('encode', $failure->operation);
            self::assertSame('composition.custom', $failure->messageName);
            self::assertSame(1, $failure->payloadVersion);
            self::assertSame(1, $failure->maximumBytes);
            self::assertSame(2, $failure->actualBytes);
            self::assertSame(
                'Payload encode size limit exceeded for message "composition.custom" v1: maximum 1 bytes, '
                . 'got 2 bytes; delivery was not accepted.',
                $failure->getMessage(),
            );
        }

        try {
            $codecs->decode(new EncodedPayload('composition.custom', 1, 'custom', '{}'));
            self::fail('An oversized persisted payload reached its decoder.');
        } catch (PayloadSizeExceeded $failure) {
            self::assertSame('decode', $failure->operation);
            self::assertSame(0, $codec->decodeCalls);
            self::assertStringContainsString('decoder was not invoked', $failure->getMessage());
        }

        try {
            $codecs->decode(new EncodedPayload('composition.custom', 1, 'other-codec', '{}'));
            self::fail('Codec mismatch did not take precedence over the byte limit.');
        } catch (PayloadCodecMismatch $failure) {
            self::assertSame('custom', $failure->expectedCodec);
            self::assertSame('other-codec', $failure->actualCodec);
            self::assertSame(0, $codec->decodeCalls);
        }

        $boundaryCodec = new CompositionCustomCodec();
        $boundaryCodecs = new MessageCodecs(
            [CompositionCustomCommand::class => $boundaryCodec],
            ['composition.custom' => [1 => $boundaryCodec]],
            new PayloadLimits(maximumBytes: 2),
        );
        self::assertInstanceOf(
            CompositionCustomCommand::class,
            $boundaryCodecs->decode(new EncodedPayload('composition.custom', 1, 'custom', '{}')),
        );
        self::assertSame(1, $boundaryCodec->decodeCalls);
    }

    public function testPayloadAndBuiltInCodecDepthLimitsAreValidatedExactly(): void
    {
        $nativeGraph = (new PhpNativeTypeGraphCompiler())->compile(CompositionNativeCommand::class);
        $cases = [
            'negative bytes' => [
                static fn(): PayloadLimits => new PayloadLimits(maximumBytes: -1),
                'PayloadLimits maximumBytes must be zero or greater.',
            ],
            'zero JSON depth' => [
                static fn(): PayloadLimits => new PayloadLimits(maximumJsonDepth: 0),
                'PayloadLimits maximumJsonDepth must be at least 1.',
            ],
            'negative native depth' => [
                static fn(): PayloadLimits => new PayloadLimits(maximumNativeDepth: -1),
                'PayloadLimits maximumNativeDepth must be zero or greater.',
            ],
            'zero JSON codec depth' => [
                static fn(): JsonMessageCodec => new JsonMessageCodec(CompositionJsonCommand::class, 0),
                'JsonMessageCodec maximumJsonDepth must be at least 1.',
            ],
            'zero upcasting JSON codec depth' => [
                static fn(): UpcastingJsonMessageCodec => new UpcastingJsonMessageCodec(
                    CompositionJsonCommand::class,
                    [],
                    0,
                ),
                'UpcastingJsonMessageCodec maximumJsonDepth must be at least 1.',
            ],
            'negative native codec depth' => [
                static fn(): PhpNativeMessageCodec => new PhpNativeMessageCodec(
                    CompositionNativeCommand::class,
                    $nativeGraph,
                    -1,
                ),
                'PhpNativeMessageCodec maximumNativeDepth must be zero or greater.',
            ],
        ];

        foreach ($cases as $case => [$operation, $message]) {
            try {
                $operation();
                self::fail('Invalid payload limit was accepted: ' . $case);
            } catch (\InvalidArgumentException $failure) {
                self::assertSame($message, $failure->getMessage(), $case);
            }
        }
    }

    public function testJsonDepthLimitNamesPersistedIdentityAndPreservesParserCause(): void
    {
        $codecs = MessageCodecs::fromRegistry(
            $this->registry(),
            limits: new PayloadLimits(maximumJsonDepth: 2),
        );

        try {
            $codecs->decode(new EncodedPayload(
                'composition.json',
                2,
                'json',
                '{"value":{"nested":{"leaf":1}}}',
            ));
            self::fail('An over-depth JSON payload was decoded.');
        } catch (PayloadDepthExceeded $failure) {
            self::assertSame('composition.json', $failure->messageName);
            self::assertSame(2, $failure->payloadVersion);
            self::assertSame('json', $failure->codec);
            self::assertSame(2, $failure->maximumDepth);
            self::assertSame(
                'Payload decode depth limit exceeded for message "composition.json" v2 with codec "json": '
                    . 'maximum nesting depth 2; decoder rejected the payload before message construction.',
                $failure->getMessage(),
            );
            self::assertInstanceOf(\JsonException::class, $failure->getPrevious()?->getPrevious());
        }
    }

    public function testUpcastingJsonDepthLimitFailsBeforeAnUpcasterRuns(): void
    {
        $upcaster = new class implements MessageUpcaster {
            public int $calls = 0;

            public function upcast(array $payload): array
            {
                ++$this->calls;

                return $payload;
            }
        };
        $historical = new UpcastingJsonMessageCodec(CompositionJsonCommand::class, [$upcaster], 2);
        $codecs = new MessageCodecs([], ['composition.json' => [1 => $historical]]);

        try {
            $codecs->decode(new EncodedPayload(
                'composition.json',
                1,
                'json',
                '{"legacy_value":{"nested":{"leaf":1}}}',
            ));
            self::fail('An over-depth historical JSON payload reached its upcaster.');
        } catch (PayloadDepthExceeded $failure) {
            self::assertSame(2, $failure->maximumDepth);
            self::assertSame(0, $upcaster->calls);
            self::assertInstanceOf(\JsonException::class, $failure->getPrevious()?->getPrevious());
        }
    }

    public function testMalformedCurrentJsonPreservesTheParserFailure(): void
    {
        $codecs = MessageCodecs::fromRegistry($this->registry());

        try {
            $codecs->decode(new EncodedPayload(
                'composition.json',
                2,
                'json',
                '{"value":',
            ));
            self::fail('Malformed current JSON was decoded.');
        } catch (\JsonException $failure) {
            self::assertSame(JSON_ERROR_SYNTAX, $failure->getCode());
            self::assertSame('Syntax error', $failure->getMessage());
        }
    }

    public function testMalformedHistoricalJsonFailsBeforeAnUpcasterRuns(): void
    {
        $upcaster = new class implements MessageUpcaster {
            public int $calls = 0;

            public function upcast(array $payload): array
            {
                ++$this->calls;

                return $payload;
            }
        };
        $historical = new UpcastingJsonMessageCodec(CompositionJsonCommand::class, [$upcaster]);
        $codecs = new MessageCodecs([], ['composition.json' => [1 => $historical]]);

        try {
            $codecs->decode(new EncodedPayload(
                'composition.json',
                1,
                'json',
                '{"legacy_value":',
            ));
            self::fail('Malformed historical JSON reached its upcaster.');
        } catch (\JsonException $failure) {
            self::assertSame(JSON_ERROR_SYNTAX, $failure->getCode());
            self::assertSame('Syntax error', $failure->getMessage());
            self::assertSame(0, $upcaster->calls);
        }
    }

    public function testNativeDepthLimitIsTypedAndDoesNotEmitPhpWarnings(): void
    {
        $codecs = MessageCodecs::fromRegistry(
            $this->registry(),
            limits: new PayloadLimits(maximumNativeDepth: 1),
        );
        $encoded = $codecs->encode(new CompositionNativeCommand(new CompositionNativeValue('native')));
        $warnings = [];
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            $warnings[] = [$severity, $message];

            return true;
        });

        try {
            $codecs->decode($encoded);
            self::fail('An over-depth PHP-native payload was decoded.');
        } catch (PayloadDepthExceeded $failure) {
            self::assertSame('composition.native', $failure->messageName);
            self::assertSame(1, $failure->payloadVersion);
            self::assertSame('php-native', $failure->codec);
            self::assertSame(1, $failure->maximumDepth);
            self::assertInstanceOf(\ErrorException::class, $failure->getPrevious()?->getPrevious());
        } finally {
            restore_error_handler();
        }
        self::assertSame([], $warnings);
    }

    public function testMalformedNativePayloadPreservesParserFailureWithoutEmittingWarnings(): void
    {
        $graph = (new PhpNativeTypeGraphCompiler())->compile(CompositionNativeCommand::class);
        $codec = new PhpNativeMessageCodec(CompositionNativeCommand::class, $graph);
        $codecs = new MessageCodecs(
            [CompositionNativeCommand::class => $codec],
            ['composition.native' => [1 => $codec]],
        );
        $warnings = [];
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            $warnings[] = [$severity, $message];

            return true;
        });

        try {
            $codecs->decode(new EncodedPayload(
                'composition.native',
                1,
                'php-native',
                'not-a-serialized-payload',
                $graph->fingerprint,
            ));
            self::fail('A malformed PHP-native payload was decoded.');
        } catch (\UnexpectedValueException $failure) {
            self::assertSame(
                'Native payload for ' . CompositionNativeCommand::class
                    . ' could not be decoded into the declared message type; inspect previous parser failure.',
                $failure->getMessage(),
            );
            self::assertInstanceOf(\ErrorException::class, $failure->getPrevious());
        } finally {
            restore_error_handler();
        }
        self::assertSame([], $warnings);
    }

    public function testManualHistoricalAndCustomCodecsDeclareTheirPersistedIdentity(): void
    {
        $upcaster = new readonly class implements MessageUpcaster {
            public function upcast(array $payload): array
            {
                return ['value' => $payload['legacy_value'] ?? null];
            }
        };
        $historical = new UpcastingJsonMessageCodec(CompositionJsonCommand::class, [$upcaster]);
        $custom = new CompositionCustomCodec();
        $codecs = new MessageCodecs(
            [CompositionCustomCommand::class => $custom],
            [
                'composition.json' => [1 => $historical],
                'composition.custom' => [1 => $custom],
            ],
        );

        self::assertEquals(
            new CompositionJsonCommand('old'),
            $codecs->decode(new EncodedPayload(
                'composition.json',
                1,
                'json',
                '{"legacy_value":"old"}',
            )),
        );
        self::assertInstanceOf(
            CompositionCustomCommand::class,
            $codecs->decode(new EncodedPayload('composition.custom', 1, 'custom', '{}')),
        );
        self::assertSame('custom', $codecs->encode(new CompositionCustomCommand())->codec);
    }

    public function testEncoderRejectsCodecDifferentFromPayloadDeclaration(): void
    {
        $codec = new JsonMessageCodec(CompositionCustomCommand::class);
        $codecs = new MessageCodecs(
            [CompositionCustomCommand::class => $codec],
            ['composition.custom' => [1 => $codec]],
        );

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(
            'Encoder codec mismatch for message ' . CompositionCustomCommand::class
            . ' (composition.custom v1): #[Payload] declares "custom", registered encoder declares "json".',
        );

        $codecs->encode(new CompositionCustomCommand());
    }

    public function testAutomaticCodecFactoryNamesUnsupportedCustomCodecAndMessage(): void
    {
        $registry = (new RegistryCompiler())->compile(new ExplicitClassSource([
            CompositionCustomCommand::class,
            CompositionCustomHandler::class,
        ]))->requireRegistry();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(
            'Cannot automatically build codec "custom" for durable message '
            . CompositionCustomCommand::class . ' (composition.custom v1); '
            . 'construct MessageCodecs explicitly for custom codecs.',
        );

        MessageCodecs::fromRegistry($registry);
    }

    public function testPostgresRuntimeBuildsOneConsistentProcessLocalComposition(): void
    {
        $handler = new CompositionJsonHandler();
        $pdo = self::createStub(\PDO::class);
        $pdo->method('setAttribute')->willReturn(true);
        $runtime = PostgresRuntime::create(
            pdo: $pdo,
            registry: $this->registry(),
            handlers: new HandlerServices([
                CompositionJsonHandler::class => $handler,
                CompositionNativeHandler::class => new CompositionNativeHandler(),
            ]),
            policies: new DeliveryPolicies([new DeliveryPolicy(TestDeliveryPolicy::Default)]),
            profiles: new WorkerProfiles([new WorkerProfile(TestWorkerProfile::Default)]),
            schema: 'message_bus_test',
        );

        self::assertInstanceOf(PostgresDeliveryBackend::class, $runtime->backend);
        self::assertInstanceOf(DeliveryWorkerRuntime::class, $runtime->worker);
        self::assertInstanceOf(PostgresSchemaManager::class, $runtime->schemaManager);
        self::assertInstanceOf(DeliveryOperations::class, $runtime->deliveries);
        self::assertInstanceOf(DeliveryMaintenance::class, $runtime->deliveryMaintenance);
        self::assertInstanceOf(PostgresWorkerControl::class, $runtime->workerControl);
        self::assertTrue($runtime->codecs->canEncode(CompositionJsonCommand::class));
        self::assertSame($runtime->registry->fingerprint, $this->registry()->fingerprint);
        $binding = $runtime->registry->handlersFor(new CompositionJsonCommand('route'))[0];
        self::assertSame(TestWorkerProfile::Default, $runtime->routes->route($binding)->profile);
    }

    public function testPostgresRuntimeAllowsAnExplicitRouteOverride(): void
    {
        $pdo = self::createStub(\PDO::class);
        $pdo->method('setAttribute')->willReturn(true);
        $routes = new DeliveryRoutes([
            'command.composition-json' => new DeliveryRoute(
                TestWorkerProfile::Priority,
                TestDeliveryPolicy::Override,
            ),
            'command.composition-native' => new DeliveryRoute(
                TestWorkerProfile::Priority,
                TestDeliveryPolicy::Override,
            ),
        ]);
        $runtime = PostgresRuntime::create(
            pdo: $pdo,
            registry: $this->registry(),
            handlers: new HandlerServices([
                CompositionJsonHandler::class => new CompositionJsonHandler(),
                CompositionNativeHandler::class => new CompositionNativeHandler(),
            ]),
            policies: new DeliveryPolicies([new DeliveryPolicy(TestDeliveryPolicy::Override)]),
            profiles: new WorkerProfiles([new WorkerProfile(TestWorkerProfile::Priority)]),
            routes: $routes,
        );

        self::assertSame($routes, $runtime->routes);
        $binding = $runtime->registry->handlersFor(new CompositionJsonCommand('override'))[0];
        self::assertSame(TestDeliveryPolicy::Override, $runtime->routes->route($binding)->policy);
        self::assertSame(TestWorkerProfile::Priority, $runtime->routes->route($binding)->profile);
    }

    public function testPostgresRuntimeRejectsAnAttributeRouteWithUnknownPolicy(): void
    {
        $pdo = self::createStub(\PDO::class);

        try {
            PostgresRuntime::create(
                pdo: $pdo,
                registry: $this->registry(),
                handlers: new HandlerServices([]),
                policies: new DeliveryPolicies([]),
                profiles: new WorkerProfiles([new WorkerProfile(TestWorkerProfile::Default)]),
            );
            self::fail('Runtime accepted an attribute route with an unknown policy.');
        } catch (InvalidMessageBusConfiguration $failure) {
            self::assertSame(['MBC004', 'MBC004'], array_column($failure->diagnostics, 'code'));
            self::assertStringContainsString('command.composition-json', $failure->getMessage());
            self::assertSame(
                ['command.composition-json', 'command.composition-native'],
                array_column($failure->diagnostics, 'symbol'),
            );
            self::assertSame(
                [
                    'policy is not registered; available policies: none',
                    'policy is not registered; available policies: none',
                ],
                array_column($failure->diagnostics, 'actual'),
            );
        }
    }

    public function testConsoleCommandsCanBeRegisteredInAnExistingHostApplication(): void
    {
        $application = new Application('host-console', '1.0.0');

        Console::registerRegistry(
            $application,
            new RegistryCompiler(),
            new ExplicitClassSource([]),
            sys_get_temp_dir() . '/message-bus-host-registry.json',
        );

        self::assertSame('host-console', $application->getName());
        self::assertSame('1.0.0', $application->getVersion());
        self::assertTrue($application->has('registry:check'));
        self::assertTrue($application->has('registry:compile'));
    }

    private function registry(): CompiledRegistry
    {
        return (new RegistryCompiler())->compile(new ExplicitClassSource([
            CompositionJsonCommand::class,
            CompositionJsonHandler::class,
            CompositionNativeCommand::class,
            CompositionNativeHandler::class,
        ]))->requireRegistry();
    }
}

final class CompositionContainerFailure extends \RuntimeException {}

#[MessageName('composition.json')]
#[Payload(version: 2)]
final readonly class CompositionJsonCommand implements Command
{
    public function __construct(public string $value) {}
}

final class CompositionJsonHandler
{
    #[Handler(bindingId: 'command.composition-json')]
    #[Delivery(TestWorkerProfile::Default, TestDeliveryPolicy::Default)]
    public function __invoke(CompositionJsonCommand $command): void {}
}

final readonly class CompositionNativeValue
{
    public function __construct(public string $value) {}
}

#[MessageName('composition.native')]
#[Payload(codec: 'php-native')]
final readonly class CompositionNativeCommand implements Command
{
    public function __construct(public CompositionNativeValue $value) {}
}

final class CompositionNativeHandler
{
    #[Handler(bindingId: 'command.composition-native')]
    #[Delivery(TestWorkerProfile::Default, TestDeliveryPolicy::Default)]
    public function __invoke(CompositionNativeCommand $command): void {}
}

#[MessageName('composition.custom')]
#[Payload(codec: 'custom')]
final readonly class CompositionCustomCommand implements Command {}

final class CompositionCustomHandler
{
    #[Handler(bindingId: 'command.composition-custom')]
    #[Delivery(TestWorkerProfile::Default, TestDeliveryPolicy::Default)]
    public function __invoke(CompositionCustomCommand $command): void {}
}

/** @implements MessageCodec<CompositionCustomCommand> */
final class CompositionCustomCodec implements MessageCodec
{
    public int $decodeCalls = 0;

    public function __construct(private readonly ?string $fingerprint = null) {}

    public function codecId(): string
    {
        return 'custom';
    }

    public function compatibilityFingerprint(): ?string
    {
        return $this->fingerprint;
    }

    public function encode(Message $message): string
    {
        if (!$message instanceof CompositionCustomCommand) {
            throw new \InvalidArgumentException('Composition custom codec received an unexpected message type.');
        }

        return '{}';
    }

    public function decode(string $payload): Message
    {
        ++$this->decodeCalls;
        if ($payload !== '{}') {
            throw new \UnexpectedValueException('Composition custom payload must be an empty JSON object.');
        }

        return new CompositionCustomCommand();
    }
}
