<?php

declare(strict_types=1);

namespace Wolfcharaa\MessageBus\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Wolfcharaa\MessageBus\Adapter\InMemoryDeliveryBackend;
use Wolfcharaa\MessageBus\Attribute\Delivery;
use Wolfcharaa\MessageBus\Attribute\Handler;
use Wolfcharaa\MessageBus\Attribute\MessageName;
use Wolfcharaa\MessageBus\Attribute\Payload;
use Wolfcharaa\MessageBus\Codec\EncodedPayload;
use Wolfcharaa\MessageBus\Codec\JsonMessageCodec;
use Wolfcharaa\MessageBus\Codec\MessageCodecs;
use Wolfcharaa\MessageBus\Contract\Command;
use Wolfcharaa\MessageBus\DefaultMessageBus;
use Wolfcharaa\MessageBus\Delivery\ClaimedDelivery;
use Wolfcharaa\MessageBus\Delivery\DeliveryAttempt;
use Wolfcharaa\MessageBus\Delivery\DeliveryDraft;
use Wolfcharaa\MessageBus\Delivery\DeliveryPolicies;
use Wolfcharaa\MessageBus\Delivery\DeliveryPolicy;
use Wolfcharaa\MessageBus\Delivery\DeliveryState;
use Wolfcharaa\MessageBus\Delivery\DurableDeliveryBackend;
use Wolfcharaa\MessageBus\Delivery\FailureCategory;
use Wolfcharaa\MessageBus\DurableRuntime;
use Wolfcharaa\MessageBus\HandlerServices;
use Wolfcharaa\MessageBus\Identity\AttemptId;
use Wolfcharaa\MessageBus\Identity\CorrelationId;
use Wolfcharaa\MessageBus\Identity\DeliveryId;
use Wolfcharaa\MessageBus\Identity\LeaseToken;
use Wolfcharaa\MessageBus\Identity\MessageId;
use Wolfcharaa\MessageBus\Metadata\MessageMetadata;
use Wolfcharaa\MessageBus\Observability\FailureDiagnostic;
use Wolfcharaa\MessageBus\Observability\FailureStage;
use Wolfcharaa\MessageBus\Receipt\CommandReceipt;
use Wolfcharaa\MessageBus\Registry\CompiledRegistry;
use Wolfcharaa\MessageBus\Registry\ExplicitClassSource;
use Wolfcharaa\MessageBus\Registry\RegistryCompiler;
use Wolfcharaa\MessageBus\Routing\DeliveryRoute;
use Wolfcharaa\MessageBus\Routing\DeliveryRoutes;
use Wolfcharaa\MessageBus\Worker\ChildRuntimeBuilder;
use Wolfcharaa\MessageBus\Worker\DeliveryWorkerRuntime;
use Wolfcharaa\MessageBus\Worker\ForkResourceReset;
use Wolfcharaa\MessageBus\Worker\PcntlWorkerSupervisor;
use Wolfcharaa\MessageBus\Worker\ResettingChildExecutionFactory;
use Wolfcharaa\MessageBus\Worker\WorkerControlOperations;
use Wolfcharaa\MessageBus\Worker\WorkerControlScope;
use Wolfcharaa\MessageBus\Worker\WorkerControlState;
use Wolfcharaa\MessageBus\Worker\WorkerDesiredState;
use Wolfcharaa\MessageBus\Worker\WorkerProcessSystem;
use Wolfcharaa\MessageBus\Worker\WorkerProfile;
use Wolfcharaa\MessageBus\Worker\WorkerProfiles;
use Wolfcharaa\MessageBus\Worker\WorkerStatus;

