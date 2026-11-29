<?php

declare(strict_types=1);

namespace Wolfcharaa\MessageBus\Tests;

use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Wolfcharaa\MessageBus\Adapter\InMemoryDeliveryBackend;
use Wolfcharaa\MessageBus\Adapter\Postgres\PostgresDeliveryBackend;
use Wolfcharaa\MessageBus\Attribute\MessageName;
use Wolfcharaa\MessageBus\Attribute\Payload;
use Wolfcharaa\MessageBus\Codec\EncodedPayload;
use Wolfcharaa\MessageBus\Codec\JsonMessageCodec;
use Wolfcharaa\MessageBus\Codec\MessageCodecs;
use Wolfcharaa\MessageBus\Codec\PhpNativeTypeGraph;
use Wolfcharaa\MessageBus\Codec\PhpNativeTypeGraphCompiler;
use Wolfcharaa\MessageBus\Codec\UpcastingJsonMessageCodec;
use Wolfcharaa\MessageBus\Context\MessageContext;
use Wolfcharaa\MessageBus\Contract\Command;
use Wolfcharaa\MessageBus\Contract\Message;
use Wolfcharaa\MessageBus\Contract\Query;
use Wolfcharaa\MessageBus\DefaultMessageBus;
use Wolfcharaa\MessageBus\Delivery\ControlActor;
use Wolfcharaa\MessageBus\Delivery\DeliveryAcceptance;
use Wolfcharaa\MessageBus\Delivery\DeliveryDraft;
use Wolfcharaa\MessageBus\Delivery\DeliveryPolicies;
use Wolfcharaa\MessageBus\Delivery\DeliveryPolicy;
use Wolfcharaa\MessageBus\Delivery\DeliveryState;
use Wolfcharaa\MessageBus\Delivery\ReplayReceipt;
use Wolfcharaa\MessageBus\HandlerServices;
use Wolfcharaa\MessageBus\Idempotency\IdempotencyIdentity;
use Wolfcharaa\MessageBus\Idempotency\IdempotencyIdentityResolver;
use Wolfcharaa\MessageBus\Idempotency\IdempotencyIdentityResolvers;
use Wolfcharaa\MessageBus\Idempotency\IdempotencyKey;
use Wolfcharaa\MessageBus\Idempotency\IntentFingerprint;
use Wolfcharaa\MessageBus\Idempotency\TargetIdempotencyResolver;
use Wolfcharaa\MessageBus\Identity\CorrelationId;
use Wolfcharaa\MessageBus\Identity\DeliveryId;
use Wolfcharaa\MessageBus\Identity\MessageId;
use Wolfcharaa\MessageBus\Identity\RandomIdentityGenerator;
use Wolfcharaa\MessageBus\Metadata\MessageMetadata;
use Wolfcharaa\MessageBus\Registry\CompiledRegistry;
use Wolfcharaa\MessageBus\Registry\HandlerBinding;
use Wolfcharaa\MessageBus\Registry\MessageRole;
use Wolfcharaa\MessageBus\Routing\DeliveryRoute;
use Wolfcharaa\MessageBus\Routing\DeliveryRoutes;
use Wolfcharaa\MessageBus\Tooling\Migration\V6ImportConfiguration;
use Wolfcharaa\MessageBus\Tooling\Migration\V6ImportFailed;
use Wolfcharaa\MessageBus\Tooling\Migration\V6MessageMigration;
use Wolfcharaa\MessageBus\Tooling\Migration\V6QueueImporter;
use Wolfcharaa\MessageBus\Tooling\Migration\V6TargetMigration;
use Wolfcharaa\MessageBus\Worker\WorkerControlScope;
use Wolfcharaa\MessageBus\Worker\WorkerDesiredState;
use Wolfcharaa\MessageBus\Worker\WorkerStatus;
use Wolfcharaa\MessageBus\Worker\WorkerStatusFilter;

