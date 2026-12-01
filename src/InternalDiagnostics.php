<?php

declare(strict_types=1);

namespace Wolfcharaa\MessageBus\Internal\Diagnostics;

use Wolfcharaa\MessageBus\Diagnostics\DiagnosticAdvice;
use Wolfcharaa\MessageBus\Diagnostics\DiagnosticOwner;

/** @internal Owns the safe actionable meaning of every library diagnostic code. */
final class DiagnosticAdviceCatalog
{
    public static function tryFor(string $code): ?DiagnosticAdvice
    {
        try {
            return self::for($code);
        } catch (\LogicException) {
            return null;
        }
    }

    public static function for(string $code): DiagnosticAdvice
    {
        if (str_starts_with($code, 'MBCLI')) {
            return self::cli($code);
        }
        if (str_starts_with($code, 'MBR')) {
            return self::registry($code);
        }
        if (str_starts_with($code, 'MBC')) {
            return self::configuration($code);
        }
        if (str_starts_with($code, 'MBD')) {
            return self::runtime($code);
        }

        throw new \LogicException('No diagnostic advice is registered for ' . $code . '.');
    }

    private static function registry(string $code): DiagnosticAdvice
    {
        [$owner, $cause, $remediation] = match ($code) {
            'MBR001' => [DiagnosticOwner::BuildRelease, 'The discovered class is not autoloadable, or loading its source threw.', 'Fix the Composer mapping, source declaration, or protected previous cause, then rebuild autoload and the registry.'],
            'MBR002' => [DiagnosticOwner::ApplicationDeveloper, 'A handler method has the wrong attribute count, visibility, or static modifier.', 'Leave exactly one #[Handler] on one public non-static method.'],
            'MBR003' => [DiagnosticOwner::ApplicationDeveloper, 'The handler declares an unsupported parameter count.', 'Declare one required message parameter and, only when needed, one required MessageContext parameter.'],
            'MBR004' => [DiagnosticOwner::ApplicationDeveloper, 'The first handler parameter is not one loadable class implementing exactly one Message role.', 'Use one concrete Composer-loadable message class as the first parameter.'],
            'MBR005' => [DiagnosticOwner::ApplicationDeveloper, 'The optional second handler parameter is not one loadable MessageContext subtype.', 'Type the second parameter with the intended exact MessageContext interface or class, or remove it.'],
            'MBR006' => [DiagnosticOwner::HostIntegrator, 'No exact MessageContext factory is registered for the compiled context type.', 'In the application composition root, map the exact reported context type to its MessageContextFactory before constructing RegistryCompiler, then pass the same resolver to the bus and worker runtime.'],
            'MBR007' => [DiagnosticOwner::ApplicationDeveloper, 'A Command or Event handler does not explicitly return void.', 'Declare an explicit void return type on the durable handler.'],
            'MBR008' => [DiagnosticOwner::ApplicationDeveloper, 'A Query or Request handler has no declared result type.', 'Declare the result type promised by the Query or Request contract.'],
            'MBR009' => [DiagnosticOwner::ApplicationDeveloper, 'A Query handler declares void and therefore cannot return its promised result.', 'Replace void with the promised result type and return a value on every branch.'],
            'MBR010' => [DiagnosticOwner::ApplicationDeveloper, 'An Event handler has no stable subscription identity.', 'Assign a stable, unique subscriptionId in #[Handler].'],
            'MBR011' => [DiagnosticOwner::ApplicationDeveloper, 'A non-Event handler declares the Event-only subscriptionId.', 'Remove subscriptionId; use bindingId only for a Command when needed.'],
            'MBR012' => [DiagnosticOwner::ApplicationDeveloper, 'A durable Command or Event has zero or multiple MessageName attributes.', 'Leave exactly one valid #[MessageName] on the durable message class.'],
            'MBR013' => [DiagnosticOwner::ApplicationDeveloper, 'The message implements zero or multiple MessageBus role interfaces.', 'Make the message implement exactly one of Query, Request, Command, or Event.'],
            'MBR014' => [DiagnosticOwner::ApplicationDeveloper, 'A Query, Request, or Command has zero or multiple valid compiled handlers, often after an earlier declaration error.', 'Fix earlier diagnostics for the same symbol, then make exactly one handler discoverable.'],
            'MBR015' => [DiagnosticOwner::ApplicationDeveloper, 'Several compiled bindings share one target or subscription identity.', 'Give Event subscriptions unique IDs and retain one handler for each non-Event message.'],
            'MBR016' => [DiagnosticOwner::DataMigration, 'Two durable classes claim one persisted decoder identity.', 'Keep the existing durable owner when retained payloads may use the name; give the other class a unique #[MessageName]. Migrate or drain retained payloads before moving ownership.'],
            'MBR017' => [DiagnosticOwner::ApplicationDeveloper, 'A Handler attribute identity violates its stable identifier grammar.', 'Make bindingId and subscriptionId match [a-z0-9][a-z0-9._:-]{2,127}.'],
            'MBR018' => [DiagnosticOwner::ApplicationDeveloper, 'A handler parameter is optional or variadic.', 'Make every handler parameter required and non-variadic.'],
            'MBR019' => [DiagnosticOwner::ApplicationDeveloper, 'The handler message type is an interface, abstract class, or another non-instantiable class.', 'Use a concrete instantiable message DTO as the first handler parameter.'],
            'MBR020' => [DiagnosticOwner::ApplicationDeveloper, 'A MessageName value violates the durable wire-name grammar.', 'Change the new value to match [a-z][a-z0-9._:-]{2,127}; migrate or drain retained payloads before renaming an existing identity.'],
            'MBR021' => [DiagnosticOwner::BuildRelease, 'The registry build environment lacks composer/class-map-generator:^1.8.', 'Install the package in the stage that compiles the registry, or use a class source that does not require it.'],
            'MBR022' => [DiagnosticOwner::BuildRelease, 'The explicitly supplied composer.json is missing, unreadable, or invalid JSON.', 'Correct the exact path, permissions, or JSON syntax.'],
            'MBR023' => [DiagnosticOwner::BuildRelease, 'Production autoload.psr-4 or autoload.classmap is malformed or references a missing root.', 'Correct the root production autoload mapping and ensure every referenced path exists.'],
            'MBR024' => [DiagnosticOwner::BuildRelease, 'Directory traversal or PHP declaration parsing failed.', 'Make the reported roots readable and correct the source or protected previous parser cause.'],
            'MBR025' => [DiagnosticOwner::BuildRelease, 'One FQCN is declared in multiple discovered production files.', 'Remove or rename the duplicate declaration, or exclude the unintended production root.'],
            'MBR026' => [DiagnosticOwner::BuildRelease, 'A declaration does not match its exact PSR-4 namespace and path.', 'Move the file to the expected path or correct its namespace and class name.'],
            'MBR027' => [DiagnosticOwner::BuildRelease, 'Discovered paths differ only by ASCII case and are not portable across filesystems.', 'Use one consistent directory and filename case, then update namespaces and references.'],
            'MBR028' => [DiagnosticOwner::HostIntegrator, 'The bounded discovery scan found no eligible production declarations.', 'Correct roots, namespace prefixes, or exclusions; accept the warning only for an intentionally empty registry.'],
            'MBR029' => [DiagnosticOwner::ApplicationDeveloper, 'A Query, Request, or Event handler declares the Command-only bindingId.', 'Remove bindingId; Event handler identity belongs in subscriptionId.'],
            'MBR030' => [DiagnosticOwner::HostIntegrator, 'Handler-local middleware is missing, unloadable, has the wrong contract, or is unavailable in the handler DI scope.', 'Reference a loadable HandlerMiddleware implementation, register it in handler scope, and rebuild the registry.'],
            'MBR031' => [DiagnosticOwner::BuildRelease, 'Class Discovery could not produce the MessageBus registry candidate set.', 'Correct the explicit Class Discovery source or listener failure, inspect the protected previous cause, and rebuild the registry.'],
            default => throw new \LogicException('No registry diagnostic advice is registered for ' . $code . '.'),
        };

        return new DiagnosticAdvice(
            $owner,
            $cause,
            $remediation,
            match ($code) {
                'MBR006' => 'Resolve factory(reported context type), rebuild the registry, and create that context through the same production runtime composition.',
                'MBR028' => 'Run registry:check again and require only the explicitly accepted empty-registry warning.',
                default => 'Rebuild the registry artifact and run registry:check; this code must no longer be emitted.',
            },
            'Do not start producers or workers until registry verification passes.',
        );
    }

