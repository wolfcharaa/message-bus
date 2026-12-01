<?php

declare(strict_types=1);

namespace Wolfcharaa\MessageBus\Tests;

use PHPUnit\Framework\TestCase;
use Wolfcharaa\ClassDiscovery\DescribedDiscoverySource;
use Wolfcharaa\ClassDiscovery\DiscoveredClass;
use Wolfcharaa\ClassDiscovery\DiscoveryFailed;
use Wolfcharaa\ClassDiscovery\DiscoveryResource;
use Wolfcharaa\ClassDiscovery\DiscoverySourceDescription;
use Wolfcharaa\ClassDiscovery\MatchCollection;
use Wolfcharaa\ClassDiscovery\SourceCollector;
use Wolfcharaa\ClassDiscovery\TypeMatch;
use Wolfcharaa\ClassDiscovery\TypeTarget;
use Wolfcharaa\MessageBus\Attribute\Handler;
use Wolfcharaa\MessageBus\Bridge\ClassDiscovery\ClassDiscoveryRegistrySource;
use Wolfcharaa\MessageBus\Bridge\ClassDiscovery\Internal\MessageRegistryCandidateListener;
use Wolfcharaa\MessageBus\Contract\Query;
use Wolfcharaa\MessageBus\Exception\InvalidMessageBusConfiguration;
use Wolfcharaa\MessageBus\Registry\ExplicitClassSource;
use Wolfcharaa\MessageBus\Registry\RegistryArtifactLoader;
use Wolfcharaa\MessageBus\Registry\RegistryClassCandidate;
use Wolfcharaa\MessageBus\Registry\RegistryCompiler;
use Wolfcharaa\MessageBus\Registry\RegistryRefreshPolicy;

final class ClassDiscoveryRegistrySourceTest extends TestCase
{
    /** @return list<string> */
    public static function diagnosticCodes(): array
    {
        return ['MBR031'];
    }

    public function testDiscoversMessageAndHandlerCandidatesOnceInStableOrder(): void
    {
        $source = new TestDescribedDiscoverySource([
            ClassDiscoveryUnrelated::class,
            ClassDiscoveryQueryHandler::class,
            ClassDiscoveryQuery::class,
        ]);

        $result = (new ClassDiscoveryRegistrySource($source))->discover();

        self::assertSame([
            ClassDiscoveryQuery::class,
            ClassDiscoveryQueryHandler::class,
        ], array_map(
            static fn(RegistryClassCandidate $candidate): string => $candidate->class,
            $result->candidates,
        ));
        self::assertSame(1, $source->collectCalls);
        self::assertSame([], $result->diagnostics);
        $compiler = new RegistryCompiler();
        $registry = $compiler->compile(new ClassDiscoveryRegistrySource($source))->requireRegistry();
        $legacy = $compiler->compile(new ExplicitClassSource([
            ClassDiscoveryQuery::class,
            ClassDiscoveryQueryHandler::class,
        ]))->requireRegistry();
        self::assertSame($legacy->fingerprint, $registry->fingerprint);
    }

    public function testDescribesRefreshResourcesWithoutCollectingClasses(): void
    {
        $file = __FILE__;
        $directory = __DIR__;
        $source = new TestDescribedDiscoverySource(
            [ClassDiscoveryQuery::class],
            [new DiscoveryResource($directory, true), new DiscoveryResource($file, false)],
            'bridge:test:v1',
        );

        $resources = (new ClassDiscoveryRegistrySource($source))->resources();

        self::assertSame('bridge:test:v1', $resources->configurationFingerprint);
        $canonicalFile = realpath($file);
        $canonicalDirectory = realpath($directory);
        self::assertIsString($canonicalFile);
        self::assertIsString($canonicalDirectory);
        self::assertSame([str_replace('\\', '/', $canonicalFile)], $resources->files);
        self::assertSame([str_replace('\\', '/', $canonicalDirectory)], $resources->directories);
        self::assertSame(0, $source->collectCalls);
        self::assertSame(1, $source->describeCalls);
    }