final class ErrorContextTest extends TestCase
{
    public function testBusCompositionFailuresIdentifyMessageBindingAndMissingDependency(): void
    {
        $queryBinding = $this->binding(
            'query.error-context',
            ErrorContextQuery::class,
            MessageRole::Query,
            ErrorContextQueryHandler::class,
        );
        $failure = $this->failure(static fn(): DefaultMessageBus => new DefaultMessageBus(
            new CompiledRegistry([ErrorContextQuery::class => [$queryBinding]], 'fingerprint'),
            new HandlerServices([]),
            new DeliveryRoutes([]),
        ));
        self::assertInstanceOf(\InvalidArgumentException::class, $failure);
        self::assertSame(
            'Missing handler service ' . ErrorContextQueryHandler::class
            . ' for binding "query.error-context" of message ' . ErrorContextQuery::class . '.',
            $failure->getMessage(),
        );

        $contextBinding = $this->binding(
            'query.custom-context',
            ErrorContextQuery::class,
            MessageRole::Query,
            ErrorContextQueryHandler::class,
            ErrorContextMessageContext::class,
        );
        $failure = $this->failure(static fn(): DefaultMessageBus => new DefaultMessageBus(
            new CompiledRegistry([ErrorContextQuery::class => [$contextBinding]], 'fingerprint'),
            new HandlerServices([ErrorContextQueryHandler::class => new ErrorContextQueryHandler()]),
            new DeliveryRoutes([]),
        ));
        self::assertInstanceOf(\InvalidArgumentException::class, $failure);
        self::assertSame(
            'Missing context factory ' . ErrorContextMessageContext::class
            . ' for binding "query.custom-context" of message ' . ErrorContextQuery::class . '.',
            $failure->getMessage(),
        );
    }

    public function testCommandCompositionFailuresIdentifyRouteAndDurableCapability(): void
    {
        $binding = $this->binding(
            'command.error-context',
            ErrorContextCommand::class,
            MessageRole::Command,
            ErrorContextCommandHandler::class,
        );
        $registry = new CompiledRegistry([ErrorContextCommand::class => [$binding]], 'fingerprint');
        $handlers = new HandlerServices([
            ErrorContextCommandHandler::class => new ErrorContextCommandHandler(),
        ]);

        $failure = $this->failure(static fn(): DefaultMessageBus => new DefaultMessageBus(
            $registry,
            $handlers,
            new DeliveryRoutes([]),
        ));
        self::assertInstanceOf(\InvalidArgumentException::class, $failure);
        self::assertSame(
            'Command binding "command.error-context" for message ' . ErrorContextCommand::class
            . ' requires one durable #[Delivery] route.',
            $failure->getMessage(),
        );

        $failure = $this->failure(static fn(): DefaultMessageBus => new DefaultMessageBus(
            $registry,
            $handlers,
            new DeliveryRoutes([
                'command.error-context' => new DeliveryRoute(
                    TestWorkerProfile::Default,
                    TestDeliveryPolicy::Default,
                ),
            ]),
        ));
        self::assertInstanceOf(\InvalidArgumentException::class, $failure);
        self::assertSame(
            'Durable binding "command.error-context" for message ' . ErrorContextCommand::class
            . ' requires a configured DurableRuntime and registered encoder.',
            $failure->getMessage(),
        );
    }

    public function testDispatchRoleAndCardinalityFailuresIdentifyMessageClassAndActualCount(): void
    {
        $bus = new DefaultMessageBus(
            new CompiledRegistry([], 'fingerprint'),
            new HandlerServices([]),
            new DeliveryRoutes([]),
        );

        $failure = $this->failure(static fn(): mixed => $bus->dispatch(new ErrorContextRolelessMessage()));
        self::assertInstanceOf(\LogicException::class, $failure);
        self::assertSame(
            'Message ' . ErrorContextRolelessMessage::class
            . ' has no supported role; implement exactly one of Query, Request, Command or Event.',
            $failure->getMessage(),
        );

        $failure = $this->failure(static fn(): mixed => $bus->dispatch(new ErrorContextQuery('value')));
        self::assertInstanceOf(\LogicException::class, $failure);
        self::assertSame(
            'Synchronous message ' . ErrorContextQuery::class
            . ' requires exactly one compiled handler; found 0.',
            $failure->getMessage(),
        );
    }

    public function testJsonCodecsIdentifyMessageClassAndMalformedObjectKey(): void
    {
        foreach ([
            new JsonMessageCodec(ErrorContextQuery::class),
            new UpcastingJsonMessageCodec(ErrorContextQuery::class, []),
        ] as $codec) {
            $failure = $this->failure(static fn(): Message => $codec->decode('{"0":"value"}'));
            self::assertInstanceOf(\UnexpectedValueException::class, $failure);
            self::assertSame(
                'JSON message payload for ' . ErrorContextQuery::class . ' contains non-string key 0.',
                $failure->getMessage(),
            );
        }
    }