#[Group('process')]
final class PcntlWorkerSupervisorTest extends TestCase
{
    public function testSupervisorForksOneFreshChildRuntimeAndDrainsIt(): void
    {
        if (!\extension_loaded('pcntl') || !\extension_loaded('posix')) {
            self::markTestSkipped('ext-pcntl and ext-posix are required.');
        }

        $marker = tempnam(sys_get_temp_dir(), 'message-bus-process-');
        self::assertIsString($marker);
        unlink($marker);
        $resetMarker = $marker . '.reset';

        try {
            $handler = new ProcessCommandHandler($marker);
            $registry = (new RegistryCompiler())->compile(new ExplicitClassSource([
                ProcessCommand::class,
                ProcessCommandHandler::class,
            ]))->requireRegistry();
            $services = new HandlerServices([ProcessCommandHandler::class => $handler]);
            $backend = new InMemoryDeliveryBackend();
            $codecs = new MessageCodecs(
                [ProcessCommand::class => new JsonMessageCodec(ProcessCommand::class)],
                ['process.command' => [1 => new JsonMessageCodec(ProcessCommand::class)]],
            );
            $bus = new DefaultMessageBus(
                $registry,
                $services,
                new DeliveryRoutes([
                    ProcessCommand::class => new DeliveryRoute(
                        TestWorkerProfile::Default,
                        TestDeliveryPolicy::Default,
                    ),
                ]),
                durable: new DurableRuntime(
                    $backend,
                    $codecs,
                    new DeliveryPolicies([new DeliveryPolicy(TestDeliveryPolicy::Default)]),
                    new WorkerProfiles([new WorkerProfile(TestWorkerProfile::Default)]),
                ),
            );
            self::assertInstanceOf(CommandReceipt::class, $bus->dispatch(new ProcessCommand('one')));

            $parentRuntime = new DeliveryWorkerRuntime($backend, $codecs, $registry, $services, $bus);
            $supervisor = new PcntlWorkerSupervisor(
                $parentRuntime,
                new ResettingChildExecutionFactory(
                    new ProcessChildRuntimeBuilder($backend, $codecs, $registry, $services, $bus),
                    [new ProcessForkResourceReset($resetMarker)],
                ),
            );
            $deadline = microtime(true) + 5.0;
            $supervisor->run(
                new WorkerProfile(TestWorkerProfile::Default, pollMicroseconds: 10_000),
                static fn(): bool => is_file($marker) || microtime(true) >= $deadline,
            );

            self::assertFileExists($marker);
            self::assertSame('handled:one', file_get_contents($marker));
            self::assertSame('reset', file_get_contents($resetMarker));
        } finally {
            if (is_file($marker)) {
                unlink($marker);
            }
            if (is_file($resetMarker)) {
                unlink($resetMarker);
            }
        }
    }

    public function testForkFailureIsSettledBeforeHandlerAndStopsWhenLaneIsEmpty(): void
    {
        $marker = sys_get_temp_dir() . '/message-bus-unused-' . bin2hex(random_bytes(4));
        $handler = new ProcessCommandHandler($marker);
        $registry = (new RegistryCompiler())->compile(new ExplicitClassSource([
            ProcessCommand::class,
            ProcessCommandHandler::class,
        ]))->requireRegistry();
        $services = new HandlerServices([ProcessCommandHandler::class => $handler]);
        $backend = new InMemoryDeliveryBackend();
        $codecs = new MessageCodecs(
            [ProcessCommand::class => new JsonMessageCodec(ProcessCommand::class)],
            ['process.command' => [1 => new JsonMessageCodec(ProcessCommand::class)]],
        );
        $bus = new DefaultMessageBus(
            $registry,
            $services,
            new DeliveryRoutes([
                ProcessCommand::class => new DeliveryRoute(
                    TestWorkerProfile::Default,
                    TestDeliveryPolicy::Default,
                ),
            ]),
            durable: new DurableRuntime(
                $backend,
                $codecs,
                new DeliveryPolicies([new DeliveryPolicy(TestDeliveryPolicy::Default)]),
                new WorkerProfiles([new WorkerProfile(TestWorkerProfile::Default)]),
            ),
        );
        $receipt = $bus->dispatch(new ProcessCommand('fork-failure'));
        self::assertInstanceOf(CommandReceipt::class, $receipt);
        $deliveryId = $receipt->entry->deliveryId;
        self::assertNotNull($deliveryId);

        $parent = new DeliveryWorkerRuntime($backend, $codecs, $registry, $services, $bus);
        $supervisor = new PcntlWorkerSupervisor(
            $parent,
            new ResettingChildExecutionFactory(
                new ProcessChildRuntimeBuilder($backend, $codecs, $registry, $services, $bus),
                [],
            ),
            process: new ForkFailureProcessSystem(),
        );
        $supervisor->run(new WorkerProfile(TestWorkerProfile::Default, stopWhenEmpty: true));

        self::assertSame(DeliveryState::Failed, $backend->status($deliveryId)?->state);
        self::assertFileDoesNotExist($marker);
    }

