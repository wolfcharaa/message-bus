<?php

declare(strict_types=1);

namespace Wolfcharaa\MessageBus\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Wolfcharaa\MessageBus\Adapter\InMemoryDeliveryBackend;
use Wolfcharaa\MessageBus\Adapter\Symfony\Console;
use Wolfcharaa\MessageBus\Attribute\Delivery;
use Wolfcharaa\MessageBus\Attribute\Handler;
use Wolfcharaa\MessageBus\Attribute\MessageName;
use Wolfcharaa\MessageBus\Attribute\Payload;
use Wolfcharaa\MessageBus\Contract\Command;
use Wolfcharaa\MessageBus\Contract\Query;
use Wolfcharaa\MessageBus\Delivery\DeliveryMaintenance;
use Wolfcharaa\MessageBus\Delivery\DeliveryOperations;
use Wolfcharaa\MessageBus\Delivery\DeliveryPolicies;
use Wolfcharaa\MessageBus\Delivery\DeliveryPolicy;
use Wolfcharaa\MessageBus\Delivery\DeliveryState;
use Wolfcharaa\MessageBus\Delivery\DeliveryStatus;
use Wolfcharaa\MessageBus\Delivery\DurableDeliveryBackend;
use Wolfcharaa\MessageBus\Idempotency\AtomicIdempotencyBoundary;
use Wolfcharaa\MessageBus\Idempotency\IdempotencyIdentityResolver;
use Wolfcharaa\MessageBus\Idempotency\IdempotencyIdentityResolvers;
use Wolfcharaa\MessageBus\Idempotency\IdempotencyRuntime;
use Wolfcharaa\MessageBus\Idempotency\TargetIdempotencyResolver;
use Wolfcharaa\MessageBus\Identity\AttemptId;
use Wolfcharaa\MessageBus\Identity\DeliveryId;
use Wolfcharaa\MessageBus\Identity\MessageId;
use Wolfcharaa\MessageBus\Observability\FailureDiagnostic;
use Wolfcharaa\MessageBus\Observability\FailureStage;
use Wolfcharaa\MessageBus\Registry\ExplicitClassSource;
use Wolfcharaa\MessageBus\Registry\RegistryArtifact;
use Wolfcharaa\MessageBus\Registry\RegistryArtifactStore;
use Wolfcharaa\MessageBus\Registry\RegistryClassSource;
use Wolfcharaa\MessageBus\Registry\RegistryCompiler;
use Wolfcharaa\MessageBus\Worker\WorkerControlOperations;
use Wolfcharaa\MessageBus\Worker\WorkerProfile;
use Wolfcharaa\MessageBus\Worker\WorkerProfiles;
use Wolfcharaa\MessageBus\Worker\WorkerStatus;

final class ConsoleTest extends TestCase
{
    public function testStandaloneConsoleReportsTheCanonicalLibraryVersion(): void
    {
        self::assertSame(
            '7.1.0-alpha.1',
            Console::registry(
                new RegistryCompiler(),
                new ExplicitClassSource([]),
                sys_get_temp_dir() . '/message-bus-unused-registry.json',
            )->getVersion(),
        );
    }