    public function testAutomaticCodecFailuresIdentifyMessageAttributeAndWireIdentity(): void
    {
        $duplicatePayloadClass = $this->duplicatePayloadMessageClass();
        $cases = [
            [
                ErrorContextUnnamedCommand::class,
                'Cannot build a codec for durable message ' . ErrorContextUnnamedCommand::class
                . ': expected exactly one #[MessageName] attribute, found 0.',
                null,
            ],
            [
                $duplicatePayloadClass,
                'Cannot build a codec for durable message ' . $duplicatePayloadClass
                . ': expected at most one #[Payload] attribute, found 2.',
                null,
            ],
            [
                ErrorContextInvalidNameCommand::class,
                'Cannot build a codec for durable message ' . ErrorContextInvalidNameCommand::class
                . ': its #[MessageName] or #[Payload] attribute is invalid.',
                \InvalidArgumentException::class,
            ],
            [
                ErrorContextCustomCodecCommand::class,
                'Cannot automatically build codec "custom" for durable message '
                . ErrorContextCustomCodecCommand::class
                . ' (error.custom-codec v2); construct MessageCodecs explicitly for custom codecs.',
                null,
            ],
        ];
        foreach ($cases as [$messageClass, $message, $previousClass]) {
            $failure = $this->failure(static fn(): MessageCodecs => MessageCodecs::fromRegistry(
                self::durableRegistry($messageClass),
            ));
            self::assertInstanceOf(\LogicException::class, $failure);
            self::assertSame($message, $failure->getMessage());
            if ($previousClass === null) {
                self::assertNull($failure->getPrevious());
            } else {
                self::assertInstanceOf($previousClass, $failure->getPrevious());
                self::assertSame(
                    'MessageName value must match [a-z][a-z0-9._:-]{2,127}.',
                    $failure->getPrevious()->getMessage(),
                );
            }
        }

        $registry = new CompiledRegistry([
            ErrorContextDuplicateNameOne::class => [self::durableBinding(ErrorContextDuplicateNameOne::class)],
            ErrorContextDuplicateNameTwo::class => [self::durableBinding(ErrorContextDuplicateNameTwo::class)],
        ], 'fingerprint');
        $failure = $this->failure(static fn(): MessageCodecs => MessageCodecs::fromRegistry($registry));
        self::assertInstanceOf(\LogicException::class, $failure);
        self::assertSame(
            'Cannot build MessageCodecs: duplicate decoder identity error.duplicate-name v1.',
            $failure->getMessage(),
        );
    }

    public function testNativeGraphFailuresIdentifyRootPropertyPathAndMissingConcreteClass(): void
    {
        $compiler = new PhpNativeTypeGraphCompiler();
        $failure = $this->failure(fn(): PhpNativeTypeGraph => $this->compileNativeGraphUnchecked(
            $compiler,
            \stdClass::class,
        ));
        self::assertInstanceOf(\InvalidArgumentException::class, $failure);
        self::assertSame('Native graph root must implement Message.', $failure->getMessage());

        $path = ErrorContextNativeCommand::class . '.dependency';
        $failure = $this->failure(static fn(): PhpNativeTypeGraph => $compiler->compile(ErrorContextNativeCommand::class));
        self::assertInstanceOf(\LogicException::class, $failure);
        self::assertSame('Native graph path requires concrete types: ' . $path, $failure->getMessage());

        $failure = $this->failure(fn(): PhpNativeTypeGraph => $this->compileNativeGraphUnchecked(
            $compiler,
            ErrorContextNativeCommand::class,
            [$path => ['Application\MissingNativeDependency']],
        ));
        self::assertInstanceOf(\LogicException::class, $failure);
        self::assertSame(
            'Native graph concrete type does not exist: Application\MissingNativeDependency',
            $failure->getMessage(),
        );

        $failure = $this->failure(fn(): PhpNativeTypeGraph => $this->compileNativeGraphUnchecked(
            $compiler,
            ErrorContextNativeCommand::class,
            [$path => [ErrorContextWrongNativeDependency::class]],
        ));
        self::assertInstanceOf(\LogicException::class, $failure);
        self::assertSame(
            'Native graph concrete type ' . ErrorContextWrongNativeDependency::class
            . ' is incompatible with path ' . $path . ' declared as '
            . ErrorContextNativeDependency::class . '.',
            $failure->getMessage(),
        );
    }

