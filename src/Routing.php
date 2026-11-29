<?php

declare(strict_types=1);

namespace Wolfcharaa\MessageBus\Routing;

use Wolfcharaa\MessageBus\Delivery\DeliveryPolicies;
use Wolfcharaa\MessageBus\Delivery\DeliveryPolicyId;
use Wolfcharaa\MessageBus\Exception\InvalidMessageBusConfiguration;
use Wolfcharaa\MessageBus\Idempotency\IdempotencyRuntime;
use Wolfcharaa\MessageBus\Internal\Registry\RegistryDiagnosticFactory;
use Wolfcharaa\MessageBus\Registry\CompiledRegistry;
use Wolfcharaa\MessageBus\Registry\HandlerBinding;
use Wolfcharaa\MessageBus\Registry\MessageRole;
use Wolfcharaa\MessageBus\Registry\RegistryDiagnostic;
use Wolfcharaa\MessageBus\Registry\RegistryValidationRule;
use Wolfcharaa\MessageBus\Worker\WorkerProfileId;
use Wolfcharaa\MessageBus\Worker\WorkerProfiles;

/**
 *  Immutable route for one independently tracked target.
 *
 * @api application
 */
final readonly class DeliveryRoute
{
    public function __construct(
        public WorkerProfileId $profile,
        public DeliveryPolicyId $policy,
    ) {
        if (!\is_string($this->profile->value) || $this->profile->value === '') {
            throw new \InvalidArgumentException(
                'DeliveryRoute profile ' . $this->profile::class . '::' . $this->profile->name
                . ' must be backed by a non-empty string; got ' . get_debug_type($this->profile->value) . '.',
            );
        }
        if (!\is_string($this->policy->value) || $this->policy->value === '') {
            throw new \InvalidArgumentException(
                'DeliveryRoute policy ' . $this->policy::class . '::' . $this->policy->name
                . ' must be backed by a non-empty string; got ' . get_debug_type($this->policy->value) . '.',
            );
        }
    }

    /** Stable queue discriminator used only at persistence/runtime boundaries. */
    public function profileValue(): string
    {
        return $this->profile->value;
    }
}

/**
 *  Complete deterministic route map; no environment fallback occurs at runtime.
 *
 * @api application
 */
final readonly class DeliveryRoutes
{
    /** @param array<string, DeliveryRoute> $routes Binding ID to route. */
    public function __construct(private array $routes) {}

    /**
     * Builds the complete route map from the exact methods in a compiled registry.
     *
     * @throws InvalidMessageBusConfiguration when a loaded binding has no compiled
     *         route or contains a route for a synchronous role
     */
    public static function fromRegistry(CompiledRegistry $registry): self
    {
        $routes = [];
        $diagnostics = [];

        foreach ($registry->bindings() as $bindings) {
            foreach ($bindings as $binding) {
                $methodSymbol = $binding->handlerClass . '::' . $binding->method;

                if ($binding->role === MessageRole::Query || $binding->role === MessageRole::Request) {
                    if ($binding->deliveryRoute instanceof DeliveryRoute) {
                        $diagnostics[] = RegistryDiagnosticFactory::error(
                            'MBC011',
                            'A Query or Request binding contains a delivery route that synchronous dispatch will not use.',
                            $binding->id,
                            'no compiled delivery route for ' . $binding->role->value . ' handler ' . $methodSymbol,
                            'compiled durable route profile=' . self::reference($binding->deliveryRoute->profile)
                                . ', policy=' . self::reference($binding->deliveryRoute->policy),
                            subjectKind: 'target',
                        );
                    }

                    continue;
                }

                if ($binding->role === MessageRole::Command
                    && !$binding->deliveryRoute instanceof DeliveryRoute) {
                    $diagnostics[] = RegistryDiagnosticFactory::error(
                        'MBC009',
                        'A Command binding has no compiled durable delivery route.',
                        $binding->id,
                        'one compiled durable route from #[Delivery] on Command handler ' . $methodSymbol,
                        'the compiled binding contains no delivery route; rebuild the registry artifact',
                        subjectKind: 'target',
                    );

                    continue;
                }
                if ($binding->deliveryRoute instanceof DeliveryRoute) {
                    $routes[$binding->id] = $binding->deliveryRoute;
                }
            }
        }

        if ($diagnostics !== []) {
            throw new InvalidMessageBusConfiguration(
                'MessageBus delivery route discovery failed with ' . \count($diagnostics) . ' error(s): '
                    . implode(' | ', array_map(
                        static fn(RegistryDiagnostic $diagnostic): string => $diagnostic->message,
                        $diagnostics,
                    )),
                $diagnostics,
            );
        }

        return new self($routes);
    }

    public function route(HandlerBinding $binding): DeliveryRoute
    {
        return $this->routes[$binding->id]
            ?? throw new \LogicException('No DeliveryRoute is configured for target ' . $binding->id . '.');
    }

    public function has(HandlerBinding $binding): bool
    {
        return isset($this->routes[$binding->id]);
    }

    private static function reference(\BackedEnum $id): string
    {
        return $id::class . '::' . $id->name . ' ("' . $id->value . '")';
    }
}