    private static function configuration(string $code): DiagnosticAdvice
    {
        [$owner, $cause, $remediation] = match ($code) {
            'MBC001' => [DiagnosticOwner::HostIntegrator, 'A synchronous Query or Request has a delivery route that runtime will not use.', 'Remove the route or #[Delivery] declaration from the synchronous target.'],
            'MBC002' => [DiagnosticOwner::HostIntegrator, 'An explicitly overridden route map omits a durable Command target.', 'Configure one route for the exact target ID or derive the complete map from the registry.'],
            'MBC004' => [DiagnosticOwner::HostIntegrator, 'A route references a DeliveryPolicyId enum case absent from DeliveryPolicies.', 'Register the exact policy enum case or correct the route.'],
            'MBC005' => [DiagnosticOwner::HostIntegrator, 'An idempotent policy has no atomic IdempotencyRuntime boundary.', 'Compose an atomic IdempotencyRuntime into the durable transaction or deliberately use a non-idempotent policy.'],
            'MBC006' => [DiagnosticOwner::HostIntegrator, 'Lost-attempt retry is enabled for a non-idempotent policy.', 'Enable stable idempotency with an atomic boundary or disable retryLostAttempts.'],
            'MBC007' => [DiagnosticOwner::HostIntegrator, 'An identity resolver references a target absent from the compiled registry.', 'Remove or correct the stale target ID, or restore the intended target to discovery.'],
            'MBC008' => [DiagnosticOwner::HostIntegrator, 'An idempotent target has no resolver registered for its exact target ID.', 'Register a target-scoped idempotency identity resolver for the reported target.'],
            'MBC009' => [DiagnosticOwner::ApplicationDeveloper, 'A durable Command handler has no single compiled Delivery declaration.', 'Add exactly one #[Delivery(profile, policy)] to the Command handler and rebuild the artifact.'],
            'MBC010' => [DiagnosticOwner::ApplicationDeveloper, 'A Command or Event handler declares multiple Delivery attributes.', 'Leave exactly one #[Delivery] on a Command and no more than one on an Event.'],
            'MBC011' => [DiagnosticOwner::ApplicationDeveloper, 'A synchronous Query or Request declares a Delivery route.', 'Remove #[Delivery] or the loaded route from the synchronous handler and rebuild the artifact.'],
            'MBC012' => [DiagnosticOwner::ApplicationDeveloper, 'Delivery arguments are not valid application enum cases implementing the required IDs.', 'Pass backed application enum cases implementing WorkerProfileId and DeliveryPolicyId, then rebuild the artifact.'],
            'MBC013' => [DiagnosticOwner::HostIntegrator, 'A route references a WorkerProfileId enum case absent from WorkerProfiles.', 'Register the exact profile enum case or correct the route.'],
            default => throw new \LogicException('No configuration diagnostic advice is registered for ' . $code . '.'),
        };

        return new DiagnosticAdvice(
            $owner,
            $cause,
            $remediation,
            'Run registry:check and doctor; the runtime plan must be valid before producers or workers start.',
            'Do not retry a delivery or start runtime processes until composition verification passes.',
        );
    }