    public function testNativeGraphFingerprintIncludesSerializationStructureAndRejectsActiveHooks(): void
    {
        $compiler = new PhpNativeTypeGraphCompiler();
        $graph = $compiler->compile(ErrorContextNativeStructureCommand::class);
        $properties = $graph->properties[ErrorContextNativeStructureCommand::class];
        $graphJson = json_decode($graph->toJson(), true, 512, JSON_THROW_ON_ERROR);
        if (!\is_array($graphJson)) {
            self::fail('Native graph JSON must decode to an array.');
        }

        self::assertSame(2, $graphJson['schema'] ?? null);
        self::assertSame([
            'declaring_class' => ErrorContextNativeStructureCommand::class,
            'visibility' => 'public',
            'readonly' => false,
            'type' => '?string',
            'has_default' => true,
            'default_fingerprint' => hash('sha256', serialize(null)),
            'concrete' => [],
        ], $properties['nullable']);
        self::assertSame('private', $properties['hidden']['visibility']);
        self::assertSame('string', $properties['hidden']['type']);
        self::assertSame([
            'parent' => null,
            'final' => true,
            'readonly' => false,
            'enum' => false,
        ], $graph->classMetadata[ErrorContextNativeStructureCommand::class]);

        $failure = $this->failure(static fn(): PhpNativeTypeGraph => $compiler->compile(
            ErrorContextNativeWakeupCommand::class,
        ));
        self::assertInstanceOf(\LogicException::class, $failure);
        self::assertSame(
            'Native graph class ' . ErrorContextNativeWakeupCommand::class
            . ' declares unsupported method __unserialize; built-in php-native codec only accepts passive property graphs. '
            . 'Use JSON or a custom codec.',
            $failure->getMessage(),
        );

        $failure = $this->failure(static fn(): PhpNativeTypeGraph => $compiler->compile(
            ErrorContextNativeSerializableCommand::class,
        ));
        self::assertInstanceOf(\LogicException::class, $failure);
        self::assertSame(
            'Native graph class ' . ErrorContextNativeSerializableCommand::class
            . ' implements unsupported Serializable; built-in php-native codec only accepts passive property graphs. '
            . 'Use JSON or a custom codec.',
            $failure->getMessage(),
        );
    }

    public function testInMemoryDuplicateAndReplayFailuresIdentifyDeliveryAndReason(): void
    {
        $clock = new ErrorContextClock();
        $backend = new InMemoryDeliveryBackend($clock);
        $actor = new ControlActor('tester', 'verify replay diagnostics');
        $duplicate = $this->draft('delivery:error-duplicate', new DeliveryPolicy(TestDeliveryPolicy::Default));
        $backend->accept($duplicate);

        $failure = $this->failure(static fn(): DeliveryAcceptance => $backend->accept($duplicate));
        self::assertInstanceOf(\LogicException::class, $failure);
        self::assertSame('Delivery delivery:error-duplicate already exists.', $failure->getMessage());
        self::assertSame(DeliveryState::Accepted, $backend->status($duplicate->deliveryId)?->state);

        $missingId = new DeliveryId('delivery:error-missing');
        $failure = $this->failure(static fn(): ReplayReceipt => $backend->replay(
            $missingId,
            new DeliveryPolicy(TestDeliveryPolicy::Replay),
            $actor,
        ));
        self::assertInstanceOf(\LogicException::class, $failure);
        self::assertSame(
            'Delivery delivery:error-missing cannot be replayed: no retained terminal delivery exists.',
            $failure->getMessage(),
        );

        $backend = new InMemoryDeliveryBackend($clock);
        $succeeded = $this->draft('delivery:error-succeeded', new DeliveryPolicy(TestDeliveryPolicy::Default));
        $backend->accept($succeeded);
        $claim = $backend->claim('default', 'worker:error-context');
        self::assertNotNull($claim);
        self::assertTrue($backend->succeed($claim));
        $failure = $this->failure(static fn(): ReplayReceipt => $backend->replay(
            $succeeded->deliveryId,
            new DeliveryPolicy(TestDeliveryPolicy::Replay),
            $actor,
        ));
        self::assertInstanceOf(\LogicException::class, $failure);
        self::assertSame(
            'Delivery delivery:error-succeeded cannot be replayed: successful deliveries are immutable.',
            $failure->getMessage(),
        );
        self::assertSame(DeliveryState::Succeeded, $backend->status($succeeded->deliveryId)?->state);
    }