    public function testSupervisorIdentityValidationNamesTheExactInvalidField(): void
    {
        [$runtime, $childFactory] = $this->minimalWorkerRuntime(new InMemoryDeliveryBackend());
        $cases = [
            'empty build ID' => [
                static fn(): PcntlWorkerSupervisor => new PcntlWorkerSupervisor(
                    $runtime,
                    $childFactory,
                    buildId: '',
                ),
                'Worker supervisor buildId must not be empty.',
            ],
            'malformed registry hash' => [
                static fn(): PcntlWorkerSupervisor => new PcntlWorkerSupervisor(
                    $runtime,
                    $childFactory,
                    registryHash: 'NOT-A-SHA-256-DIGEST',
                ),
                'Worker supervisor registryHash must be a lowercase SHA-256 digest.',
            ],
        ];

        foreach ($cases as $case => [$operation, $message]) {
            try {
                $operation();
                self::fail('Invalid worker supervisor identity was accepted: ' . $case);
            } catch (\InvalidArgumentException $failure) {
                self::assertSame($message, $failure->getMessage(), $case);
            }
        }
    }

    public function testUnavailableProcessExtensionsFailBeforeWorkerAdmission(): void
    {
        [$runtime, $childFactory] = $this->minimalWorkerRuntime(new InMemoryDeliveryBackend());
        $supervisor = new PcntlWorkerSupervisor(
            $runtime,
            $childFactory,
            process: new ForkFailureProcessSystem(available: false),
        );

        try {
            $supervisor->run(new WorkerProfile(TestWorkerProfile::Default));
            self::fail('Supervisor started without PCNTL and POSIX support.');
        } catch (\RuntimeException $failure) {
            self::assertSame('PCNTL supervisor requires ext-pcntl and ext-posix.', $failure->getMessage());
        }
    }

    public function testForkFailureWhoseSettlementLosesLeaseIsExplicit(): void
    {
        $claim = $this->claimedDelivery('fork-failure-lost-settlement');
        $backend = $this->createMock(DurableDeliveryBackend::class);
        $backend->expects(self::once())
            ->method('claim')
            ->with(TestWorkerProfile::Default->value, 'default:1234')
            ->willReturn($claim);
        $backend->expects(self::once())
            ->method('fail')
            ->with(
                self::identicalTo($claim),
                FailureCategory::Retryable,
                self::callback(static function (string $encoded): bool {
                    $diagnostic = FailureDiagnostic::tryFromEncoded($encoded);

                    return $diagnostic?->stage === FailureStage::WorkerFork;
                }),
            )
            ->willReturn(false);
        [$runtime, $childFactory] = $this->minimalWorkerRuntime($backend);
        $supervisor = new PcntlWorkerSupervisor(
            $runtime,
            $childFactory,
            process: new ForkFailureProcessSystem(),
        );

        try {
            $supervisor->run(new WorkerProfile(TestWorkerProfile::Default, stopWhenEmpty: true));
            self::fail('Fork failure with a lost settlement lease was ignored.');
        } catch (\RuntimeException $failure) {
            self::assertSame('Unable to settle MessageBus worker fork failure.', $failure->getMessage());
        }
    }

    public function testHeartbeatLongerThanLeaseSafetyWindowIsSettledAndExplained(): void
    {
        $backend = new InMemoryDeliveryBackend();
        [$runtime, $childFactory] = $this->minimalWorkerRuntime($backend);
        $deliveryId = new DeliveryId('delivery:' . hash('sha256', 'heartbeat-lease-window'));
        $backend->accept(new DeliveryDraft(
            $deliveryId,
            new MessageMetadata(
                new MessageId('message:' . hash('sha256', 'heartbeat-lease-window')),
                new CorrelationId('correlation:' . hash('sha256', 'heartbeat-lease-window')),
                null,
                new \DateTimeImmutable('2026-11-29T10:00:00+00:00'),
            ),
            new EncodedPayload('process.command', 1, 'json', '{}'),
            'process.command',
            ProcessCommandHandler::class,
            '__invoke',
            TestWorkerProfile::Default->value,
            new DeliveryPolicy(TestDeliveryPolicy::Default, leaseSeconds: 1),
        ));
        $supervisor = new PcntlWorkerSupervisor(
            $runtime,
            $childFactory,
            process: new ForkFailureProcessSystem(),
        );

        try {
            $supervisor->run(new WorkerProfile(TestWorkerProfile::Default, stopWhenEmpty: true));
            self::fail('Heartbeat longer than one third of the delivery lease was accepted.');
        } catch (\InvalidArgumentException $failure) {
            self::assertSame(
                'Worker heartbeat must not exceed one third of the attempt lease.',
                $failure->getMessage(),
            );
        }

        $status = $backend->status($deliveryId);
        self::assertNotNull($status);
        self::assertSame(DeliveryState::Failed, $status->state);
        self::assertSame(FailureStage::WorkerFork, $status->lastFailure?->stage);
    }

