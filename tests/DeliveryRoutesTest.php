<?php

declare(strict_types=1);

namespace Wolfcharaa\MessageBus\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Wolfcharaa\MessageBus\Attribute\Delivery;
use Wolfcharaa\MessageBus\Attribute\Handler;
use Wolfcharaa\MessageBus\Attribute\MessageName;
use Wolfcharaa\MessageBus\Contract\Command;
use Wolfcharaa\MessageBus\Contract\Event;
use Wolfcharaa\MessageBus\Contract\Query;
use Wolfcharaa\MessageBus\Exception\InvalidMessageBusConfiguration;
use Wolfcharaa\MessageBus\Registry\ExplicitClassSource;
use Wolfcharaa\MessageBus\Registry\RegistryArtifact;
use Wolfcharaa\MessageBus\Registry\RegistryCompiler;
use Wolfcharaa\MessageBus\Registry\RegistryDiagnostic;
use Wolfcharaa\MessageBus\Routing\DeliveryRoutes;

final class DeliveryRoutesTest extends TestCase
{
    public function testRoutesAreBuiltFromExactCompiledHandlerMethods(): void
    {
        $registry = (new RegistryCompiler())->compile(new ExplicitClassSource([
            AttributedCommand::class,
            AttributedCommandHandler::class,
            AttributedEvent::class,
            AttributedEventHandler::class,
            UnroutedQuery::class,
            UnroutedQueryHandler::class,
        ]))->requireRegistry();

        $routes = DeliveryRoutes::fromRegistry($registry);
        $commandBinding = $registry->handlersFor(new AttributedCommand())[0];
        $eventBinding = $registry->handlersFor(new AttributedEvent())[0];
        $queryBinding = $registry->handlersFor(new UnroutedQuery())[0];

        self::assertSame(TestWorkerProfile::Command, $routes->route($commandBinding)->profile);
        self::assertSame(TestDeliveryPolicy::Command, $routes->route($commandBinding)->policy);
        self::assertFalse($routes->has($eventBinding));
        self::assertFalse($routes->has($queryBinding));
    }

    public function testRoutesCanBeRebuiltFromARegistryArtifactWithoutDirectoryDiscovery(): void
    {
        $compiled = (new RegistryCompiler())->compile(new ExplicitClassSource([
            AttributedCommand::class,
            AttributedCommandHandler::class,
        ]))->requireRegistry();
        $loaded = RegistryArtifact::fromJson(
            RegistryArtifact::fromRegistry($compiled, 'routes-test')->toJson(),
        )->registry();

        $binding = $loaded->handlersFor(new AttributedCommand())[0];
        $route = DeliveryRoutes::fromRegistry($loaded)->route($binding);

        self::assertSame($compiled->fingerprint, $loaded->fingerprint);
        self::assertSame(TestWorkerProfile::Command, $route->profile);
        self::assertSame(TestDeliveryPolicy::Command, $route->policy);
    }

    public function testLegacyArtifactWithoutCompiledRouteRequiresAnExplicitRebuild(): void
    {
        $artifact = new RegistryArtifact('artifact-fingerprint', [[
            'id' => 'command.legacy-artifact-route',
            'message_class' => AttributedCommand::class,
            'role' => 'command',
            'handler_class' => AttributedCommandHandler::class,
            'handler_method' => '__invoke',
            'context_class' => null,
            'subscription_id' => null,
            'middleware' => [],
        ]], 'artifact-test', 'unchecked-in-memory-hash');

        try {
            DeliveryRoutes::fromRegistry($artifact->registry());
            self::fail('Artifact without a compiled delivery route was accepted.');
        } catch (InvalidMessageBusConfiguration $failure) {
            self::assertCount(1, $failure->diagnostics);
            self::assertSame('MBC009', $failure->diagnostics[0]->code);
            self::assertSame('command.legacy-artifact-route', $failure->diagnostics[0]->symbol);
            self::assertStringContainsString(
                AttributedCommandHandler::class . '::__invoke',
                (string) $failure->diagnostics[0]->expected,
            );
            self::assertStringContainsString('rebuild the registry artifact', (string) $failure->diagnostics[0]->actual);
            self::assertNull($failure->getPrevious());
        }
    }