    public function testOutcomeUnknownReplayFailuresIdentifySafetyRequirement(): void
    {
        $actor = new ControlActor('tester', 'verify outcome-unknown replay diagnostics');

        $clock = new ErrorContextClock();
        $backend = new InMemoryDeliveryBackend($clock);
        $unsafe = $this->outcomeUnknown(
            $backend,
            $clock,
            'delivery:error-outcome-unknown',
            new DeliveryPolicy(TestDeliveryPolicy::Source, leaseSeconds: 1, replayWindowSeconds: 3_600),
        );
        $failure = $this->failure(static fn(): ReplayReceipt => $backend->replay(
            $unsafe,
            new DeliveryPolicy(TestDeliveryPolicy::NonIdempotentReplay),
            $actor,
        ));
        self::assertInstanceOf(\LogicException::class, $failure);
        self::assertSame(
            'Delivery delivery:error-outcome-unknown cannot be replayed after outcome_unknown without an idempotent replay policy.',
            $failure->getMessage(),
        );
        self::assertSame(DeliveryState::OutcomeUnknown, $backend->status($unsafe)?->state);

        $clock = new ErrorContextClock();
        $backend = new InMemoryDeliveryBackend($clock);
        $expired = $this->outcomeUnknown(
            $backend,
            $clock,
            'delivery:error-expired-window',
            new DeliveryPolicy(TestDeliveryPolicy::Source, leaseSeconds: 1, idempotent: true, replayWindowSeconds: 1),
        );
        $failure = $this->failure(static fn(): ReplayReceipt => $backend->replay(
            $expired,
            new DeliveryPolicy(TestDeliveryPolicy::SafeReplay, idempotent: true),
            $actor,
        ));
        self::assertInstanceOf(\LogicException::class, $failure);
        self::assertSame(
            'Delivery delivery:error-expired-window cannot be replayed: its persisted replay safety window has expired or is disabled.',
            $failure->getMessage(),
        );

        $clock = new ErrorContextClock();
        $backend = new InMemoryDeliveryBackend($clock);
        $missingTimestamp = $this->outcomeUnknown(
            $backend,
            $clock,
            'delivery:error-missing-timestamp',
            new DeliveryPolicy(TestDeliveryPolicy::Source, leaseSeconds: 1, idempotent: true, replayWindowSeconds: 3_600),
        );
        $acceptedAtProperty = new \ReflectionProperty($backend, 'acceptedAt');
        /** @var array<string, \DateTimeImmutable> $acceptedAt */
        $acceptedAt = $acceptedAtProperty->getValue($backend);
        unset($acceptedAt[$missingTimestamp->value]);
        $acceptedAtProperty->setValue($backend, $acceptedAt);

        $failure = $this->failure(static fn(): ReplayReceipt => $backend->replay(
            $missingTimestamp,
            new DeliveryPolicy(TestDeliveryPolicy::SafeReplay, idempotent: true),
            $actor,
        ));
        self::assertInstanceOf(\LogicException::class, $failure);
        self::assertSame(
            'Retained delivery delivery:error-missing-timestamp has no acceptance timestamp required for replay safety.',
            $failure->getMessage(),
        );
    }

    public function testIdempotencyFailuresIdentifyInvalidFieldTargetAndKeyDigest(): void
    {
        $fingerprint = new IntentFingerprint('sha256', 1, hash('sha256', 'intent'));
        $key = new IdempotencyKey('customer:42');
        $resolver = new readonly class ($key, $fingerprint) implements IdempotencyIdentityResolver {
            public function __construct(
                private IdempotencyKey $key,
                private IntentFingerprint $fingerprint,
            ) {}

            public function resolve(Message $message, string $targetId): IdempotencyIdentity
            {
                return new IdempotencyIdentity($targetId, $this->key, $this->fingerprint);
            }
        };
        $invalid = [
            [static fn(): IdempotencyKey => new IdempotencyKey(''), 'Idempotency key must contain 1..512 bytes.'],
            [
                static fn(): IntentFingerprint => new IntentFingerprint('X', 1, hash('sha256', 'intent')),
                'IntentFingerprint algorithm must match [a-z][a-z0-9._-]{1,31}.',
            ],
            [
                static fn(): IntentFingerprint => new IntentFingerprint('sha256', 0, hash('sha256', 'intent')),
                'IntentFingerprint version must be at least 1.',
            ],
            [
                static fn(): IntentFingerprint => new IntentFingerprint('sha256', 1, 'invalid'),
                'IntentFingerprint digest must be a lowercase SHA-256 digest.',
            ],
            [
                static fn(): IdempotencyIdentity => new IdempotencyIdentity('', $key, $fingerprint),
                'IdempotencyIdentity targetId must not be empty.',
            ],
            [
                static fn(): TargetIdempotencyResolver => new TargetIdempotencyResolver('', $resolver),
                'Idempotency resolver target must not be empty.',
            ],
            [
                static fn(): IdempotencyIdentityResolvers => new IdempotencyIdentityResolvers([
                    new TargetIdempotencyResolver('customer.write', $resolver),
                    new TargetIdempotencyResolver('customer.write', $resolver),
                ]),
                'Duplicate idempotency resolver for target customer.write.',
            ],
        ];
        foreach ($invalid as [$operation, $message]) {
            $failure = $this->failure($operation);
            self::assertInstanceOf(\InvalidArgumentException::class, $failure);
            self::assertSame($message, $failure->getMessage());
        }

        $resolvers = new IdempotencyIdentityResolvers([]);
        $failure = $this->failure(static fn(): IdempotencyIdentity => $resolvers->resolve(
            new ErrorContextQuery('value'),
            'customer.write',
        ));
        self::assertInstanceOf(\LogicException::class, $failure);
        self::assertSame(
            'No idempotency resolver is registered for target customer.write.',
            $failure->getMessage(),
        );
        self::assertSame(hash('sha256', 'customer:42'), $key->digest());
    }