    public function testWhenStaleReusesFreshArtifactAndRebuildsAfterResourceChange(): void
    {
        $directory = sys_get_temp_dir() . '/message-bus-class-discovery-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($directory, 0o777, true));
        $resource = $directory . '/source-state.txt';
        $artifact = $directory . '/registry.json';
        file_put_contents($resource, 'one');
        $source = new TestDescribedDiscoverySource(
            [ClassDiscoveryQuery::class, ClassDiscoveryQueryHandler::class],
            [new DiscoveryResource($resource, false)],
        );
        $adapter = new ClassDiscoveryRegistrySource($source);
        $loader = new RegistryArtifactLoader();

        try {
            $first = $loader->load($artifact, RegistryRefreshPolicy::WhenStale, $adapter, 'test-build');
            $second = $loader->load($artifact, RegistryRefreshPolicy::WhenStale, $adapter, 'test-build');

            self::assertSame($first->fingerprint, $second->fingerprint);
            self::assertSame(1, $source->collectCalls);

            file_put_contents($resource, 'two');
            $third = $loader->load($artifact, RegistryRefreshPolicy::WhenStale, $adapter, 'test-build');

            self::assertSame($first->fingerprint, $third->fingerprint);
            self::assertSame(2, $source->collectCalls);
        } finally {
            $paths = glob($directory . '/*');
            if ($paths === false) {
                $paths = [];
            }
            foreach ($paths as $path) {
                unlink($path);
            }
            rmdir($directory);
        }
    }

    public function testDiscoveryFailureBecomesSafeDiagnosticAndRemainsPreviousCause(): void
    {
        $sourceFailure = new \RuntimeException('private source failure details');
        $adapter = new ClassDiscoveryRegistrySource(new TestDescribedDiscoverySource(
            [ClassDiscoveryQuery::class],
            failure: $sourceFailure,
        ));

        $result = $adapter->discover();

        self::assertCount(1, $result->diagnostics);
        self::assertSame('MBR031', $result->diagnostics[0]->code);
        self::assertStringContainsString('CD010', $result->diagnostics[0]->actual ?? '');
        self::assertStringNotContainsString($sourceFailure->getMessage(), $result->diagnostics[0]->message);
        self::assertInstanceOf(DiscoveryFailed::class, $result->primaryCause);
        self::assertSame($sourceFailure, $result->primaryCause->getPrevious());

        try {
            (new RegistryCompiler())->compile($adapter)->requireRegistry();
            self::fail('Discovery failure unexpectedly produced a registry.');
        } catch (InvalidMessageBusConfiguration $failure) {
            self::assertInstanceOf(DiscoveryFailed::class, $failure->getPrevious());
            self::assertSame($sourceFailure, $failure->getPrevious()->getPrevious());
        }
    }

    public function testCandidateListenerRejectsReadingBeforeFinalization(): void
    {
        $listener = new MessageRegistryCandidateListener();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('MessageBus registry candidates are not finalized.');

        $listener->candidates();
    }

    public function testCandidateListenerRejectsDeliveryAfterFinalization(): void
    {
        $listener = new MessageRegistryCandidateListener();
        $listener->finalize();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('MessageBus registry candidates are already finalized.');

        $listener->listen(
            new DiscoveredClass(new \ReflectionClass(ClassDiscoveryQuery::class), __FILE__),
            new MatchCollection([new TypeMatch(new TypeTarget(ClassDiscoveryQuery::class))]),
        );
    }
}

/** @implements Query<string> */
final readonly class ClassDiscoveryQuery implements Query {}

final readonly class ClassDiscoveryQueryHandler
{
    #[Handler]
    public function __invoke(ClassDiscoveryQuery $query): string
    {
        return $query::class;
    }
}

final class ClassDiscoveryUnrelated {}

final class TestDescribedDiscoverySource implements DescribedDiscoverySource
{
    public int $collectCalls = 0;

    public int $describeCalls = 0;

    /**
     * @param list<class-string> $classes
     * @param list<DiscoveryResource> $resources
     */
    public function __construct(
        private readonly array $classes,
        private readonly array $resources = [],
        private readonly string $configurationFingerprint = 'bridge:test',
        private readonly ?\Throwable $failure = null,
    ) {}

    public function collect(SourceCollector $collector): void
    {
        ++$this->collectCalls;
        if ($this->failure instanceof \Throwable) {
            throw $this->failure;
        }
        foreach ($this->classes as $class) {
            $collector->autoload($class);
        }
    }

    public function describe(): DiscoverySourceDescription
    {
        ++$this->describeCalls;

        return new DiscoverySourceDescription($this->configurationFingerprint, $this->resources);
    }
}