/**
 * Validates the complete route, policy and target-scoped idempotency plan.
 *
 * Add this rule to RegistryCompiler in the application composition root.
 *
 * @api tooling
 */
final readonly class RuntimeConfigurationRule implements RegistryValidationRule
{
    public function __construct(
        private DeliveryRoutes $routes,
        private DeliveryPolicies $policies,
        private WorkerProfiles $profiles,
        private ?IdempotencyRuntime $idempotency = null,
    ) {}

    public function validate(CompiledRegistry $registry): array
    {
        $diagnostics = [];
        $targets = [];
        foreach ($registry->bindings() as $bindings) {
            foreach ($bindings as $binding) {
                $targets[$binding->id] = true;
                if ($binding->role === MessageRole::Query || $binding->role === MessageRole::Request) {
                    if ($this->routes->has($binding)) {
                        $route = $this->routes->route($binding);
                        $diagnostics[] = $this->error(
                            'MBC001',
                            'An inline Query or Request target has a DeliveryRoute that runtime dispatch will not use.',
                            $binding->id,
                            expected: 'no DeliveryRoute for a ' . $binding->role->value . ' target',
                            actual: 'durable route profile=' . $this->reference($route->profile)
                                . ', policy=' . $this->reference($route->policy),
                        );
                    }

                    continue;
                }
                if ($binding->role === MessageRole::Command && !$this->routes->has($binding)) {
                    $diagnostics[] = $this->error(
                        'MBC002',
                        'A Command target has no configured durable DeliveryRoute.',
                        $binding->id,
                        expected: 'one durable DeliveryRoute for this command target',
                        actual: 'no route is configured',
                    );

                    continue;
                }
                if (!$this->routes->has($binding)) {
                    continue;
                }
                $route = $this->routes->route($binding);
                if (!$this->profiles->has($route->profile)) {
                    $diagnostics[] = $this->error(
                        'MBC013',
                        'A durable route references a worker profile that is not registered.',
                        $binding->id,
                        expected: 'profile ' . $this->reference($route->profile)
                            . ' registered in WorkerProfiles',
                        actual: 'profile is not registered; available profiles: '
                            . ($this->profiles->references() === []
                                ? 'none'
                                : implode(', ', $this->profiles->references())),
                    );
                }
                if (!$this->policies->has($route->policy)) {
                    $diagnostics[] = $this->error(
                        'MBC004',
                        'A durable route references a DeliveryPolicy that is not registered.',
                        $binding->id,
                        expected: 'policy ' . $this->reference($route->policy)
                            . ' registered in DeliveryPolicies',
                        actual: 'policy is not registered; available policies: '
                            . ($this->policies->references() === []
                                ? 'none'
                                : implode(', ', $this->policies->references())),
                    );

                    continue;
                }
                $policy = $this->policies->get($route->policy);
                if ($policy->idempotent && !$this->idempotency instanceof IdempotencyRuntime) {
                    $diagnostics[] = $this->error(
                        'MBC005',
                        'An idempotent durable target has no IdempotencyRuntime atomic boundary.',
                        $binding->id,
                        expected: IdempotencyRuntime::class . ' configured with an atomic boundary',
                        actual: 'IdempotencyRuntime is not configured',
                    );
                } elseif ($policy->idempotent
                    && $this->idempotency instanceof IdempotencyRuntime
                    && !$this->idempotency->identities->has($binding->id)) {
                    $diagnostics[] = $this->error(
                        'MBC008',
                        'An idempotent durable target has no exact target-scoped identity resolver.',
                        $binding->id,
                        expected: 'resolver for target ' . $binding->id,
                        actual: 'no resolver is registered for this target',
                    );
                }
                if ($policy->retryLostAttempts && !$policy->idempotent) {
                    $diagnostics[] = $this->error(
                        'MBC006',
                        'A DeliveryPolicy enables lost-attempt retry without idempotent execution.',
                        $binding->id,
                        expected: 'retryLostAttempts=true requires idempotent=true',
                        actual: 'retryLostAttempts=true and idempotent=false',
                    );
                }
            }
        }
        if ($this->idempotency instanceof IdempotencyRuntime) {
            foreach ($this->idempotency->identities->targetIds() as $targetId) {
                if (!isset($targets[$targetId])) {
                    $diagnostics[] = $this->error(
                        'MBC007',
                        'An idempotency identity resolver references a target absent from the compiled registry.',
                        $targetId,
                        expected: 'resolver target ID exists in the compiled registry',
                        actual: 'target ID is not compiled',
                    );
                }
            }
        }

        return $diagnostics;
    }

    private function error(
        string $code,
        string $message,
        string $symbol,
        ?string $expected = null,
        ?string $actual = null,
    ): RegistryDiagnostic {
        return RegistryDiagnosticFactory::error(
            $code,
            $message,
            $symbol,
            $expected ?? 'a valid runtime configuration',
            $actual ?? 'runtime configuration is invalid',
            subjectKind: 'target',
        );
    }

    private function reference(\BackedEnum $id): string
    {
        return $id::class . '::' . $id->name . ' ("' . $id->value . '")';
    }
}