    public function testWorkerValueFailuresIdentifyEveryViolatedInvariant(): void
    {
        $now = new \DateTimeImmutable('2026-11-28T10:00:00+00:00');
        $invalid = [
            [
                static fn(): WorkerControlScope => WorkerControlScope::profile('A'),
                'WorkerControlScope profile must match [a-z0-9][a-z0-9._-]{1,63}.',
            ],
            [
                static fn(): WorkerStatus => new WorkerStatus('worker', 'profile', 1, 'running', 0, $now, $now, capacity: 0),
                'WorkerStatus capacity must be at least 1.',
            ],
            [
                static fn(): WorkerStatus => new WorkerStatus('worker', 'profile', 1, 'running', -1, $now, $now),
                'WorkerStatus activeAttempts must not be negative.',
            ],
            [
                static fn(): WorkerStatus => new WorkerStatus('worker', 'profile', 1, 'running', 0, $now, $now, requiredGlobalRevision: -1),
                'WorkerStatus requiredGlobalRevision must not be negative.',
            ],
            [
                static fn(): WorkerStatus => new WorkerStatus('worker', 'profile', 1, 'running', 0, $now, $now, requiredProfileRevision: -1),
                'WorkerStatus requiredProfileRevision must not be negative.',
            ],
            [
                static fn(): WorkerStatus => new WorkerStatus('worker', 'profile', 1, 'paused', 0, $now, $now, drained: true),
                'WorkerStatus drained requires effectiveDesiredState paused.',
            ],
            [
                static fn(): WorkerStatus => new WorkerStatus('worker', 'profile', 1, 'paused', 1, $now, $now, effectiveDesiredState: WorkerDesiredState::Paused, drained: true),
                'WorkerStatus drained requires activeAttempts 0.',
            ],
            [
                static fn(): WorkerStatus => new WorkerStatus('worker', 'profile', 1, 'paused', 0, $now, $now, effectiveDesiredState: WorkerDesiredState::Paused, stale: true, drained: true),
                'WorkerStatus drained cannot also be stale.',
            ],
            [static fn(): WorkerStatusFilter => new WorkerStatusFilter(profile: ''), 'WorkerStatusFilter profile must not be empty.'],
            [static fn(): WorkerStatusFilter => new WorkerStatusFilter(instance: ''), 'WorkerStatusFilter instance must not be empty.'],
            [
                static fn(): WorkerStatusFilter => new WorkerStatusFilter(profile: 'profile', instance: 'worker'),
                'WorkerStatusFilter accepts either profile or instance, not both.',
            ],
            [
                static fn(): WorkerStatusFilter => new WorkerStatusFilter(staleAfterSeconds: 0),
                'WorkerStatusFilter staleAfterSeconds must be at least 1.',
            ],
        ];

        foreach ($invalid as [$operation, $message]) {
            $failure = $this->failure($operation);
            self::assertInstanceOf(\InvalidArgumentException::class, $failure);
            self::assertSame($message, $failure->getMessage());
        }
    }

