<?php

declare(strict_types=1);

namespace Wolfcharaa\MessageBus\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Wolfcharaa\MessageBus\Adapter\Postgres\PostgresAtomicIdempotencyBoundary;
use Wolfcharaa\MessageBus\Adapter\Postgres\PostgresDeliveryBackend;
use Wolfcharaa\MessageBus\Adapter\Postgres\PostgresIdempotencyMaintenance;
use Wolfcharaa\MessageBus\Adapter\Postgres\PostgresSchemaManager;
use Wolfcharaa\MessageBus\Adapter\Postgres\PostgresWorkerControl;
use Wolfcharaa\MessageBus\Adapter\Symfony\Console;
use Wolfcharaa\MessageBus\Attribute\MessageName;
use Wolfcharaa\MessageBus\Attribute\Payload;
use Wolfcharaa\MessageBus\Codec\EncodedPayload;
use Wolfcharaa\MessageBus\Codec\JsonMessageCodec;
use Wolfcharaa\MessageBus\Codec\MessageCodecs;
use Wolfcharaa\MessageBus\Context\MessageContext;
use Wolfcharaa\MessageBus\Contract\Command;
use Wolfcharaa\MessageBus\Contract\Message;
use Wolfcharaa\MessageBus\Delivery\CancellationOutcome;
use Wolfcharaa\MessageBus\Delivery\ControlActor;
use Wolfcharaa\MessageBus\Delivery\DeliveryAcceptance;
use Wolfcharaa\MessageBus\Delivery\DeliveryDraft;
use Wolfcharaa\MessageBus\Delivery\DeliveryPolicies;
use Wolfcharaa\MessageBus\Delivery\DeliveryPolicy;
use Wolfcharaa\MessageBus\Delivery\DeliveryState;
use Wolfcharaa\MessageBus\Delivery\FailureCategory;
use Wolfcharaa\MessageBus\Delivery\MaintenanceReport;
use Wolfcharaa\MessageBus\Delivery\ReplayReceipt;
use Wolfcharaa\MessageBus\Idempotency\IdempotencyAttempt;
use Wolfcharaa\MessageBus\Idempotency\IdempotencyIdentity;
use Wolfcharaa\MessageBus\Idempotency\IdempotencyKey;
use Wolfcharaa\MessageBus\Idempotency\IdempotencyOutcome;
use Wolfcharaa\MessageBus\Idempotency\IdempotencyResult;
use Wolfcharaa\MessageBus\Idempotency\IntentFingerprint;
use Wolfcharaa\MessageBus\Identity\CorrelationId;
use Wolfcharaa\MessageBus\Identity\DeliveryId;
use Wolfcharaa\MessageBus\Identity\MessageId;
use Wolfcharaa\MessageBus\Identity\RandomIdentityGenerator;
use Wolfcharaa\MessageBus\Internal\LibraryVersion;
use Wolfcharaa\MessageBus\Metadata\MessageMetadata;
use Wolfcharaa\MessageBus\Middleware\HandlerMiddleware;
use Wolfcharaa\MessageBus\Middleware\NextHandler;
use Wolfcharaa\MessageBus\Observability\FailureDiagnostic;
use Wolfcharaa\MessageBus\Observability\FailureStage;
use Wolfcharaa\MessageBus\Registry\CompiledRegistry;
use Wolfcharaa\MessageBus\Registry\HandlerBinding;
use Wolfcharaa\MessageBus\Registry\MessageRole;
use Wolfcharaa\MessageBus\Registry\RegistryArtifact;
use Wolfcharaa\MessageBus\Registry\RegistryArtifactStore;
use Wolfcharaa\MessageBus\Tooling\Migration\V6ImportConfiguration;
use Wolfcharaa\MessageBus\Tooling\Migration\V6ImportFailed;
use Wolfcharaa\MessageBus\Tooling\Migration\V6ImportReport;
use Wolfcharaa\MessageBus\Tooling\Migration\V6MessageMigration;
use Wolfcharaa\MessageBus\Tooling\Migration\V6QueueImporter;
use Wolfcharaa\MessageBus\Tooling\Migration\V6TargetMigration;
use Wolfcharaa\MessageBus\Worker\WorkerControlOutcome;
use Wolfcharaa\MessageBus\Worker\WorkerControlReceipt;
use Wolfcharaa\MessageBus\Worker\WorkerControlScope;
use Wolfcharaa\MessageBus\Worker\WorkerDesiredState;
use Wolfcharaa\MessageBus\Worker\WorkerProfiles;
use Wolfcharaa\MessageBus\Worker\WorkerPruneReport;
use Wolfcharaa\MessageBus\Worker\WorkerStatus;
use Wolfcharaa\MessageBus\Worker\WorkerStatusFilter;

#[Group('integration')]
final class PostgresBackendIntegrationTest extends TestCase
{
    private \PDO $pdo;