    public function testSupervisorReportsAStoppedWorkerAfterGracefulChildReap(): void
    {
        $process = new LifecycleProcessSystem(gracefulReap: true);
        $statuses = [];
        $supervisor = $this->lifecycleSupervisor($process, $statuses);

        $supervisor->run(
            $this->lifecycleProfile(),
            static fn(): bool => $process->forks > 0,
        );

        self::assertSame([], $process->signals);
        self::assertNotEmpty($statuses);
        $lastStatus = $this->lastStatus($statuses);
        self::assertSame('stopped', $lastStatus->state);
        self::assertSame(0, $lastStatus->activeAttempts);
    }

    public function testCancellationTerminatesAndReapsTheChildWithoutEscalation(): void
    {
        $process = new LifecycleProcessSystem(reapAfterSignal: SIGTERM);
        $statuses = [];
        $supervisor = $this->lifecycleSupervisor($process, $statuses, cancellationRequested: true);

        $supervisor->run(
            $this->lifecycleProfile(),
            static fn(): bool => $process->signals !== [],
        );

        self::assertSame([[4_321, SIGTERM]], $process->signals);
        $lastStatus = $this->lastStatus($statuses);
        self::assertSame('stopped', $lastStatus->state);
        self::assertSame(0, $lastStatus->activeAttempts);
    }

    public function testSupervisorEscalatesFromTermToKillAndReapsBeforeStoppedReport(): void
    {
        $process = new LifecycleProcessSystem(reapAfterSignal: SIGKILL);
        $statuses = [];
        $supervisor = $this->lifecycleSupervisor($process, $statuses);

        $supervisor->run(
            $this->lifecycleProfile(),
            static fn(): bool => $process->forks > 0,
        );

        self::assertSame([[4_321, SIGTERM], [4_321, SIGKILL]], $process->signals);
        $lastStatus = $this->lastStatus($statuses);
        self::assertSame('stopped', $lastStatus->state);
        self::assertSame(0, $lastStatus->activeAttempts);
    }

    public function testSupervisorFailsExplicitlyWhenKilledChildCannotBeReaped(): void
    {
        $process = new LifecycleProcessSystem();
        $statuses = [];
        $supervisor = $this->lifecycleSupervisor($process, $statuses);

        try {
            $supervisor->run(
                $this->lifecycleProfile(),
                static fn(): bool => $process->forks > 0,
            );
            self::fail('An unreaped child was reported as a clean supervisor stop.');
        } catch (\RuntimeException $failure) {
            self::assertSame(
                'MessageBus worker supervisor could not reap child process IDs after SIGKILL: 4321.',
                $failure->getMessage(),
            );
        }

        self::assertSame([[4_321, SIGTERM], [4_321, SIGKILL]], $process->signals);
        $lastStatus = $this->lastStatus($statuses);
        self::assertSame('failed', $lastStatus->state);
        self::assertSame(1, $lastStatus->activeAttempts);
        self::assertNotNull($lastStatus->stoppedAt);
    }

    public function testSupervisorReapsMultipleChildrenAcrossTermAndKillPhases(): void
    {
        $process = new LifecycleProcessSystem(reapAfterSignalByPid: [
            4_321 => SIGTERM,
            4_322 => SIGKILL,
        ]);
        $statuses = [];
        $supervisor = $this->lifecycleSupervisor($process, $statuses);

        $supervisor->run(
            $this->lifecycleProfile(parallelism: 2),
            static fn(): bool => $process->forks >= 2,
        );

        self::assertSame([
            [4_321, SIGTERM],
            [4_322, SIGTERM],
            [4_322, SIGKILL],
        ], $process->signals);
        $lastStatus = $this->lastStatus($statuses);
        self::assertSame('stopped', $lastStatus->state);
        self::assertSame(0, $lastStatus->activeAttempts);
    }