    public function testV6MigrationFailuresRetainLegacyIdentityAndOriginalCause(): void
    {
        $invalidTarget = $this->failure(static fn(): V6TargetMigration => new V6TargetMigration(
            '',
            TestWorkerProfile::Default,
            TestDeliveryPolicy::Default,
        ));
        self::assertInstanceOf(\InvalidArgumentException::class, $invalidTarget);
        self::assertSame('V6 target migration targetId must not be empty.', $invalidTarget->getMessage());

        $configuration = new V6ImportConfiguration([], []);
        $missingMessage = $this->failure(static fn(): V6MessageMigration => $configuration->message('legacy.customer'));
        self::assertInstanceOf(\LogicException::class, $missingMessage);
        self::assertSame('No v6 message migration for legacy.customer.', $missingMessage->getMessage());
        $missingTarget = $this->failure(static fn(): V6TargetMigration => $configuration->target('legacy.handler'));
        self::assertInstanceOf(\LogicException::class, $missingTarget);
        self::assertSame('No v6 target migration for legacy.handler.', $missingTarget->getMessage());

        $cause = new \UnexpectedValueException('Legacy envelope has no message object.');
        $failure = new V6ImportFailed('legacy-job-42', $cause);
        self::assertSame('legacy-job-42', $failure->legacyQueueJobId);
        self::assertSame(
            'V6 queue row "legacy-job-42" cannot be imported; '
            . 'inspect getPrevious() for the protected original cause.',
            $failure->getMessage(),
        );
        self::assertStringNotContainsString($cause->getMessage(), $failure->getMessage());
        self::assertSame($cause, $failure->getPrevious());

        $pdo = self::createStub(\PDO::class);
        $importer = new V6QueueImporter(
            $pdo,
            new PostgresDeliveryBackend($pdo),
            new CompiledRegistry([], 'fingerprint'),
            new MessageCodecs([], []),
            new DeliveryPolicies([]),
            new RandomIdentityGenerator(),
            $configuration,
        );
        foreach (['', '01', '-0', '9223372036854775808', '-9223372036854775809'] as $cursor) {
            $invalidCursor = $this->failure(static fn(): mixed => $importer->import(
                new \DateTimeImmutable('2000-01-01T00:00:00+00:00'),
                afterLegacyQueueJobId: $cursor,
            ));
            self::assertInstanceOf(\InvalidArgumentException::class, $invalidCursor);
            self::assertSame(
                'V6 import cursor must be a canonical PostgreSQL bigint string or null.',
                $invalidCursor->getMessage(),
            );
        }
    }

    /**
     * @param class-string<Message<mixed>> $messageClass
     * @param class-string $handlerClass
     * @param class-string<MessageContext>|null $contextClass
     */
    private function binding(
        string $id,
        string $messageClass,
        MessageRole $role,
        string $handlerClass,
        ?string $contextClass = null,
    ): HandlerBinding {
        return new HandlerBinding(
            $id,
            $messageClass,
            $role,
            $handlerClass,
            '__invoke',
            $contextClass,
            null,
        );
    }

    /** @param class-string<Message<mixed>> $messageClass */
    private static function durableRegistry(string $messageClass): CompiledRegistry
    {
        return new CompiledRegistry([
            $messageClass => [self::durableBinding($messageClass)],
        ], 'fingerprint');
    }

    /** @param class-string<Message<mixed>> $messageClass */
    private static function durableBinding(string $messageClass): HandlerBinding
    {
        return new HandlerBinding(
            $messageClass,
            $messageClass,
            MessageRole::Command,
            ErrorContextCommandHandler::class,
            '__invoke',
            null,
            null,
        );
    }

    /** @return class-string<Message<mixed>> */
    private function duplicatePayloadMessageClass(): string
    {
        $class = __NAMESPACE__ . '\ErrorContextRuntimeDuplicatePayloadCommand';
        if (!class_exists($class, false)) {
            eval(<<<'PHP'
                namespace Wolfcharaa\MessageBus\Tests;

                #[\Wolfcharaa\MessageBus\Attribute\MessageName('error.duplicate-payload')]
                #[\Wolfcharaa\MessageBus\Attribute\Payload]
                #[\Wolfcharaa\MessageBus\Attribute\Payload(version: 2)]
                final readonly class ErrorContextRuntimeDuplicatePayloadCommand implements \Wolfcharaa\MessageBus\Contract\Command {}
                PHP);
        }
        if (!is_a($class, Message::class, true)) {
            throw new \LogicException('Runtime duplicate-payload fixture was not defined.');
        }

        return $class;
    }

    /** @param array<string, list<string>> $concretePaths */
    private function compileNativeGraphUnchecked(
        PhpNativeTypeGraphCompiler $compiler,
        string $messageClass,
        array $concretePaths = [],
    ): PhpNativeTypeGraph {
        $method = new \ReflectionMethod($compiler, 'compile');
        $graph = $method->invoke($compiler, $messageClass, $concretePaths);
        if (!$graph instanceof PhpNativeTypeGraph) {
            throw new \LogicException('Native graph compiler returned an unexpected result.');
        }

        return $graph;
    }