    public function testLoadedSynchronousBindingWithRouteIsRejected(): void
    {
        $artifact = new RegistryArtifact('artifact-fingerprint', [[
            'id' => UnroutedQuery::class,
            'message_class' => UnroutedQuery::class,
            'role' => 'query',
            'handler_class' => UnroutedQueryHandler::class,
            'handler_method' => '__invoke',
            'context_class' => null,
            'subscription_id' => null,
            'middleware' => [],
            'delivery_profile_class' => TestWorkerProfile::class,
            'delivery_profile_case' => TestWorkerProfile::Default->name,
            'delivery_profile_value' => TestWorkerProfile::Default->value,
            'delivery_policy_class' => TestDeliveryPolicy::class,
            'delivery_policy_case' => TestDeliveryPolicy::Default->name,
            'delivery_policy_value' => TestDeliveryPolicy::Default->value,
        ]], 'artifact-test', 'unchecked-in-memory-hash');

        try {
            DeliveryRoutes::fromRegistry($artifact->registry());
            self::fail('Synchronous artifact binding with a delivery route was accepted.');
        } catch (InvalidMessageBusConfiguration $failure) {
            self::assertCount(1, $failure->diagnostics);
            self::assertSame('MBC011', $failure->diagnostics[0]->code);
            self::assertSame(UnroutedQuery::class, $failure->diagnostics[0]->symbol);
            self::assertStringContainsString(
                UnroutedQueryHandler::class . '::__invoke',
                (string) $failure->diagnostics[0]->expected,
            );
            self::assertStringContainsString(TestWorkerProfile::class . '::Default', (string) $failure->diagnostics[0]->actual);
        }
    }

    /**
     * @param list<class-string> $classes
     * @param class-string<\Throwable>|null $causeClass
     */
    #[DataProvider('provideEveryInvalidDeliveryDeclarationHasAnExactActionableDiagnosticCases')]
    public function testEveryInvalidDeliveryDeclarationHasAnExactActionableDiagnostic(
        array $classes,
        string $code,
        string $symbol,
        string $expected,
        string $actual,
        ?string $causeClass,
    ): void {
        $result = (new RegistryCompiler())->compile(new ExplicitClassSource($classes));
        self::assertFalse($result->isValid());

        try {
            $result->requireRegistry();
            self::fail('Invalid delivery declaration did not fail with ' . $code . '.');
        } catch (InvalidMessageBusConfiguration $failure) {
            $matches = array_values(array_filter(
                $failure->diagnostics,
                static fn(RegistryDiagnostic $diagnostic): bool => $diagnostic->code === $code,
            ));
            self::assertCount(1, $matches);
            $diagnostic = $matches[0];
            self::assertSame($code, $diagnostic->code);
            self::assertSame('target', $diagnostic->subjectKind);
            self::assertSame($symbol, $diagnostic->symbol);
            self::assertSame($expected, $diagnostic->expected);
            self::assertSame($actual, $diagnostic->actual);
            self::assertSame($causeClass, $diagnostic->causeClass);
            self::assertStringContainsString('[' . $code . ']', $diagnostic->message);
            self::assertStringContainsString($symbol, $diagnostic->message);
            self::assertStringContainsString($expected, $diagnostic->message);
            self::assertStringContainsString($actual, $diagnostic->message);
            self::assertStringContainsString('[' . $code . ']', $failure->getMessage());
            self::assertStringContainsString((string) $diagnostic->summary, $failure->getMessage());
            self::assertStringContainsString((string) $diagnostic->remediation, $failure->getMessage());
            if ($causeClass === null) {
                self::assertNull($failure->getPrevious());
            } else {
                self::assertInstanceOf($causeClass, $failure->getPrevious());
            }
        }
    }