    public function testSupervisorNamesEveryUnreapedChildProcess(): void
    {
        $process = new LifecycleProcessSystem();
        $statuses = [];
        $supervisor = $this->lifecycleSupervisor($process, $statuses);

        try {
            $supervisor->run(
                $this->lifecycleProfile(parallelism: 2),
                static fn(): bool => $process->forks >= 2,
            );
            self::fail('Multiple unreaped children were reported as a clean supervisor stop.');
        } catch (\RuntimeException $failure) {
            self::assertSame(
                'MessageBus worker supervisor could not reap child process IDs after SIGKILL: 4321, 4322.',
                $failure->getMessage(),
            );
        }

        self::assertSame([
            [4_321, SIGTERM],
            [4_322, SIGTERM],
            [4_321, SIGKILL],
            [4_322, SIGKILL],
        ], $process->signals);
        $lastStatus = $this->lastStatus($statuses);
        self::assertSame('failed', $lastStatus->state);
        self::assertSame(2, $lastStatus->activeAttempts);
    }

    /** @param list<WorkerStatus> $statuses */
    private function lifecycleSupervisor(
        LifecycleProcessSystem $process,
        array &$statuses,
        bool $cancellationRequested = false,
    ): PcntlWorkerSupervisor {
        $backend = self::createStub(DurableDeliveryBackend::class);
        $backend->method('claim')->willReturn($this->claimedDelivery('supervisor-lifecycle'));
        $backend->method('cancellationRequested')->willReturn($cancellationRequested);
        $backend->method('heartbeat')->willReturn(true);
        [$runtime, $childFactory] = $this->minimalWorkerRuntime($backend);
        $control = self::createStub(WorkerControlOperations::class);
        $control->method('state')->willReturnCallback(
            static fn(WorkerControlScope $scope): WorkerControlState => new WorkerControlState(
                $scope,
                WorkerDesiredState::Running,
                0,
                new \DateTimeImmutable('2026-11-29T10:00:00+00:00'),
            ),
        );
        $control->method('report')->willReturnCallback(static function (WorkerStatus $status) use (&$statuses): void {
            $statuses[] = $status;
        });

        return new PcntlWorkerSupervisor(
            $runtime,
            $childFactory,
            $control,
            process: $process,
        );
    }

    private function lifecycleProfile(int $parallelism = 1): WorkerProfile
    {
        return new WorkerProfile(
            TestWorkerProfile::Default,
            parallelism: $parallelism,
            pollMicroseconds: 100_000,
            heartbeatMicroseconds: 10_000_000,
            shutdownGraceSeconds: 1,
            forceKillGraceSeconds: 1,
        );
    }

    /** @param list<WorkerStatus> $statuses */
    private function lastStatus(array $statuses): WorkerStatus
    {
        $status = array_pop($statuses);
        self::assertInstanceOf(WorkerStatus::class, $status);

        return $status;
    }

    /** @return array{DeliveryWorkerRuntime, ResettingChildExecutionFactory} */
    private function minimalWorkerRuntime(DurableDeliveryBackend $backend): array
    {
        $registry = new CompiledRegistry([], 'worker-validation-fixture');
        $services = new HandlerServices([]);
        $codecs = new MessageCodecs([], []);
        $bus = new DefaultMessageBus($registry, $services, new DeliveryRoutes([]));
        $runtime = new DeliveryWorkerRuntime($backend, $codecs, $registry, $services, $bus);

        return [
            $runtime,
            new ResettingChildExecutionFactory(new FixedProcessChildRuntimeBuilder($runtime), []),
        ];
    }