    private function draft(string $id, DeliveryPolicy $policy): DeliveryDraft
    {
        return new DeliveryDraft(
            new DeliveryId($id),
            new MessageMetadata(
                new MessageId('message:' . hash('sha256', $id)),
                new CorrelationId('correlation:' . hash('sha256', $id)),
                null,
                new \DateTimeImmutable('2026-11-28T10:00:00+00:00'),
            ),
            new EncodedPayload('error.command', 1, 'json', '{}'),
            'error.command',
            ErrorContextCommandHandler::class,
            '__invoke',
            'default',
            $policy,
        );
    }

    private function outcomeUnknown(
        InMemoryDeliveryBackend $backend,
        ErrorContextClock $clock,
        string $id,
        DeliveryPolicy $policy,
    ): DeliveryId {
        $draft = $this->draft($id, $policy);
        $backend->accept($draft);
        self::assertNotNull($backend->claim('default', 'worker:error-context'));
        $clock->advance('+2 seconds');
        self::assertSame(1, $backend->recoverExpired(1)->changed);
        self::assertSame(DeliveryState::OutcomeUnknown, $backend->status($draft->deliveryId)?->state);

        return $draft->deliveryId;
    }

    /** @param callable(): mixed $operation */
    private function failure(callable $operation): \Throwable
    {
        try {
            $operation();
        } catch (\Throwable $failure) {
            return $failure;
        }

        self::fail('Expected operation to fail.');
    }
}

/** @implements Query<string> */
final readonly class ErrorContextQuery implements Query
{
    public function __construct(public string $value) {}
}

final readonly class ErrorContextQueryHandler
{
    public function __invoke(ErrorContextQuery $query): string
    {
        return $query->value;
    }
}

final readonly class ErrorContextCommand implements Command {}

final readonly class ErrorContextUnnamedCommand implements Command {}

#[MessageName('INVALID')]
final readonly class ErrorContextInvalidNameCommand implements Command {}

#[MessageName('error.custom-codec')]
#[Payload(version: 2, codec: 'custom')]
final readonly class ErrorContextCustomCodecCommand implements Command {}

#[MessageName('error.duplicate-name')]
final readonly class ErrorContextDuplicateNameOne implements Command {}

#[MessageName('error.duplicate-name')]
final readonly class ErrorContextDuplicateNameTwo implements Command {}

interface ErrorContextNativeDependency {}

final class ErrorContextWrongNativeDependency {}

#[MessageName('error.native')]
#[Payload(codec: 'php-native')]
final readonly class ErrorContextNativeCommand implements Command
{
    public function __construct(public ErrorContextNativeDependency $dependency) {}
}

#[MessageName('error.native-structure')]
#[Payload(codec: 'php-native')]
final class ErrorContextNativeStructureCommand implements Command
{
    public ?string $nullable = null;

    private string $hidden = 'hidden';

    public function hidden(): string
    {
        return $this->hidden;
    }
}

#[MessageName('error.native-wakeup')]
#[Payload(codec: 'php-native')]
final class ErrorContextNativeWakeupCommand implements Command
{
    /** @param array<string, mixed> $data */
    public function __unserialize(array $data): void
    {
        if ($data !== []) {
            throw new \LogicException('Active test fixture must never be decoded.');
        }
    }
}

#[MessageName('error.native-serializable')]
#[Payload(codec: 'php-native')]
final class ErrorContextNativeSerializableCommand implements Command, \Serializable
{
    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        return [];
    }

    /** @param array<string, mixed> $data */
    public function __unserialize(array $data): void
    {
        if ($data !== []) {
            throw new \LogicException('Active test fixture must never be decoded.');
        }
    }

    public function serialize(): string
    {
        return '';
    }

    public function unserialize(string $data): void {}
}

final readonly class ErrorContextCommandHandler
{
    public function __invoke(ErrorContextCommand $command): void {}
}

interface ErrorContextMessageContext extends MessageContext {}

/** @implements Message<mixed> */
final readonly class ErrorContextRolelessMessage implements Message {}

final class ErrorContextClock implements ClockInterface
{
    private \DateTimeImmutable $current;

    public function __construct()
    {
        $this->current = new \DateTimeImmutable('2026-11-28T10:00:00+00:00');
    }

    public function now(): \DateTimeImmutable
    {
        return $this->current;
    }

    public function advance(string $modify): void
    {
        $this->current = $this->current->modify($modify);
    }
}