    /** @return iterable<string, array{list<class-string>, string, string, string, string, class-string<\Throwable>|null}> */
    public static function provideEveryInvalidDeliveryDeclarationHasAnExactActionableDiagnosticCases(): iterable
    {
        $missingMethod = MissingDeliveryHandler::class . '::__invoke';
        yield 'MBC009 missing route' => [[
            MissingDeliveryCommand::class,
            MissingDeliveryHandler::class,
        ], 'MBC009', 'command.missing-delivery',
            'exactly one #[Delivery] attribute on Command handler ' . $missingMethod,
            'no #[Delivery] attribute is declared on ' . $missingMethod,
            null,
        ];

        $duplicateMethod = DuplicateDeliveryHandler::class . '::__invoke';
        yield 'MBC010 duplicate route' => [[
            DuplicateDeliveryCommand::class,
            DuplicateDeliveryHandler::class,
        ], 'MBC010', 'command.duplicate-delivery',
            'at most one #[Delivery] attribute on handler ' . $duplicateMethod . '; Command requires exactly one',
            '2 #[Delivery] attributes declared on ' . $duplicateMethod,
            null,
        ];

        $queryMethod = DeliveryQueryHandler::class . '::__invoke';
        yield 'MBC011 synchronous role' => [[
            DeliveryQuery::class,
            DeliveryQueryHandler::class,
        ], 'MBC011', DeliveryQuery::class,
            'no #[Delivery] attribute on query handler ' . $queryMethod,
            '1 #[Delivery] attribute(s) declared on ' . $queryMethod,
            null,
        ];

        $invalidMethod = InvalidDeliveryHandler::class . '::__invoke';
        yield 'MBC012 invalid attribute' => [[
            InvalidDeliveryCommand::class,
            InvalidDeliveryHandler::class,
        ], 'MBC012', 'command.invalid-delivery',
            'a valid #[Delivery] attribute on handler ' . $invalidMethod,
            'attribute construction threw InvalidArgumentException: Delivery policy '
                . IntegerDeliveryPolicy::class . '::Invalid must be backed by a non-empty string; got int.',
            \InvalidArgumentException::class,
        ];

        $invalidProfileMethod = InvalidDeliveryProfileHandler::class . '::__invoke';
        yield 'MBC012 invalid worker profile' => [[
            InvalidDeliveryProfileCommand::class,
            InvalidDeliveryProfileHandler::class,
        ], 'MBC012', 'command.invalid-delivery-profile',
            'a valid #[Delivery] attribute on handler ' . $invalidProfileMethod,
            'attribute construction threw InvalidArgumentException: Delivery profile '
                . IntegerWorkerProfile::class . '::Invalid must be backed by a non-empty string; got int.',
            \InvalidArgumentException::class,
        ];
    }

    /** @return list<string> */
    public static function diagnosticCodes(): array
    {
        return ['MBC009', 'MBC010', 'MBC011', 'MBC012'];
    }
}

#[MessageName('test.attributed-command')]
final readonly class AttributedCommand implements Command {}

final readonly class AttributedCommandHandler
{
    #[Handler(bindingId: 'command.attributed')]
    #[Delivery(TestWorkerProfile::Command, TestDeliveryPolicy::Command)]
    public function __invoke(AttributedCommand $command): void {}
}

#[MessageName('test.attributed-event')]
final readonly class AttributedEvent implements Event {}

final readonly class AttributedEventHandler
{
    #[Handler(subscriptionId: 'event.attributed')]
    public function __invoke(AttributedEvent $event): void {}
}

/** @implements Query<string> */
final readonly class UnroutedQuery implements Query {}

final readonly class UnroutedQueryHandler
{
    #[Handler]
    public function __invoke(UnroutedQuery $query): string
    {
        return $query::class;
    }
}

#[MessageName('test.missing-delivery')]
final readonly class MissingDeliveryCommand implements Command {}

final readonly class MissingDeliveryHandler
{
    #[Handler(bindingId: 'command.missing-delivery')]
    public function __invoke(MissingDeliveryCommand $command): void {}
}

#[MessageName('test.duplicate-delivery')]
final readonly class DuplicateDeliveryCommand implements Command {}

final readonly class DuplicateDeliveryHandler
{
    #[Handler(bindingId: 'command.duplicate-delivery')]
    #[Delivery(TestWorkerProfile::Default, TestDeliveryPolicy::Default)]
    #[Delivery(TestWorkerProfile::Default, TestDeliveryPolicy::Default)]
    public function __invoke(DuplicateDeliveryCommand $command): void {}
}

/** @implements Query<string> */
final readonly class DeliveryQuery implements Query {}

final readonly class DeliveryQueryHandler
{
    #[Handler]
    #[Delivery(TestWorkerProfile::Default, TestDeliveryPolicy::Default)]
    public function __invoke(DeliveryQuery $query): string
    {
        return $query::class;
    }
}

#[MessageName('test.invalid-delivery')]
final readonly class InvalidDeliveryCommand implements Command {}

final readonly class InvalidDeliveryHandler
{
    #[Handler(bindingId: 'command.invalid-delivery')]
    #[Delivery(TestWorkerProfile::Default, IntegerDeliveryPolicy::Invalid)]
    public function __invoke(InvalidDeliveryCommand $command): void {}
}

#[MessageName('test.invalid-delivery-profile')]
final readonly class InvalidDeliveryProfileCommand implements Command {}

final readonly class InvalidDeliveryProfileHandler
{
    #[Handler(bindingId: 'command.invalid-delivery-profile')]
    #[Delivery(IntegerWorkerProfile::Invalid, TestDeliveryPolicy::Default)]
    public function __invoke(InvalidDeliveryProfileCommand $command): void {}
}