    protected function setUp(): void
    {
        if (!\extension_loaded('pdo_pgsql')) {
            self::markTestSkipped('ext-pdo_pgsql is unavailable.');
        }
        $this->pdo = new \PDO(
            (string) getenv('MESSAGE_BUS_TEST_PGSQL_DSN'),
            (string) getenv('MESSAGE_BUS_TEST_PGSQL_USER'),
            (string) getenv('MESSAGE_BUS_TEST_PGSQL_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $this->pdo->exec(<<<'SQL'
            DROP TABLE IF EXISTS message_bus_test_effects CASCADE;
            DROP TABLE IF EXISTS message_bus__queue_jobs CASCADE;
            DROP TABLE IF EXISTS message_bus__idempotency_records CASCADE;
            DROP TABLE IF EXISTS message_bus__worker_instances CASCADE;
            DROP TABLE IF EXISTS message_bus__worker_control_operations CASCADE;
            DROP TABLE IF EXISTS message_bus__worker_desired_states CASCADE;
            DROP TABLE IF EXISTS message_bus__legacy_delivery_map CASCADE;
            DROP TABLE IF EXISTS message_bus__delivery_operations CASCADE;
            DROP TABLE IF EXISTS message_bus__delivery_attempts CASCADE;
            DROP TABLE IF EXISTS message_bus__deliveries CASCADE;
            DROP TABLE IF EXISTS message_bus__messages CASCADE;
            DROP TABLE IF EXISTS message_bus__schema_migrations CASCADE;
            SQL);
    }

    public function testManifestMigrationAndFencedLifecycle(): void
    {
        $schema = new PostgresSchemaManager($this->pdo);
        $schema->migrate();
        $schema->migrate();
        $schema->validate();
        $schema->validateCatalog();
        $migrations = $this->pdo->query(
            'SELECT count(*) FROM message_bus__schema_migrations',
        );
        self::assertInstanceOf(\PDOStatement::class, $migrations);
        self::assertSame('2', (string) $migrations->fetchColumn());

        $identities = new SequenceIdentities();
        $backend = new PostgresDeliveryBackend($this->pdo, $identities);
        $deliveryId = new DeliveryId('delivery:postgres-0001');
        $policy = new DeliveryPolicy(
            TestDeliveryPolicy::Integration,
            maxAttempts: 2,
            retryDelaySeconds: 0,
            leaseSeconds: 30,
            idempotent: true,
            retryLostAttempts: true,
            middleware: [PostgresPolicyMiddleware::class],
        );
        $acceptance = $backend->accept(new DeliveryDraft(
            $deliveryId,
            new MessageMetadata(
                new MessageId('message:postgres-0001'),
                new CorrelationId('correlation:postgres-0001'),
                null,
                new \DateTimeImmutable('2026-11-22T10:00:00+00:00'),
                ['tenant' => 'one'],
            ),
            new EncodedPayload('test.command', 1, 'json', '{"value":1}'),
            'test.command',
            'TestHandler',
            '__invoke',
            'default',
            $policy,
        ));
        self::assertSame(DeliveryState::Accepted, $acceptance->state);
        $status = $backend->status($deliveryId);
        self::assertNotNull($status);
        self::assertSame(DeliveryState::Accepted, $status->state);

        $first = $backend->claim('default', 'worker:integration');
        self::assertNotNull($first);
        self::assertSame(TestDeliveryPolicy::Integration, $first->delivery->policy->id);
        self::assertSame([PostgresPolicyMiddleware::class], $first->delivery->policy->middleware);
        self::assertTrue($backend->heartbeat($first));
        self::assertFalse($backend->cancellationRequested($first));
        $failure = new FailureDiagnostic(FailureStage::HandlerResolution, \RuntimeException::class);
        self::assertTrue($backend->fail($first, FailureCategory::Retryable, $failure->encode()));
        $status = $backend->status($deliveryId);
        self::assertNotNull($status);
        self::assertSame(DeliveryState::RetryWait, $status->state);
        self::assertEquals($first->attempt->attemptId, $status->lastFailureAttemptId);
        self::assertEquals($failure, $status->lastFailure);
        self::assertFalse($backend->succeed($first), 'A settled lease cannot settle again.');

        $second = $backend->claim('default', 'worker:integration');
        self::assertNotNull($second);
        self::assertTrue($backend->succeed($second));
        $status = $backend->status($deliveryId);
        self::assertNotNull($status);
        self::assertSame(DeliveryState::Succeeded, $status->state);
        self::assertSame(FailureCategory::Retryable->value, $status->lastFailureCategory);
        self::assertEquals($first->attempt->attemptId, $status->lastFailureAttemptId);
        self::assertEquals($failure, $status->lastFailure);
        self::assertSame(
            CancellationOutcome::AlreadyTerminal,
            $backend->cancel($deliveryId, new ControlActor('tester', 'late cancel'))->outcome,
        );

        $this->pdo->beginTransaction();
        $stagedId = new DeliveryId('delivery:postgres-0002');
        $staged = $backend->accept(new DeliveryDraft(
            $stagedId,
            new MessageMetadata(
                new MessageId('message:postgres-0002'),
                new CorrelationId('correlation:postgres-0002'),
                null,
                new \DateTimeImmutable('2026-11-22T10:00:00+00:00'),
            ),
            new EncodedPayload('test.command', 1, 'json', '{"value":2}'),
            'test.command',
            'TestHandler',
            '__invoke',
            'default',
            $policy,
        ));
        self::assertSame(DeliveryState::Staged, $staged->state);
        self::assertNotNull($backend->status($stagedId));
        $this->pdo->rollBack();
        self::assertNull($backend->status($stagedId));
    }

    public function testAtomicIdempotencyOwnsEffectTransactionAndRetention(): void
    {
        (new PostgresSchemaManager($this->pdo))->migrate();
        $deliveryId = new DeliveryId('delivery:idempotency-0001');
        $this->acceptDelivery($deliveryId);
        $this->pdo->exec('CREATE TABLE message_bus_test_effects (effect_key text PRIMARY KEY)');

        $boundary = new PostgresAtomicIdempotencyBoundary($this->pdo);
        $first = $this->idempotencyAttempt($deliveryId, 'same-key', 'same-intent');
        $insert = function (): void {
            $this->pdo->exec("INSERT INTO message_bus_test_effects (effect_key) VALUES ('same-key')");
        };
        self::assertSame(IdempotencyOutcome::Executed, $boundary->execute($first, $insert)->outcome);

        $replayedEffect = false;
        self::assertSame(
            IdempotencyOutcome::Replayed,
            $boundary->execute($first, static function () use (&$replayedEffect): void {
                $replayedEffect = true;
            })->outcome,
        );
        self::assertFalse($replayedEffect);

        try {
            $boundary->execute(
                $this->idempotencyAttempt($deliveryId, 'same-key', 'different-intent'),
                static function (): void {},
            );
            self::fail('A conflicting idempotency intent was accepted.');
        } catch (\LogicException $failure) {
            self::assertSame(
                'Idempotency key digest ' . hash('sha256', 'same-key')
                . ' for target "test.command" conflicts with a different intent fingerprint.',
                $failure->getMessage(),
            );
        }

        $rollback = $this->idempotencyAttempt($deliveryId, 'rollback-key', 'rollback-intent');

        try {
            $boundary->execute($rollback, function (): never {
                $this->pdo->exec(
                    "INSERT INTO message_bus_test_effects (effect_key) VALUES ('rollback-key')",
                );

                throw new \RuntimeException('expected rollback');
            });
            self::fail('A failing protected effect was committed.');
        } catch (\RuntimeException) {
            self::addToAssertionCount(1);
        }
        $rolledBackEffects = $this->pdo->query(
            "SELECT count(*) FROM message_bus_test_effects WHERE effect_key = 'rollback-key'",
        );
        self::assertInstanceOf(\PDOStatement::class, $rolledBackEffects);
        self::assertSame('0', (string) $rolledBackEffects->fetchColumn());
        self::assertSame(
            IdempotencyOutcome::Executed,
            $boundary->execute($rollback, function (): void {
                $this->pdo->exec(
                    "INSERT INTO message_bus_test_effects (effect_key) VALUES ('rollback-key')",
                );
            })->outcome,
        );

        $maintenance = new PostgresIdempotencyMaintenance($this->pdo);
        $cutoff = new \DateTimeImmutable('2100-01-01T00:00:00+00:00');
        self::assertSame(2, $maintenance->pruneExpired($cutoff, 10, false)->examined);
        self::assertSame(2, $maintenance->pruneExpired($cutoff, 10, true)->changed);
    }

    public function testRecoveryReportsBoundedSaturationAndPersistedLostAttemptPolicy(): void
    {
        (new PostgresSchemaManager($this->pdo))->migrate();
        $backend = new PostgresDeliveryBackend($this->pdo, new SequenceIdentities());
        $retryLost = new DeliveryPolicy(
            TestDeliveryPolicy::Idempotent,
            maxAttempts: 2,
            leaseSeconds: 1,
            idempotent: true,
            replayWindowSeconds: 3_600,
            retryLostAttempts: true,
        );
        $outcomeUnknown = new DeliveryPolicy(TestDeliveryPolicy::Default, leaseSeconds: 1);
        $first = $this->draft(
            new DeliveryId('delivery:recovery-report-0001'),
            new MessageId('message:recovery-report-0001'),
            '{"value":1}',
            policy: $retryLost,
        );
        $second = $this->draft(
            new DeliveryId('delivery:recovery-report-0002'),
            new MessageId('message:recovery-report-0002'),
            '{"value":2}',
            policy: $outcomeUnknown,
        );
        $backend->accept($first);
        $backend->accept($second);
        self::assertNotNull($backend->claim('default', 'worker:recovery-report-1'));
        self::assertNotNull($backend->claim('default', 'worker:recovery-report-2'));
        $this->pdo->exec(<<<'SQL'
            UPDATE message_bus__delivery_attempts
            SET lease_expires_at = clock_timestamp() - interval '1 second'
            SQL);

        $firstReport = $backend->recoverExpired(1);
        self::assertSame(1, $firstReport->examined);
        self::assertSame(1, $firstReport->changed);
        self::assertTrue($firstReport->hasMore);
        $firstStatus = $backend->status($first->deliveryId);
        $secondStatus = $backend->status($second->deliveryId);
        self::assertNotNull($firstStatus);
        self::assertNotNull($secondStatus);
        self::assertSame(DeliveryState::RetryWait, $firstStatus->state);
        self::assertSame(DeliveryState::Running, $secondStatus->state);

        $secondReport = $backend->recoverExpired(1);
        self::assertSame(1, $secondReport->examined);
        self::assertSame(1, $secondReport->changed);
        self::assertTrue(
            $secondReport->hasMore,
            'A saturated batch is only a continuation hint, even when no row remains.',
        );
        $secondStatus = $backend->status($second->deliveryId);
        self::assertNotNull($secondStatus);
        self::assertSame(DeliveryState::OutcomeUnknown, $secondStatus->state);

        $completed = $backend->recoverExpired(1);
        self::assertSame(0, $completed->examined);
        self::assertSame(0, $completed->changed);
        self::assertFalse($completed->hasMore);
    }

    public function testWorkerControlIsRevisionedObservableAndPrunable(): void
    {
        (new PostgresSchemaManager($this->pdo))->migrate();
        $control = new PostgresWorkerControl($this->pdo);
        $scope = WorkerControlScope::global();
        self::assertSame(0, $control->state($scope)->revision);

        $paused = $control->pause($scope, 'tester', 'maintenance', 'worker-pause-0001', 0);
        self::assertSame(WorkerControlOutcome::Applied, $paused->outcome);
        self::assertSame(1, $paused->state->revision);
        $duplicate = $control->pause($scope, 'tester', 'maintenance', 'worker-pause-0001', 0);
        self::assertTrue($duplicate->duplicate);
        self::assertSame($paused->operationId, $duplicate->operationId);
        $failure = $this->failure(static fn(): WorkerControlReceipt => $control->resume(
            $scope,
            'tester',
            'conflicting operation',
            'worker-pause-0001',
            1,
        ));
        self::assertInstanceOf(\LogicException::class, $failure);
        self::assertSame(
            'Worker control idempotency key "worker-pause-0001" conflicts with another intent: '
            . 'requested scope=global, desired_state=running; retained scope=global, desired_state=paused.',
            $failure->getMessage(),
        );
        self::assertSame(
            WorkerControlOutcome::RevisionConflict,
            $control->pause($scope, 'tester', 'stale request', 'worker-conflict-0001', 0)->outcome,
        );

        $startedAt = new \DateTimeImmutable('-1 hour');
        $control->report(new WorkerStatus(
            'worker:postgres-0001',
            'default',
            1_234,
            'paused',
            0,
            $startedAt,
            new \DateTimeImmutable(),
            appliedGlobalRevision: 1,
        ));
        $statuses = $control->statuses(new WorkerStatusFilter(profile: 'default'));
        self::assertCount(1, $statuses);
        self::assertSame(WorkerDesiredState::Paused, $statuses[0]->effectiveDesiredState);
        self::assertTrue($statuses[0]->drained);
        self::assertSame('idle', $statuses[0]->activity());

        $resumed = $control->resume($scope, 'tester', 'maintenance complete', 'worker-resume-0001', 1);
        self::assertSame(WorkerControlOutcome::Applied, $resumed->outcome);
        self::assertSame(2, $resumed->state->revision);
        $control->report(new WorkerStatus(
            'worker:postgres-0001',
            'default',
            1_234,
            'stopped',
            0,
            $startedAt,
            new \DateTimeImmutable(),
            appliedGlobalRevision: 2,
            stoppedAt: new \DateTimeImmutable(),
        ));
        self::assertFalse($control->statuses(new WorkerStatusFilter(instance: 'worker:postgres-0001'))[0]->drained);

        $cutoff = new \DateTimeImmutable('2100-01-01T00:00:00+00:00');
        $plan = $control->prune($cutoff, 10, false);
        self::assertSame(1, $plan->statuses);
        self::assertSame(3, $plan->operations);
        self::assertFalse($plan->executed);
        $pruned = $control->prune($cutoff, 10, true);
        self::assertSame(1, $pruned->statuses);
        self::assertSame(3, $pruned->operations);
        self::assertTrue($pruned->executed);
        self::assertSame([], $control->statuses());
    }

    public function testPostgresFailuresNameMessageDeliveryStateAndTransactionBoundary(): void
    {
        (new PostgresSchemaManager($this->pdo))->migrate();
        $backend = new PostgresDeliveryBackend($this->pdo, new SequenceIdentities());
        $deliveryId = new DeliveryId('delivery:error-contract-0001');
        $messageId = new MessageId('message:error-contract-0001');
        $first = $this->draft($deliveryId, $messageId, '{"value":1}');
        $backend->accept($first);

        $collisionId = new DeliveryId('delivery:error-contract-0002');
        $failure = $this->failure(fn(): DeliveryAcceptance => $backend->accept($this->draft(
            $collisionId,
            $messageId,
            '{"value":2}',
        )));
        self::assertInstanceOf(\LogicException::class, $failure);
        self::assertSame(
            'MessageId message:error-contract-0001 already exists with different canonical content.',
            $failure->getMessage(),
        );
        self::assertSame(DeliveryState::Accepted, $backend->status($deliveryId)?->state);
        self::assertNull($backend->status($collisionId));

        $actor = new ControlActor('tester', 'verify PostgreSQL replay diagnostics');
        $missing = new DeliveryId('delivery:error-contract-missing');
        $failure = $this->failure(static fn(): ReplayReceipt => $backend->replay(
            $missing,
            new DeliveryPolicy(TestDeliveryPolicy::Replay),
            $actor,
        ));
        self::assertInstanceOf(\LogicException::class, $failure);
        self::assertSame(
            'Delivery delivery:error-contract-missing cannot be replayed: it is not retained.',
            $failure->getMessage(),
        );

        $failure = $this->failure(static fn(): ReplayReceipt => $backend->replay(
            $deliveryId,
            new DeliveryPolicy(TestDeliveryPolicy::Replay),
            $actor,
        ));
        self::assertInstanceOf(\LogicException::class, $failure);
        self::assertSame(
            'Delivery delivery:error-contract-0001 cannot be replayed from state accepted; '
            . 'expected an unsuccessful terminal state.',
            $failure->getMessage(),
        );

        $statement = $this->pdo->prepare(<<<'SQL'
            UPDATE message_bus__deliveries
            SET state = :state, finished_at = clock_timestamp()
            WHERE delivery_id = :delivery_id
            SQL);
        $statement->execute(['state' => 'succeeded', 'delivery_id' => $deliveryId->value]);
        $failure = $this->failure(static fn(): ReplayReceipt => $backend->replay(
            $deliveryId,
            new DeliveryPolicy(TestDeliveryPolicy::Replay),
            $actor,
        ));
        self::assertInstanceOf(\LogicException::class, $failure);
        self::assertSame(
            'Delivery delivery:error-contract-0001 cannot be replayed from state succeeded; '
            . 'expected an unsuccessful terminal state.',
            $failure->getMessage(),
        );

        $statement->execute(['state' => 'outcome_unknown', 'delivery_id' => $deliveryId->value]);
        $failure = $this->failure(static fn(): ReplayReceipt => $backend->replay(
            $deliveryId,
            new DeliveryPolicy(TestDeliveryPolicy::NonIdempotentReplay),
            $actor,
        ));
        self::assertInstanceOf(\LogicException::class, $failure);
        self::assertSame(
            'Delivery delivery:error-contract-0001 cannot be replayed after outcome_unknown '
            . 'without an idempotent replay policy.',
            $failure->getMessage(),
        );
        $failure = $this->failure(static fn(): ReplayReceipt => $backend->replay(
            $deliveryId,
            new DeliveryPolicy(TestDeliveryPolicy::SafeReplay, idempotent: true),
            $actor,
        ));
        self::assertInstanceOf(\LogicException::class, $failure);
        self::assertSame(
            'Delivery delivery:error-contract-0001 cannot be replayed: '
            . 'its persisted replay safety window has expired or is disabled.',
            $failure->getMessage(),
        );

        $invalidLimits = [
            [static fn(): MaintenanceReport => $backend->recoverExpired(0), 'Recovery limit must be positive.'],
            [static fn(): MaintenanceReport => $backend->prune(new \DateTimeImmutable(), 0, false), 'Prune limit must be positive.'],
            [
                fn(): MaintenanceReport => (new PostgresIdempotencyMaintenance($this->pdo))->pruneExpired(new \DateTimeImmutable(), 0, false),
                'Idempotency prune limit must be positive.',
            ],
            [
                fn(): WorkerPruneReport => (new PostgresWorkerControl($this->pdo))->prune(new \DateTimeImmutable(), 0, false),
                'Worker status prune limit must be positive.',
            ],
        ];
        foreach ($invalidLimits as [$operation, $message]) {
            $failure = $this->failure($operation);
            self::assertInstanceOf(\InvalidArgumentException::class, $failure);
            self::assertSame($message, $failure->getMessage());
        }

        $this->pdo->beginTransaction();

        try {
            $transactionFailures = [
                [
                    static fn(): MaintenanceReport => $backend->recoverExpired(1),
                    'Runtime PostgreSQL operations require a connection without an open host transaction.',
                ],
                [
                    fn(): IdempotencyResult => (new PostgresAtomicIdempotencyBoundary($this->pdo))->execute(
                        $this->idempotencyAttempt($deliveryId, 'transaction-key', 'transaction-intent'),
                        static function (): void {},
                    ),
                    'Atomic idempotency boundary must own its outer transaction.',
                ],
                [
                    fn(): MaintenanceReport => (new PostgresIdempotencyMaintenance($this->pdo))->pruneExpired(new \DateTimeImmutable(), 1, false),
                    'Idempotency maintenance requires a connection without an open transaction.',
                ],
                [
                    fn(): WorkerControlReceipt => (new PostgresWorkerControl($this->pdo))->pause(
                        WorkerControlScope::global(),
                        'tester',
                        'transaction boundary',
                        'worker-transaction-0001',
                    ),
                    'Worker control mutation requires a connection without an open transaction.',
                ],
                [
                    fn(): WorkerPruneReport => (new PostgresWorkerControl($this->pdo))->prune(new \DateTimeImmutable(), 1, false),
                    'Worker prune requires a connection without an open transaction.',
                ],
            ];
            foreach ($transactionFailures as [$operation, $message]) {
                $failure = $this->failure($operation);
                self::assertInstanceOf(\LogicException::class, $failure);
                self::assertSame($message, $failure->getMessage());
                self::assertTrue($this->pdo->inTransaction());
            }
        } finally {
            $this->pdo->rollBack();
        }
    }

    public function testSchemaValidationNamesExactChangedMigrationAndCatalogArea(): void
    {
        $schema = new PostgresSchemaManager($this->pdo);
        $schema->migrate();
        $query = $this->pdo->query(<<<'SQL'
            SELECT component, migration_id, artifact_checksum
            FROM message_bus__schema_migrations
            ORDER BY applied_at, component, migration_id
            LIMIT 1
            SQL);
        self::assertInstanceOf(\PDOStatement::class, $query);
        $row = $query->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        self::assertIsString($row['component']);
        self::assertIsString($row['migration_id']);
        self::assertIsString($row['artifact_checksum']);
        $key = $row['component'] . ':' . $row['migration_id'];
        $expectedChecksum = $row['artifact_checksum'];
        $update = $this->pdo->prepare(<<<'SQL'
            UPDATE message_bus__schema_migrations
            SET artifact_checksum = :checksum
            WHERE component = :component AND migration_id = :migration_id
            SQL);
        $update->execute([
            'checksum' => 'tampered',
            'component' => $row['component'],
            'migration_id' => $row['migration_id'],
        ]);
        $failure = $this->failure(static fn() => $schema->validate());
        self::assertInstanceOf(\RuntimeException::class, $failure);
        self::assertSame(
            'MessageBus migration "' . $key . '" checksum mismatch: expected '
            . $expectedChecksum . '; got tampered.',
            $failure->getMessage(),
        );
        $update->execute([
            'checksum' => $expectedChecksum,
            'component' => $row['component'],
            'migration_id' => $row['migration_id'],
        ]);
        $schema->validate();

        $this->pdo->exec('DROP INDEX message_bus__deliveries_claim_idx');
        $failure = $this->failure(static fn() => $schema->validateCatalog());
        self::assertInstanceOf(\RuntimeException::class, $failure);
        self::assertSame(
            'MessageBus PostgreSQL catalog section "indexes" does not match the packaged contract. Missing: none. '
            . 'Unexpected: none. Changed: message_bus__deliveries.',
            $failure->getMessage(),
        );
    }

    public function testSchemaMigrationsRecordTheCanonicalLibraryVersion(): void
    {
        (new PostgresSchemaManager($this->pdo))->migrate();
        $query = $this->pdo->query(
            'SELECT DISTINCT library_version FROM message_bus__schema_migrations ORDER BY library_version',
        );
        self::assertInstanceOf(\PDOStatement::class, $query);

        self::assertSame([LibraryVersion::CURRENT], $query->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testDoctorReportsTheValidatedPostgresSchemaState(): void
    {
        $schema = new PostgresSchemaManager($this->pdo);
        $schema->migrate();
        $path = sys_get_temp_dir() . '/message-bus-doctor-integration-' . bin2hex(random_bytes(8)) . '.json';

        try {
            $registry = new CompiledRegistry([], str_repeat('a', 64));
            (new RegistryArtifactStore())->write(
                RegistryArtifact::fromRegistry($registry, 'integration-build'),
                $path,
            );
            $tester = new CommandTester(Console::doctor(
                $path,
                new DeliveryPolicies([]),
                new WorkerProfiles([]),
                schema: $schema,
            )->find('doctor'));

            self::assertSame(0, $tester->execute(['--format' => 'json']));
            $payload = json_decode(trim($tester->getDisplay()), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($payload);
            $schemaState = $payload['schema_state'] ?? null;
            self::assertIsArray($schemaState);
            self::assertSame('pass', $schemaState['status'] ?? null);
            self::assertSame(
                $schema->installationFingerprint(),
                $schemaState['installation_fingerprint'] ?? null,
            );

            $this->pdo->exec('DROP INDEX message_bus__deliveries_claim_idx');
            $failedTester = new CommandTester(Console::doctor(
                $path,
                new DeliveryPolicies([]),
                new WorkerProfiles([]),
                schema: $schema,
            )->find('doctor'));
            self::assertSame(2, $failedTester->execute(['--format' => 'json']));
            $failedPayload = json_decode(trim($failedTester->getDisplay()), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($failedPayload);
            $failedSchemaState = $failedPayload['schema_state'] ?? null;
            self::assertIsArray($failedSchemaState);
            $schemaError = $failedSchemaState['error'] ?? null;
            self::assertIsArray($schemaError);
            self::assertSame('fail', $failedSchemaState['status'] ?? null);
            self::assertSame('MBCLI004', $schemaError['code'] ?? null);
            self::assertSame('doctor.schema', $schemaError['stage'] ?? null);
        } finally {
            @unlink($path);
        }
    }

    public function testV6ImporterWrapsMalformedRowWithoutLosingItsIdentityOrCause(): void
    {
        (new PostgresSchemaManager($this->pdo))->migrate();
        $this->pdo->exec(<<<'SQL'
            CREATE TABLE message_bus__queue_jobs (
                id bigint PRIMARY KEY,
                status text NOT NULL,
                updated_at timestamptz NOT NULL,
                serialized_envelope text NOT NULL
            )
            SQL);
        $insert = $this->pdo->prepare(<<<'SQL'
            INSERT INTO message_bus__queue_jobs (id, status, updated_at, serialized_envelope)
            VALUES (:id, :status, clock_timestamp(), :serialized_envelope)
            SQL);
        $insert->execute([
            'id' => 42,
            'status' => 'pending',
            'serialized_envelope' => '[]',
        ]);
        $backend = new PostgresDeliveryBackend($this->pdo);
        $importer = new V6QueueImporter(
            $this->pdo,
            $backend,
            new CompiledRegistry([], 'fingerprint'),
            new MessageCodecs([], []),
            new DeliveryPolicies([new DeliveryPolicy(TestDeliveryPolicy::Default)]),
            new RandomIdentityGenerator(),
            new V6ImportConfiguration([], []),
        );
        $failure = $this->failure(static fn(): V6ImportReport => $importer->import(
            new \DateTimeImmutable('2000-01-01T00:00:00+00:00'),
            10,
            false,
        ));
        self::assertInstanceOf(V6ImportFailed::class, $failure);
        self::assertSame('42', $failure->legacyQueueJobId);
        self::assertSame(
            'V6 queue row "42" cannot be imported; '
            . 'inspect getPrevious() for the protected original cause.',
            $failure->getMessage(),
        );
        self::assertStringNotContainsString('serialized_envelope', $failure->getMessage());
        self::assertInstanceOf(\UnexpectedValueException::class, $failure->getPrevious());
        self::assertSame(
            'Legacy serialized_envelope must be a JSON object.',
            $failure->getPrevious()->getMessage(),
        );
        $mappingCount = $this->pdo->query('SELECT count(*) FROM message_bus__legacy_delivery_map');
        self::assertInstanceOf(\PDOStatement::class, $mappingCount);
        self::assertSame(
            '0',
            (string) $mappingCount->fetchColumn(),
        );

        $this->pdo->exec('TRUNCATE message_bus__queue_jobs');
        $insert->execute([
            'id' => 43,
            'status' => 'running',
            'serialized_envelope' => '{}',
        ]);
        $failure = $this->failure(static fn(): V6ImportReport => $importer->import(
            new \DateTimeImmutable('2000-01-01T00:00:00+00:00'),
            10,
            false,
        ));
        self::assertInstanceOf(\LogicException::class, $failure);
        self::assertSame(
            'V6 import is blocked while running legacy jobs exist.',
            $failure->getMessage(),
        );
        $failure = $this->failure(static fn(): V6ImportReport => $importer->import(
            new \DateTimeImmutable('2000-01-01T00:00:00+00:00'),
            10,
            true,
        ));
        self::assertInstanceOf(\LogicException::class, $failure);
        self::assertSame(
            'V6 import is blocked while running legacy jobs exist.',
            $failure->getMessage(),
        );
    }

    public function testV6ImporterUsesTheSameCursorAcrossDryRunPages(): void
    {
        $importer = $this->v6Importer([1, 2, 3]);
        $cutoff = new \DateTimeImmutable('2000-01-01T00:00:00+00:00');

        $first = $importer->import($cutoff, 2);
        self::assertSame(2, $first->examined);
        self::assertSame(2, $first->imported);
        self::assertSame(0, $first->alreadyImported);
        self::assertTrue($first->hasMore);
        self::assertTrue($first->dryRun);
        self::assertSame('2', $first->nextCursor);

        $second = $importer->import($cutoff, 2, afterLegacyQueueJobId: $first->nextCursor);
        self::assertSame(1, $second->examined);
        self::assertSame(1, $second->imported);
        self::assertSame(0, $second->alreadyImported);
        self::assertFalse($second->hasMore);
        self::assertTrue($second->dryRun);
        self::assertSame('3', $second->nextCursor);

        $mappingCount = $this->pdo->query('SELECT count(*) FROM message_bus__legacy_delivery_map');
        self::assertInstanceOf(\PDOStatement::class, $mappingCount);
        self::assertSame('0', (string) $mappingCount->fetchColumn());
    }

    public function testV6ImporterEmptyInitialScanKeepsTheNullCursor(): void
    {
        $report = $this->v6Importer([])->import(
            new \DateTimeImmutable('2000-01-01T00:00:00+00:00'),
            2,
        );

        self::assertSame(0, $report->examined);
        self::assertSame(0, $report->imported);
        self::assertSame(0, $report->alreadyImported);
        self::assertNull($report->nextCursor);
        self::assertFalse($report->hasMore);
    }

    public function testV6ImporterExecuteTraversesEveryPageAndTerminates(): void
    {
        $importer = $this->v6Importer([1, 2, 3]);
        $cutoff = new \DateTimeImmutable('2000-01-01T00:00:00+00:00');

        $first = $importer->import($cutoff, 2, true);
        self::assertSame(2, $first->examined);
        self::assertSame(2, $first->imported);
        self::assertSame(0, $first->alreadyImported);
        self::assertSame('2', $first->nextCursor);
        self::assertTrue($first->hasMore);

        $second = $importer->import($cutoff, 2, true, $first->nextCursor);
        self::assertSame(1, $second->examined);
        self::assertSame(1, $second->imported);
        self::assertSame(0, $second->alreadyImported);
        self::assertSame('3', $second->nextCursor);
        self::assertFalse($second->hasMore);

        $completed = $importer->import($cutoff, 2, true, $second->nextCursor);
        self::assertSame(0, $completed->examined);
        self::assertSame(0, $completed->imported);
        self::assertSame(0, $completed->alreadyImported);
        self::assertSame('3', $completed->nextCursor);
        self::assertFalse($completed->hasMore);

        $mappingCount = $this->pdo->query('SELECT count(*) FROM message_bus__legacy_delivery_map');
        $deliveryCount = $this->pdo->query('SELECT count(*) FROM message_bus__deliveries');
        self::assertInstanceOf(\PDOStatement::class, $mappingCount);
        self::assertInstanceOf(\PDOStatement::class, $deliveryCount);
        self::assertSame('3', (string) $mappingCount->fetchColumn());
        self::assertSame('3', (string) $deliveryCount->fetchColumn());
    }

    public function testV6ImporterMappedPrefixCannotStarveTheTailOrCreateDuplicates(): void
    {
        $importer = $this->v6Importer([1, 2, 3]);
        $cutoff = new \DateTimeImmutable('2000-01-01T00:00:00+00:00');

        $initial = $importer->import($cutoff, 2, true);
        self::assertSame(2, $initial->imported);
        self::assertSame('2', $initial->nextCursor);
        self::assertTrue($initial->hasMore);

        $mappedPrefix = $importer->import($cutoff, 2, true);
        self::assertSame(2, $mappedPrefix->examined);
        self::assertSame(0, $mappedPrefix->imported);
        self::assertSame(2, $mappedPrefix->alreadyImported);
        self::assertSame('2', $mappedPrefix->nextCursor);
        self::assertTrue($mappedPrefix->hasMore);

        $tail = $importer->import(
            $cutoff,
            2,
            true,
            $mappedPrefix->nextCursor,
        );
        self::assertSame(1, $tail->examined);
        self::assertSame(1, $tail->imported);
        self::assertSame(0, $tail->alreadyImported);
        self::assertSame('3', $tail->nextCursor);
        self::assertFalse($tail->hasMore);

        $restartedTail = $importer->import($cutoff, 2, true, $mappedPrefix->nextCursor);
        self::assertSame(1, $restartedTail->examined);
        self::assertSame(0, $restartedTail->imported);
        self::assertSame(1, $restartedTail->alreadyImported);
        self::assertFalse($restartedTail->hasMore);

        $completedRestart = $importer->import($cutoff, 2, true, $restartedTail->nextCursor);
        self::assertSame(0, $completedRestart->examined);
        self::assertSame(0, $completedRestart->imported);
        self::assertSame(0, $completedRestart->alreadyImported);
        self::assertSame('3', $completedRestart->nextCursor);
        self::assertFalse($completedRestart->hasMore);

        $mappingCount = $this->pdo->query('SELECT count(*) FROM message_bus__legacy_delivery_map');
        $deliveryCount = $this->pdo->query('SELECT count(*) FROM message_bus__deliveries');
        self::assertInstanceOf(\PDOStatement::class, $mappingCount);
        self::assertInstanceOf(\PDOStatement::class, $deliveryCount);
        self::assertSame('3', (string) $mappingCount->fetchColumn());
        self::assertSame('3', (string) $deliveryCount->fetchColumn());
    }

    public function testV6ImporterCursorPreservesPostgresBigintBoundaries(): void
    {
        $expected = [
            '-9223372036854775808',
            '-9223372036854775807',
            '9223372036854775806',
            '9223372036854775807',
        ];
        $importer = $this->v6Importer($expected);
        $cutoff = new \DateTimeImmutable('2000-01-01T00:00:00+00:00');
        $cursor = null;

        foreach ($expected as $index => $id) {
            $report = $importer->import($cutoff, 1, afterLegacyQueueJobId: $cursor);
            self::assertSame(1, $report->examined);
            self::assertSame($id, $report->nextCursor);
            self::assertSame($index < \count($expected) - 1, $report->hasMore);
            $cursor = $report->nextCursor;
        }

        self::assertSame('9223372036854775807', $cursor);
    }

    /** @param list<int|string> $legacyIds */
    private function v6Importer(array $legacyIds): V6QueueImporter
    {
        (new PostgresSchemaManager($this->pdo))->migrate();
        $this->pdo->exec(<<<'SQL'
            CREATE TABLE message_bus__queue_jobs (
                id bigint PRIMARY KEY,
                status text NOT NULL,
                message_id text NOT NULL,
                correlation_id text NOT NULL,
                binding_id text NOT NULL,
                serialized_envelope text NOT NULL,
                attempts integer NOT NULL,
                available_at timestamptz NOT NULL,
                cancellation_requested boolean NOT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                finished_at timestamptz NULL,
                last_error text NULL
            )
            SQL);
        $insert = $this->pdo->prepare(<<<'SQL'
            INSERT INTO message_bus__queue_jobs
                (id, status, message_id, correlation_id, binding_id,
                 serialized_envelope, attempts, available_at,
                 cancellation_requested, created_at, updated_at, finished_at, last_error)
            VALUES
                (:id, 'pending', :message_id, :correlation_id, 'legacy.handler',
                 :serialized_envelope, 0, :created_at, false,
                 :created_at, :created_at, NULL, NULL)
            SQL);
        foreach ($legacyIds as $legacyId) {
            $id = (string) $legacyId;
            $createdAt = '2026-11-29T12:00:00+00:00';
            $insert->execute([
                'id' => $id,
                'message_id' => 'legacy-message-' . $id,
                'correlation_id' => 'legacy-correlation-' . $id,
                'created_at' => $createdAt,
                'serialized_envelope' => json_encode([
                    'message' => [
                        'name' => 'legacy.import.command',
                        'contentType' => 'application/json',
                        'payload' => json_encode(['value' => 'legacy-' . $id], JSON_THROW_ON_ERROR),
                        'payloadEncoding' => 'plain',
                    ],
                    'createdAt' => $createdAt,
                ], JSON_THROW_ON_ERROR),
            ]);
        }

        $codec = new JsonMessageCodec(V6ImportedCommand::class);
        $binding = new HandlerBinding(
            'current.import.target',
            V6ImportedCommand::class,
            MessageRole::Command,
            V6ImportedCommandHandler::class,
            '__invoke',
            null,
            null,
        );

        return new V6QueueImporter(
            $this->pdo,
            new PostgresDeliveryBackend($this->pdo, new SequenceIdentities()),
            new CompiledRegistry([V6ImportedCommand::class => [$binding]], 'v6-import-fingerprint'),
            new MessageCodecs(
                [V6ImportedCommand::class => $codec],
                ['current.import.command' => [1 => $codec]],
            ),
            new DeliveryPolicies([new DeliveryPolicy(TestDeliveryPolicy::Default)]),
            new SequenceIdentities(),
            new V6ImportConfiguration(
                ['legacy.import.command' => new V6MessageMigration(
                    static function (string $payload, string $contentType): Message {
                        if ($contentType !== 'application/json') {
                            throw new \UnexpectedValueException('Unexpected legacy content type.');
                        }
                        $decoded = json_decode($payload, true, 32, JSON_THROW_ON_ERROR);
                        if (!\is_array($decoded) || !\is_string($decoded['value'] ?? null)) {
                            throw new \UnexpectedValueException('Invalid legacy import payload.');
                        }

                        return new V6ImportedCommand($decoded['value']);
                    },
                )],
                ['legacy.handler' => new V6TargetMigration(
                    'current.import.target',
                    TestWorkerProfile::Default,
                    TestDeliveryPolicy::Default,
                )],
            ),
        );
    }

    private function acceptDelivery(DeliveryId $deliveryId): void
    {
        (new PostgresDeliveryBackend($this->pdo, new SequenceIdentities()))->accept(new DeliveryDraft(
            $deliveryId,
            new MessageMetadata(
                new MessageId('message:' . substr(hash('sha256', $deliveryId->value), 0, 24)),
                new CorrelationId('correlation:' . substr(hash('sha256', $deliveryId->value), 0, 24)),
                null,
                new \DateTimeImmutable(),
            ),
            new EncodedPayload('test.command', 1, 'json', '{}'),
            'test.command',
            'TestHandler',
            '__invoke',
            'default',
            new DeliveryPolicy(TestDeliveryPolicy::Integration),
        ));
    }

    private function draft(
        DeliveryId $deliveryId,
        MessageId $messageId,
        string $payload,
        ?DeliveryPolicy $policy = null,
    ): DeliveryDraft {
        return new DeliveryDraft(
            $deliveryId,
            new MessageMetadata(
                $messageId,
                new CorrelationId('correlation:' . substr(hash('sha256', $deliveryId->value), 0, 24)),
                null,
                new \DateTimeImmutable('2026-11-28T10:00:00+00:00'),
            ),
            new EncodedPayload('test.command', 1, 'json', $payload),
            'test.command',
            'TestHandler',
            '__invoke',
            'default',
            $policy ?? new DeliveryPolicy(TestDeliveryPolicy::Integration),
        );
    }

    private function idempotencyAttempt(
        DeliveryId $deliveryId,
        string $key,
        string $intent,
    ): IdempotencyAttempt {
        return new IdempotencyAttempt(
            new IdempotencyIdentity(
                'test.command',
                new IdempotencyKey($key),
                new IntentFingerprint('sha256', 1, hash('sha256', $intent)),
            ),
            $deliveryId,
            new \DateTimeImmutable('2099-01-01T00:00:00+00:00'),
        );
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

#[MessageName('current.import.command')]
#[Payload]
final readonly class V6ImportedCommand implements Command
{
    public function __construct(public string $value) {}
}

final class V6ImportedCommandHandler
{
    public function __invoke(V6ImportedCommand $command): void {}
}

/** @implements HandlerMiddleware<mixed> */
final readonly class PostgresPolicyMiddleware implements HandlerMiddleware
{
    public function process(object $message, MessageContext $context, NextHandler $next): mixed
    {
        return $next->handle();
    }
}