    private function claimedDelivery(string $seed): ClaimedDelivery
    {
        $now = new \DateTimeImmutable('2026-11-29T10:00:00+00:00');
        $deliveryId = new DeliveryId('delivery:' . hash('sha256', $seed));

        return new ClaimedDelivery(
            new DeliveryDraft(
                $deliveryId,
                new MessageMetadata(
                    new MessageId('message:' . hash('sha256', $seed)),
                    new CorrelationId('correlation:' . hash('sha256', $seed)),
                    null,
                    $now,
                ),
                new EncodedPayload('process.command', 1, 'json', '{}'),
                'process.command',
                ProcessCommandHandler::class,
                '__invoke',
                TestWorkerProfile::Default->value,
                new DeliveryPolicy(TestDeliveryPolicy::Default),
            ),
            new DeliveryAttempt(
                new AttemptId('attempt:' . hash('sha256', $seed)),
                $deliveryId,
                1,
                $now,
            ),
            new LeaseToken('lease:' . hash('sha256', $seed)),
            $now->modify('+60 seconds'),
        );
    }
}

final readonly class FixedProcessChildRuntimeBuilder implements ChildRuntimeBuilder
{
    public function __construct(private DeliveryWorkerRuntime $runtime) {}

    public function create(): DeliveryWorkerRuntime
    {
        return $this->runtime;
    }
}

final readonly class ProcessChildRuntimeBuilder implements ChildRuntimeBuilder
{
    public function __construct(
        private InMemoryDeliveryBackend $backend,
        private MessageCodecs $codecs,
        private CompiledRegistry $registry,
        private HandlerServices $services,
        private DefaultMessageBus $bus,
    ) {}

    public function create(): DeliveryWorkerRuntime
    {
        return new DeliveryWorkerRuntime(
            $this->backend,
            $this->codecs,
            $this->registry,
            $this->services,
            $this->bus,
        );
    }
}

final readonly class ProcessForkResourceReset implements ForkResourceReset
{
    public function __construct(private string $marker) {}

    public function resetAfterFork(): void
    {
        file_put_contents($this->marker, 'reset');
    }
}

final class ForkFailureProcessSystem implements WorkerProcessSystem
{
    private float $time = 1.0;

    public function __construct(private readonly bool $available = true) {}

    public function available(): bool
    {
        return $this->available;
    }

    public function installStopSignals(callable $stop): void {}

    public function fork(): int
    {
        return -1;
    }

    public function currentPid(): int
    {
        return 1_234;
    }

    public function waitNoHang(int $pid): bool
    {
        return true;
    }

    public function signal(int $pid, int $signal): void {}

    public function sleep(int $microseconds): void
    {
        $this->time += $microseconds / 1_000_000;
    }

    public function monotonicTime(): float
    {
        return $this->time;
    }

    public function host(): string
    {
        return 'test-host';
    }
}

final class LifecycleProcessSystem implements WorkerProcessSystem
{
    public int $forks = 0;

    /** @var list<array{int, int}> */
    public array $signals = [];

    private float $time = 1.0;

    /** @param array<int, int> $reapAfterSignalByPid */
    public function __construct(
        private readonly bool $gracefulReap = false,
        private readonly ?int $reapAfterSignal = null,
        private readonly array $reapAfterSignalByPid = [],
    ) {}

    public function available(): bool
    {
        return true;
    }

    public function installStopSignals(callable $stop): void {}

    public function fork(): int
    {
        ++$this->forks;

        return 4_320 + $this->forks;
    }

    public function currentPid(): int
    {
        return 1_234;
    }

    public function waitNoHang(int $pid): bool
    {
        if ($this->gracefulReap) {
            return true;
        }

        $signal = $this->reapAfterSignalByPid[$pid] ?? $this->reapAfterSignal;

        return $signal !== null && \in_array([$pid, $signal], $this->signals, true);
    }

    public function signal(int $pid, int $signal): void
    {
        $this->signals[] = [$pid, $signal];
    }

    public function sleep(int $microseconds): void
    {
        $this->time += $microseconds / 1_000_000;
    }

    public function monotonicTime(): float
    {
        return $this->time;
    }

    public function host(): string
    {
        return 'test-host';
    }
}

#[MessageName('process.command')]
#[Payload]
final readonly class ProcessCommand implements Command
{
    public function __construct(public string $value) {}
}

final readonly class ProcessCommandHandler
{
    public function __construct(private string $marker) {}

    #[Handler]
    #[Delivery(TestWorkerProfile::Default, TestDeliveryPolicy::Default)]
    public function __invoke(ProcessCommand $command): void
    {
        file_put_contents($this->marker, 'handled:' . $command->value);
    }
}