    private static function runtime(string $code): DiagnosticAdvice
    {
        return match ($code) {
            'MBD001' => new DiagnosticAdvice(DiagnosticOwner::ApplicationDeveloper, 'Synchronous dispatch returned no result because a handler, middleware, DI, or another invoked boundary threw.', 'Inspect and correct the original throwable preserved for the caller or RuntimeFailureSink.', 'Repeat the same dispatch through the public bus and require the expected result without dispatch_failed.', 'Do not retry automatically; follow the corrected boundary and its effect/idempotency contract.'),
            'MBD101' => new DiagnosticAdvice(DiagnosticOwner::DataMigration, 'A retained payload failed codec identity, fingerprint, size/depth, or decode validation before handler invocation.', 'Restore a compatible decoder or explicitly migrate or drain retained payloads; change limits only after validating resource risk.', 'Validate the retained payload with the target build and confirm decode succeeds before any handler runs.', 'Do not retry unchanged payload bytes against the same incompatible decoder.'),
            'MBD102' => new DiagnosticAdvice(DiagnosticOwner::BuildRelease, 'A retained target is absent from or incompatible with the compiled registry/build.', 'Deploy the matching artifact or explicitly migrate or drain the retained target identity.', 'Run doctor with the expected build and confirm the target resolves before recovery.', 'Do not blindly retarget or replay the retained delivery.'),
            'MBD103' => new DiagnosticAdvice(DiagnosticOwner::HostIntegrator, 'The exact MessageContext factory or one of its dependencies threw before handler invocation.', 'Correct the registered factory and its protected previous cause.', 'Create the context for the reported binding through the same runtime composition and require success.', 'Do not retry until context creation succeeds; the handler has not run.'),
            'MBD104' => new DiagnosticAdvice(DiagnosticOwner::HostIntegrator, 'The DI container could not resolve the compiled handler or its policy/local middleware.', 'Register the requested service and dependencies in the handler scope; preserve the original container exception.', 'Resolve the reported target through the production container and run doctor before retrying.', 'Do not retry until dependency resolution succeeds; the handler has not run.'),
            'MBD105' => new DiagnosticAdvice(DiagnosticOwner::ApplicationDeveloper, 'The resolved application handler threw during message processing.', 'Correct the original handler or external-service cause and classify the failure as terminal or retryable.', 'Run the handler scenario with the same business identity and confirm the expected result and side effects.', 'Retry only when policy permits it and repeated effects are idempotent or reconciled.'),
            'MBD106' => new DiagnosticAdvice(DiagnosticOwner::HostIntegrator, 'Identity resolution or the atomic idempotency boundary failed.', 'Correct the target-scoped resolver, stable identity, and transaction/connection boundary.', 'Repeat identity resolution and the atomic boundary with the same intent and confirm one committed result.', 'Do not retry until idempotency state is known and the same identity is preserved.'),
            'MBD107' => new DiagnosticAdvice(DiagnosticOwner::ApplicationDeveloper, 'The application failure classifier threw while classifying a separate primary failure.', 'Make the classifier return a supported category for expected inputs and inspect related_failure_class separately.', 'Replay classification with the preserved primary failure and require a deterministic category without throwing.', 'Do not infer retryability from the classifier failure; apply the configured safe default to the primary failure.'),
            'MBD108' => new DiagnosticAdvice(DiagnosticOwner::OperatorInfrastructure, 'Persisting the failed-delivery outcome failed after a primary processing failure.', 'Restore backend connectivity, schema, and permissions, then reconcile actual delivery/attempt state.', 'Read the delivery and attempt from the backend and confirm one authoritative settled or recoverable state.', 'Outcome is unknown until reconciliation; do not replay blindly.'),
            'MBD109' => new DiagnosticAdvice(DiagnosticOwner::OperatorInfrastructure, 'The worker supervisor could not create a child process.', 'Restore pcntl support, process capacity, permissions, and the reported worker/profile configuration.', 'Start the supervisor and confirm a child reaches the expected worker profile.', 'Retry process creation only after the operating-system cause is corrected.'),
            'MBD110' => new DiagnosticAdvice(DiagnosticOwner::OperatorInfrastructure, 'Lease recovery found that this worker no longer owns the delivery attempt.', 'Honor the current backend owner; correct clocks, lease duration, worker identity, or stalled-worker recovery configuration.', 'Confirm the old worker is fenced and only the current owner can settle the attempt.', 'The old worker must not continue or settle; recover only through fenced idempotent policy.'),
            'MBD111' => new DiagnosticAdvice(DiagnosticOwner::OperatorInfrastructure, 'The durable backend did not confirm acceptance of a Command or Event delivery.', 'Correct backend connectivity, schema, constraints, permissions, or availability and inspect CommandNotAccepted.', 'Check by message/delivery identity whether acceptance occurred before dispatching again.', 'Retry dispatch only after proving the delivery was not already accepted.'),
            default => throw new \LogicException('No runtime diagnostic advice is registered for ' . $code . '.'),
        };
    }