    public function testEveryPublishedCliErrorCodeHasADetailedFunctionalScenario(): void
    {
        $catalog = json_decode(
            (string) file_get_contents(__DIR__ . '/../resources/compatibility/cli.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        self::assertIsArray($catalog);
        self::assertIsArray($catalog['error'] ?? null);

        self::assertSame(
            ['MBCLI001', 'MBCLI002', 'MBCLI003', 'MBCLI004'],
            $catalog['error']['codes'] ?? null,
        );
    }

    public function testRegistryCheckReturnsVersionedJsonDiagnostics(): void
    {
        $application = Console::registry(
            new RegistryCompiler(),
            new ExplicitClassSource([ConsoleOrphanQuery::class]),
            sys_get_temp_dir() . '/message-bus-unused-registry.json',
        );
        $tester = new CommandTester($application->find('registry:check'));

        $code = $tester->execute(['--format' => 'json']);
        $payload = json_decode(trim($tester->getDisplay()), true, 512, JSON_THROW_ON_ERROR);
        if (!\is_array($payload) || array_is_list($payload)) {
            self::fail('Command JSON output must be an object.');
        }
        $diagnostics = $payload['diagnostics'] ?? null;
        if (!\is_array($diagnostics) || !isset($diagnostics[0]) || !\is_array($diagnostics[0])) {
            self::fail('Command JSON output must contain diagnostics.');
        }
        $firstDiagnostic = $diagnostics[0];

        self::assertSame(2, $code);
        self::assertSame(2, $payload['schema']);
        self::assertSame('registry:check', $payload['command']);
        self::assertFalse($payload['valid']);
        self::assertSame('MBR014', $firstDiagnostic['code'] ?? null);
        self::assertSame('MBR014', $firstDiagnostic['rule'] ?? null);
        self::assertSame('symbol', $firstDiagnostic['subject_kind'] ?? null);
        self::assertSame(ConsoleOrphanQuery::class, $firstDiagnostic['symbol'] ?? null);
        self::assertSame('0 compiled handler(s)', $firstDiagnostic['actual'] ?? null);
        $message = $firstDiagnostic['message'] ?? null;
        self::assertIsString($message);
        self::assertStringContainsString('[MBR014]', $message);
        self::assertStringContainsString(ConsoleOrphanQuery::class, $message);
        self::assertIsString($firstDiagnostic['summary'] ?? null);
        self::assertIsString($firstDiagnostic['remediation'] ?? null);
        self::assertSame('application_developer', $firstDiagnostic['owner'] ?? null);
        self::assertIsString($firstDiagnostic['cause'] ?? null);
        self::assertIsString($firstDiagnostic['verification'] ?? null);
        self::assertIsString($firstDiagnostic['retry_guidance'] ?? null);
    }

    public function testRegistryCheckTextExplainsDuplicateNameOnceAndShowsTheFix(): void
    {
        $application = Console::registry(
            new RegistryCompiler(),
            new ExplicitClassSource([
                FirstDuplicateNameDetailedEvent::class,
                SecondDuplicateNameDetailedEvent::class,
            ]),
            sys_get_temp_dir() . '/message-bus-unused-registry.json',
        );
        $tester = new CommandTester($application->find('registry:check'));

        self::assertSame(2, $tester->execute([]));
        $display = $tester->getDisplay();

        self::assertSame(1, substr_count($display, '[MBR016]'));
        self::assertStringContainsString('subject: message_name "duplicate.message.name"', $display);
        self::assertStringContainsString(FirstDuplicateNameDetailedEvent::class, $display);
        self::assertStringContainsString(SecondDuplicateNameDetailedEvent::class, $display);
        self::assertStringContainsString('fix: Keep the existing durable owner', $display);
    }

    public function testRegistryCheckConvertsUnexpectedSourceFailureToSafeError(): void
    {
        $source = new class implements RegistryClassSource {
            public function classes(): iterable
            {
                throw new \RuntimeException('secret source location');
            }
        };
        $application = Console::registry(
            new RegistryCompiler(),
            $source,
            sys_get_temp_dir() . '/message-bus-unused-registry.json',
        );
        $tester = new CommandTester($application->find('registry:check'));

        self::assertSame(2, $tester->execute(['--format' => 'json']));
        $payload = json_decode(trim($tester->getDisplay()), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        $error = $payload['error'] ?? null;
        if (!\is_array($error) || array_is_list($error)) {
            self::fail('Command JSON output must contain an error object.');
        }
        self::assertSame('MBCLI004', $error['code'] ?? null);
        self::assertSame('registry.check', $error['stage'] ?? null);
        self::assertSame(\RuntimeException::class, $error['exception_type'] ?? null);
        $message = $error['message'] ?? null;
        self::assertIsString($message);
        self::assertStringStartsWith(
            '[MBCLI004] Command failed unexpectedly. Stage: registry.check. '
                . 'Subject: registry "application". Exception type: RuntimeException.',
            $message,
        );
        $this->assertActionableCliMessage($error, 'host_integrator');
        self::assertStringNotContainsString('secret source location', $tester->getDisplay());

        $textTester = new CommandTester($application->find('registry:check'));
        self::assertSame(2, $textTester->execute([]));
        self::assertSame(1, substr_count($textTester->getDisplay(), 'MBCLI004'));
        self::assertStringContainsString('error: [MBCLI004] Command failed unexpectedly.', $textTester->getDisplay());
        self::assertStringContainsString(
            'fix: Use stage, subject, and exception_type to inspect protected application logs;',
            $textTester->getDisplay(),
        );
        self::assertStringContainsString('verify:', $textTester->getDisplay());
        self::assertStringContainsString('retry:', $textTester->getDisplay());
    }

    public function testDeliveryConsoleExposesBoundedDryRunOperations(): void
    {
        $backend = new InMemoryDeliveryBackend();
        $application = Console::delivery(
            new DeliveryOperations($backend),
            new DeliveryMaintenance($backend),
            new DeliveryPolicies([new DeliveryPolicy(TestDeliveryPolicy::Manual)]),
        );
        foreach (['delivery:status', 'delivery:cancel', 'delivery:replay', 'delivery:recover', 'delivery:prune'] as $name) {
            self::assertTrue($application->has($name));
        }

        $tester = new CommandTester($application->find('delivery:prune'));
        self::assertSame(0, $tester->execute([
            '--terminal-before' => '2026-11-22T10:00:00+00:00',
            '--batch-size' => '10',
            '--format' => 'json',
        ]));
        $payload = json_decode(trim($tester->getDisplay()), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertFalse($payload['executed'] ?? true);
        self::assertSame(0, $payload['changed'] ?? null);
    }

    public function testDeliveryStatusTextExplainsRetainedFailureOnceAndShowsRecovery(): void
    {
        $backend = self::createStub(DurableDeliveryBackend::class);
        $backend->method('status')->willReturn(new DeliveryStatus(
            new DeliveryId('delivery:console-diagnostic'),
            new MessageId('message:console-diagnostic'),
            'reports.rebuild',
            DeliveryState::Failed,
            1,
            new \DateTimeImmutable('2026-11-30T12:00:00+00:00'),
            'terminal',
            new AttemptId('attempt:console-diagnostic'),
            new FailureDiagnostic(FailureStage::HandlerResolution, \RuntimeException::class),
        ));
        $application = Console::delivery(
            new DeliveryOperations($backend),
            new DeliveryMaintenance($backend),
            new DeliveryPolicies([]),
        );
        $tester = new CommandTester($application->find('delivery:status'));

        self::assertSame(0, $tester->execute([
            '--delivery-id' => 'delivery:console-diagnostic',
        ]));
        $display = $tester->getDisplay();
        self::assertSame(1, substr_count($display, '[MBD104]'));
        self::assertStringContainsString('owner: host_integrator', $display);
        self::assertStringContainsString('cause: The DI container could not resolve', $display);
        self::assertStringContainsString('fix: Register the requested service', $display);
        self::assertStringContainsString('verify: Resolve the reported target', $display);
        self::assertStringContainsString('retry: Do not retry until dependency resolution succeeds', $display);
    }

    public function testDeliveryConsoleReturnsStableSafeFailureObject(): void
    {
        $backend = self::createStub(DurableDeliveryBackend::class);
        $backend->method('status')->willThrowException(new \PDOException('secret DSN and database detail'));
        $application = Console::delivery(
            new DeliveryOperations($backend),
            new DeliveryMaintenance($backend),
            new DeliveryPolicies([new DeliveryPolicy(TestDeliveryPolicy::Manual)]),
        );
        $tester = new CommandTester($application->find('delivery:status'));

        self::assertSame(2, $tester->execute([
            '--delivery-id' => 'delivery:console-failure',
            '--format' => 'json',
        ]));
        $payload = json_decode(trim($tester->getDisplay()), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        $error = $payload['error'] ?? null;
        if (!\is_array($error) || array_is_list($error)) {
            self::fail('Command JSON output must contain an error object.');
        }
        $subject = $error['subject'] ?? null;
        if (!\is_array($subject) || array_is_list($subject)) {
            self::fail('Command JSON error must contain a subject object.');
        }
        self::assertSame(2, $payload['schema'] ?? null);
        self::assertSame('delivery:status', $payload['command'] ?? null);
        self::assertSame('MBCLI003', $error['code'] ?? null);
        self::assertSame('backend_failure', $error['type'] ?? null);
        self::assertSame('delivery.status', $error['stage'] ?? null);
        self::assertSame('delivery:console-failure', $subject['id'] ?? null);
        self::assertSame(\PDOException::class, $error['exception_type'] ?? null);
        $message = $error['message'] ?? null;
        self::assertIsString($message);
        self::assertStringStartsWith(
            '[MBCLI003] Command backend operation failed. Stage: delivery.status. '
                . 'Subject: delivery "delivery:console-failure". Exception type: PDOException.',
            $message,
        );
        $this->assertActionableCliMessage($error, 'operator_infrastructure');
        self::assertStringNotContainsString('secret DSN', $tester->getDisplay());
    }

    public function testDeliveryConsoleIdentifiesInvalidInputWithoutHidingItsLocation(): void
    {
        $backend = self::createStub(DurableDeliveryBackend::class);
        $application = Console::delivery(
            new DeliveryOperations($backend),
            new DeliveryMaintenance($backend),
            new DeliveryPolicies([]),
        );
        $tester = new CommandTester($application->find('delivery:status'));

        self::assertSame(2, $tester->execute([
            '--delivery-id' => 'bad',
            '--format' => 'json',
        ]));
        $payload = json_decode(trim($tester->getDisplay()), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        $error = $payload['error'] ?? null;
        self::assertIsArray($error);
        self::assertSame('MBCLI001', $error['code'] ?? null);
        self::assertSame('invalid_input', $error['type'] ?? null);
        self::assertSame('delivery.status', $error['stage'] ?? null);
        self::assertSame(\InvalidArgumentException::class, $error['exception_type'] ?? null);
        self::assertSame(['type' => 'delivery', 'id' => 'bad'], $error['subject'] ?? null);
        $message = $error['message'] ?? null;
        self::assertIsString($message);
        self::assertStringStartsWith(
            '[MBCLI001] Command input validation failed. Stage: delivery.status. '
                . 'Subject: delivery "bad". Exception type: InvalidArgumentException.',
            $message,
        );
        $this->assertActionableCliMessage($error, 'operator_infrastructure');
    }

    public function testDeliveryConsoleIdentifiesRetainedStateConflictWithoutLeakingItsCause(): void
    {
        $backend = self::createStub(DurableDeliveryBackend::class);
        $backend->method('status')->willThrowException(new \LogicException('secret retained state detail'));
        $application = Console::delivery(
            new DeliveryOperations($backend),
            new DeliveryMaintenance($backend),
            new DeliveryPolicies([]),
        );
        $tester = new CommandTester($application->find('delivery:status'));

        self::assertSame(2, $tester->execute([
            '--delivery-id' => 'delivery:state-conflict',
            '--format' => 'json',
        ]));
        $payload = json_decode(trim($tester->getDisplay()), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        $error = $payload['error'] ?? null;
        self::assertIsArray($error);
        self::assertSame('MBCLI002', $error['code'] ?? null);
        self::assertSame('state_conflict', $error['type'] ?? null);
        self::assertSame('delivery.status', $error['stage'] ?? null);
        self::assertSame(\LogicException::class, $error['exception_type'] ?? null);
        self::assertSame(
            ['type' => 'delivery', 'id' => 'delivery:state-conflict'],
            $error['subject'] ?? null,
        );
        $message = $error['message'] ?? null;
        self::assertIsString($message);
        self::assertStringStartsWith(
            '[MBCLI002] Command cannot be applied to the current retained state. Stage: delivery.status. '
                . 'Subject: delivery "delivery:state-conflict". Exception type: LogicException.',
            $message,
        );
        $this->assertActionableCliMessage($error, 'operator_infrastructure');
        self::assertStringNotContainsString('secret retained state detail', $tester->getDisplay());
    }

    public function testDoctorReportsDeploymentIdentityTopologyAndMatchingWorker(): void
    {
        $path = sys_get_temp_dir() . '/message-bus-doctor-' . bin2hex(random_bytes(8)) . '.json';

        try {
            $registry = (new RegistryCompiler())->compile(new ExplicitClassSource([
                ConsoleDoctorQuery::class,
                ConsoleDoctorQueryHandler::class,
            ]))->requireRegistry();
            $artifact = RegistryArtifact::fromRegistry($registry, 'release-1');
            (new RegistryArtifactStore())->write($artifact, $path);
            $now = new \DateTimeImmutable('2026-11-29T12:00:00+00:00');
            $control = self::createStub(WorkerControlOperations::class);
            $control->method('statuses')->willReturn([new WorkerStatus(
                'worker-1',
                'default',
                123,
                'running',
                0,
                $now,
                $now,
                buildId: 'release-1',
                registryHash: $registry->fingerprint,
            )]);
            $application = Console::doctor(
                $path,
                new DeliveryPolicies([new DeliveryPolicy(TestDeliveryPolicy::Default)]),
                new WorkerProfiles([new WorkerProfile(TestWorkerProfile::Default)]),
                control: $control,
                expectedApplicationBuildId: 'release-1',
            );
            $tester = new CommandTester($application->find('doctor'));

            self::assertSame(0, $tester->execute(['--format' => 'json']));
            $payload = json_decode(trim($tester->getDisplay()), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($payload);
            $library = $this->arrayAt($payload, 'library');
            $registryPayload = $this->arrayAt($payload, 'registry');
            $messagesByRole = $this->arrayAt($registryPayload, 'messages_by_role');
            $handlersByRole = $this->arrayAt($registryPayload, 'handlers_by_role');
            $delivery = $this->arrayAt($payload, 'delivery');
            $schemaState = $this->arrayAt($payload, 'schema_state');
            $workers = $this->arrayAt($payload, 'workers');
            $runtimeConfiguration = $this->arrayAt($payload, 'runtime_configuration');
            $adapters = $this->arrayAt($payload, 'optional_adapters');
            $symfonyConsole = $this->arrayAt($adapters, 'symfony_console');
            self::assertSame(2, $payload['schema'] ?? null);
            self::assertSame('doctor', $payload['command'] ?? null);
            self::assertSame('pass', $payload['status'] ?? null);
            self::assertTrue($payload['ready'] ?? false);
            self::assertSame('7.1.0-alpha.1', $library['version'] ?? null);
            self::assertSame($registry->fingerprint, $registryPayload['fingerprint'] ?? null);
            self::assertSame('release-1', $registryPayload['build_id'] ?? null);
            self::assertSame('release-1', $registryPayload['expected_build_id'] ?? null);
            self::assertTrue($registryPayload['release_identity_verified'] ?? false);
            self::assertSame(1, $registryPayload['messages'] ?? null);
            self::assertSame(1, $registryPayload['handlers'] ?? null);
            self::assertSame(1, $messagesByRole['query'] ?? null);
            self::assertSame(1, $handlersByRole['query'] ?? null);
            self::assertSame(
                [TestWorkerProfile::class . '::Default ("default")'],
                $delivery['profiles'] ?? null,
            );
            self::assertSame(
                [TestDeliveryPolicy::class . '::Default ("default")'],
                $delivery['policies'] ?? null,
            );
            self::assertSame('not_configured', $schemaState['status'] ?? null);
            self::assertSame('pass', $workers['status'] ?? null);
            self::assertSame('pass', $runtimeConfiguration['status'] ?? null);
            self::assertSame([], $workers['mismatches'] ?? null);
            self::assertTrue($symfonyConsole['available'] ?? false);
        } finally {
            @unlink($path);
        }
    }

    public function testDoctorRejectsAStaleArtifactEvenWhenItsWorkersMatchIt(): void
    {
        $path = sys_get_temp_dir() . '/message-bus-doctor-' . bin2hex(random_bytes(8)) . '.json';

        try {
            $registry = (new RegistryCompiler())->compile(new ExplicitClassSource([
                ConsoleDoctorQuery::class,
                ConsoleDoctorQueryHandler::class,
            ]))->requireRegistry();
            (new RegistryArtifactStore())->write(RegistryArtifact::fromRegistry($registry, 'release-old'), $path);
            $now = new \DateTimeImmutable('2026-11-29T12:00:00+00:00');
            $control = self::createStub(WorkerControlOperations::class);
            $control->method('statuses')->willReturn([new WorkerStatus(
                'worker-old',
                'default',
                321,
                'running',
                0,
                $now,
                $now,
                buildId: 'release-old',
                registryHash: $registry->fingerprint,
            )]);
            $tester = new CommandTester(Console::doctor(
                $path,
                new DeliveryPolicies([]),
                new WorkerProfiles([]),
                control: $control,
                expectedApplicationBuildId: 'release-new',
            )->find('doctor'));

            self::assertSame(2, $tester->execute(['--format' => 'json']));
            $payload = json_decode(trim($tester->getDisplay()), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($payload);
            $registryPayload = $this->arrayAt($payload, 'registry');
            $registryError = $this->arrayAt($registryPayload, 'error');
            self::assertSame('fail', $payload['status'] ?? null);
            self::assertFalse($payload['ready'] ?? true);
            self::assertSame('release-old', $registryPayload['build_id'] ?? null);
            self::assertSame('release-new', $registryPayload['expected_build_id'] ?? null);
            self::assertFalse($registryPayload['release_identity_verified'] ?? true);
            self::assertSame(\UnexpectedValueException::class, $registryError['exception_type'] ?? null);
            $runtimeConfiguration = $this->arrayAt($payload, 'runtime_configuration');
            self::assertSame('not_checked', $runtimeConfiguration['status'] ?? null);
        } finally {
            @unlink($path);
        }
    }

    public function testDoctorRejectsAnArtifactWhoseRuntimePlanUsesMissingCatalogEntries(): void
    {
        $path = sys_get_temp_dir() . '/message-bus-doctor-' . bin2hex(random_bytes(8)) . '.json';

        try {
            $registry = (new RegistryCompiler())->compile(new ExplicitClassSource([
                ConsoleDoctorCommand::class,
                ConsoleDoctorCommandHandler::class,
            ]))->requireRegistry();
            (new RegistryArtifactStore())->write(RegistryArtifact::fromRegistry($registry, 'release-1'), $path);
            $tester = new CommandTester(Console::doctor(
                $path,
                new DeliveryPolicies([]),
                new WorkerProfiles([]),
                expectedApplicationBuildId: 'release-1',
            )->find('doctor'));

            self::assertSame(2, $tester->execute(['--format' => 'json']));
            $payload = json_decode(trim($tester->getDisplay()), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($payload);
            $runtimeConfiguration = $this->arrayAt($payload, 'runtime_configuration');
            $diagnostics = $this->arrayAt($runtimeConfiguration, 'diagnostics');
            self::assertSame('fail', $runtimeConfiguration['status'] ?? null);
            self::assertSame(['MBC013', 'MBC004'], array_column($diagnostics, 'code'));
        } finally {
            @unlink($path);
        }
    }

    public function testDoctorRejectsAnIdempotentRouteWithoutAnAtomicBoundary(): void
    {
        $path = sys_get_temp_dir() . '/message-bus-doctor-' . bin2hex(random_bytes(8)) . '.json';

        try {
            $registry = (new RegistryCompiler())->compile(new ExplicitClassSource([
                ConsoleDoctorCommand::class,
                ConsoleDoctorCommandHandler::class,
            ]))->requireRegistry();
            (new RegistryArtifactStore())->write(RegistryArtifact::fromRegistry($registry, 'release-1'), $path);
            $tester = new CommandTester(Console::doctor(
                $path,
                new DeliveryPolicies([new DeliveryPolicy(TestDeliveryPolicy::Default, idempotent: true)]),
                new WorkerProfiles([new WorkerProfile(TestWorkerProfile::Default)]),
                expectedApplicationBuildId: 'release-1',
            )->find('doctor'));

            self::assertSame(2, $tester->execute(['--format' => 'json']));
            $payload = json_decode(trim($tester->getDisplay()), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($payload);
            $runtimeConfiguration = $this->arrayAt($payload, 'runtime_configuration');
            $diagnostics = $this->arrayAt($runtimeConfiguration, 'diagnostics');
            self::assertSame('fail', $runtimeConfiguration['status'] ?? null);
            self::assertSame(['MBC005'], array_column($diagnostics, 'code'));
        } finally {
            @unlink($path);
        }
    }

    public function testDoctorRejectsAnIdempotentRouteWithoutItsExactResolver(): void
    {
        $path = sys_get_temp_dir() . '/message-bus-doctor-' . bin2hex(random_bytes(8)) . '.json';

        try {
            $registry = (new RegistryCompiler())->compile(new ExplicitClassSource([
                ConsoleDoctorCommand::class,
                ConsoleDoctorCommandHandler::class,
            ]))->requireRegistry();
            (new RegistryArtifactStore())->write(RegistryArtifact::fromRegistry($registry, 'release-1'), $path);
            $idempotency = new IdempotencyRuntime(
                new IdempotencyIdentityResolvers([]),
                self::createStub(AtomicIdempotencyBoundary::class),
            );
            $tester = new CommandTester(Console::doctor(
                $path,
                new DeliveryPolicies([new DeliveryPolicy(TestDeliveryPolicy::Default, idempotent: true)]),
                new WorkerProfiles([new WorkerProfile(TestWorkerProfile::Default)]),
                expectedApplicationBuildId: 'release-1',
                idempotency: $idempotency,
            )->find('doctor'));

            self::assertSame(2, $tester->execute(['--format' => 'json']));
            $payload = json_decode(trim($tester->getDisplay()), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($payload);
            $runtimeConfiguration = $this->arrayAt($payload, 'runtime_configuration');
            $diagnostics = $this->arrayAt($runtimeConfiguration, 'diagnostics');
            $firstDiagnostic = $this->arrayAt($diagnostics, 0);
            self::assertSame('fail', $runtimeConfiguration['status'] ?? null);
            self::assertSame(['MBC008'], array_column($diagnostics, 'code'));
            self::assertSame(ConsoleDoctorCommand::class, $firstDiagnostic['symbol'] ?? null);
        } finally {
            @unlink($path);
        }
    }

    public function testRegisterDoctorAcceptsACompleteIdempotentRuntimePlan(): void
    {
        $path = sys_get_temp_dir() . '/message-bus-doctor-' . bin2hex(random_bytes(8)) . '.json';

        try {
            $registry = (new RegistryCompiler())->compile(new ExplicitClassSource([
                ConsoleDoctorCommand::class,
                ConsoleDoctorCommandHandler::class,
            ]))->requireRegistry();
            (new RegistryArtifactStore())->write(RegistryArtifact::fromRegistry($registry, 'release-1'), $path);
            $idempotency = new IdempotencyRuntime(
                new IdempotencyIdentityResolvers([new TargetIdempotencyResolver(
                    ConsoleDoctorCommand::class,
                    self::createStub(IdempotencyIdentityResolver::class),
                )]),
                self::createStub(AtomicIdempotencyBoundary::class),
            );
            $application = new Application('host-console', '1.0.0');
            Console::registerDoctor(
                $application,
                $path,
                new DeliveryPolicies([new DeliveryPolicy(TestDeliveryPolicy::Default, idempotent: true)]),
                new WorkerProfiles([new WorkerProfile(TestWorkerProfile::Default)]),
                expectedApplicationBuildId: 'release-1',
                idempotency: $idempotency,
            );
            $tester = new CommandTester($application->find('doctor'));

            self::assertSame(0, $tester->execute(['--format' => 'json']));
            $payload = json_decode(trim($tester->getDisplay()), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($payload);
            $runtimeConfiguration = $this->arrayAt($payload, 'runtime_configuration');
            self::assertSame('pass', $payload['status'] ?? null);
            self::assertTrue($payload['ready'] ?? false);
            self::assertSame('pass', $runtimeConfiguration['status'] ?? null);
            self::assertSame([], $runtimeConfiguration['diagnostics'] ?? null);
        } finally {
            @unlink($path);
        }
    }

    public function testDoctorNamesEveryWorkerBuildAndFingerprintMismatch(): void
    {
        $path = sys_get_temp_dir() . '/message-bus-doctor-' . bin2hex(random_bytes(8)) . '.json';

        try {
            $registry = (new RegistryCompiler())->compile(new ExplicitClassSource([
                ConsoleDoctorQuery::class,
                ConsoleDoctorQueryHandler::class,
            ]))->requireRegistry();
            (new RegistryArtifactStore())->write(RegistryArtifact::fromRegistry($registry, 'release-2'), $path);
            $now = new \DateTimeImmutable('2026-11-29T12:00:00+00:00');
            $control = self::createStub(WorkerControlOperations::class);
            $control->method('statuses')->willReturn([new WorkerStatus(
                'worker-stale-build',
                'default',
                321,
                'running',
                0,
                $now,
                $now,
                buildId: 'release-1',
            )]);
            $tester = new CommandTester(Console::doctor(
                $path,
                new DeliveryPolicies([]),
                new WorkerProfiles([new WorkerProfile(TestWorkerProfile::Default)]),
                control: $control,
            )->find('doctor'));

            self::assertSame(2, $tester->execute(['--format' => 'json']));
            $payload = json_decode(trim($tester->getDisplay()), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($payload);
            $workers = $this->arrayAt($payload, 'workers');
            $mismatches = $this->arrayAt($workers, 'mismatches');
            $firstMismatch = $this->arrayAt($mismatches, 0);
            self::assertSame('fail', $payload['status'] ?? null);
            self::assertFalse($payload['ready'] ?? true);
            self::assertSame('worker-stale-build', $firstMismatch['worker_id'] ?? null);
            self::assertSame([
                [
                    'field' => 'build_id',
                    'expected' => 'release-2',
                    'actual' => 'release-1',
                ],
                [
                    'field' => 'registry_fingerprint',
                    'expected' => $registry->fingerprint,
                    'actual' => str_repeat('0', 64),
                ],
            ], $firstMismatch['issues'] ?? null);
        } finally {
            @unlink($path);
        }
    }

    public function testDoctorWarnsWhenNoLiveWorkerIdentityCanBeProven(): void
    {
        $path = sys_get_temp_dir() . '/message-bus-doctor-' . bin2hex(random_bytes(8)) . '.json';

        try {
            $registry = (new RegistryCompiler())->compile(new ExplicitClassSource([
                ConsoleDoctorQuery::class,
                ConsoleDoctorQueryHandler::class,
            ]))->requireRegistry();
            (new RegistryArtifactStore())->write(RegistryArtifact::fromRegistry($registry), $path);
            $control = self::createStub(WorkerControlOperations::class);
            $control->method('statuses')->willReturn([]);
            $tester = new CommandTester(Console::doctor(
                $path,
                new DeliveryPolicies([]),
                new WorkerProfiles([]),
                control: $control,
            )->find('doctor'));

            self::assertSame(0, $tester->execute(['--format' => 'json']));
            $payload = json_decode(trim($tester->getDisplay()), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($payload);
            $workers = $this->arrayAt($payload, 'workers');
            self::assertSame('warn', $payload['status'] ?? null);
            self::assertTrue($payload['ready'] ?? false);
            self::assertSame('warn', $workers['status'] ?? null);
            self::assertNull($workers['expected_build_id'] ?? null);
            self::assertSame(0, $workers['count'] ?? null);
        } finally {
            @unlink($path);
        }
    }

    public function testDoctorKeepsArtifactAndWorkerFailuresSafeAndLocated(): void
    {
        $path = sys_get_temp_dir() . '/message-bus-missing-' . bin2hex(random_bytes(8)) . '.json';
        $control = self::createStub(WorkerControlOperations::class);
        $control->method('statuses')->willThrowException(new \PDOException('secret worker database DSN'));
        $tester = new CommandTester(Console::doctor(
            $path,
            new DeliveryPolicies([]),
            new WorkerProfiles([]),
            control: $control,
        )->find('doctor'));

        self::assertSame(2, $tester->execute(['--format' => 'json']));
        $payload = json_decode(trim($tester->getDisplay()), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        $registryPayload = $this->arrayAt($payload, 'registry');
        $registryError = $this->arrayAt($registryPayload, 'error');
        $workers = $this->arrayAt($payload, 'workers');
        $workersError = $this->arrayAt($workers, 'error');
        self::assertSame('MBCLI004', $registryError['code'] ?? null);
        self::assertSame('doctor.registry', $registryError['stage'] ?? null);
        self::assertSame(
            ['type' => 'registry_artifact', 'id' => $path],
            $registryError['subject'] ?? null,
        );
        self::assertSame('MBCLI003', $workersError['code'] ?? null);
        self::assertSame('doctor.workers', $workersError['stage'] ?? null);
        self::assertStringNotContainsString('secret worker database DSN', $tester->getDisplay());
    }

    /**
     * @param array<array-key, mixed> $source
     * @return array<array-key, mixed>
     */
    private function arrayAt(array $source, string|int $key): array
    {
        $value = $source[$key] ?? null;
        self::assertIsArray($value);

        return $value;
    }

    /** @param array<array-key, mixed> $error */
    private function assertActionableCliMessage(array $error, string $owner): void
    {
        $message = $error['message'] ?? null;
        self::assertIsString($message);
        self::assertStringContainsString('Owner: ' . $owner . '.', $message);
        self::assertStringContainsString('Cause: ', $message);
        self::assertStringContainsString('Fix: ', $message);
        self::assertStringContainsString('Verify: ', $message);
        self::assertStringContainsString('Retry: ', $message);
    }
}

/** @implements Query<string> */
final readonly class ConsoleOrphanQuery implements Query {}

/** @implements Query<string> */
final readonly class ConsoleDoctorQuery implements Query {}

final class ConsoleDoctorQueryHandler
{
    #[Handler]
    public function __invoke(ConsoleDoctorQuery $query): string
    {
        return 'ok';
    }
}

#[MessageName('console.doctor.command')]
#[Payload]
final readonly class ConsoleDoctorCommand implements Command {}

final class ConsoleDoctorCommandHandler
{
    #[Handler]
    #[Delivery(TestWorkerProfile::Default, TestDeliveryPolicy::Default)]
    public function __invoke(ConsoleDoctorCommand $command): void {}
}