    private static function cli(string $code): DiagnosticAdvice
    {
        return match ($code) {
            'MBCLI001' => new DiagnosticAdvice(DiagnosticOwner::OperatorInfrastructure, 'A command option, identifier, or constructed value failed validation.', 'Read command help and correct the reported value for stage and subject.', 'Repeat the command with valid input and require its documented success exit code.', 'Retry is safe after input correction because the rejected command did not perform the requested mutation.'),
            'MBCLI002' => new DiagnosticAdvice(DiagnosticOwner::OperatorInfrastructure, 'The requested mutation conflicts with current retained state or revision.', 'Re-read status or revision and perform only a transition allowed from that state.', 'Confirm the current state, then repeat only if the mutation remains valid.', 'Do not bypass the state guard or retry against a stale revision.'),
            'MBCLI003' => new DiagnosticAdvice(DiagnosticOwner::OperatorInfrastructure, 'A PDO-backed command operation failed.', 'Use stage and subject to inspect protected backend logs, then restore connectivity, schema, migrations, permissions, or availability.', 'Repeat the read-only preflight or command and require its documented success exit code.', 'Retry only after backend health and state are known.'),
            'MBCLI004' => new DiagnosticAdvice(DiagnosticOwner::HostIntegrator, 'An unexpected exception escaped input, state-conflict, and PDO classification.', 'Use stage, subject, and exception_type to inspect protected application logs; isolate host bootstrap and adapters before reporting a library defect.', 'Reproduce through the public API or supported CLI without the failing host wrapper.', 'Do not retry blindly while the failure and effect state are unknown.'),
            default => throw new \LogicException('No CLI diagnostic advice is registered for ' . $code . '.'),
        };
    }
}
