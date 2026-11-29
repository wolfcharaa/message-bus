<?php

declare(strict_types=1);

namespace Wolfcharaa\MessageBus\Registry;

use Wolfcharaa\MessageBus\Context\MessageContext;
use Wolfcharaa\MessageBus\Contract\Message;
use Wolfcharaa\MessageBus\Delivery\DeliveryPolicyId;
use Wolfcharaa\MessageBus\Middleware\HandlerMiddleware;
use Wolfcharaa\MessageBus\Routing\DeliveryRoute;
use Wolfcharaa\MessageBus\Worker\WorkerProfileId;

/**
 *  Self-hashed portable compiled-registry artifact.
 *
 * @api tooling
 */
final readonly class RegistryArtifact
{
    private const int SCHEMA = 2;

    /** @param list<array<string, bool|int|string|list<string>|null>> $bindings */
    public function __construct(
        public string $registryFingerprint,
        public array $bindings,
        public ?string $applicationBuildId,
        public string $contentHash,
    ) {
        if ($this->applicationBuildId !== null
            && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._:-]{0,127}$/D', $this->applicationBuildId) !== 1) {
            throw new \InvalidArgumentException(
                'Registry artifact applicationBuildId must match [a-zA-Z0-9][a-zA-Z0-9._:-]{0,127}.',
            );
        }
    }

    public static function fromRegistry(
        CompiledRegistry $registry,
        ?string $applicationBuildId = null,
    ): self {
        $bindings = [];
        foreach ($registry->bindings() as $messageClass => $messageBindings) {
            foreach ($messageBindings as $binding) {
                $bindings[] = [
                    'id' => $binding->id,
                    'message_class' => $messageClass,
                    'role' => $binding->role->value,
                    'handler_class' => $binding->handlerClass,
                    'handler_method' => $binding->method,
                    'context_class' => $binding->contextClass,
                    'subscription_id' => $binding->subscriptionId,
                    'middleware' => $binding->middleware,
                    'delivery_profile_class' => $binding->deliveryRoute === null
                        ? null
                        : $binding->deliveryRoute->profile::class,
                    'delivery_profile_case' => $binding->deliveryRoute?->profile->name,
                    'delivery_profile_value' => $binding->deliveryRoute?->profile->value,
                    'delivery_policy_class' => $binding->deliveryRoute === null
                        ? null
                        : $binding->deliveryRoute->policy::class,
                    'delivery_policy_case' => $binding->deliveryRoute?->policy->name,
                    'delivery_policy_value' => $binding->deliveryRoute?->policy->value,
                ];
            }
        }
        usort($bindings, static fn(array $a, array $b): int => [
            $a['message_class'], $a['id'],
        ] <=> [
            $b['message_class'], $b['id'],
        ]);
        $hash = hash('sha256', self::canonical($registry->fingerprint, $bindings, $applicationBuildId));

        return new self($registry->fingerprint, $bindings, $applicationBuildId, $hash);
    }

    public function toJson(): string
    {
        return json_encode([
            'schema' => self::SCHEMA,
            'registry_fingerprint' => $this->registryFingerprint,
            'bindings' => $this->bindings,
            'application_build_id' => $this->applicationBuildId,
            'content_hash' => $this->contentHash,
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    }

    public static function fromJson(string $json): self
    {
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (!\is_array($decoded) || array_is_list($decoded)) {
            throw new \UnexpectedValueException(
                'Compiled registry artifact root must be a JSON object; got '
                . (\is_array($decoded) ? 'list' : get_debug_type($decoded)) . '.',
            );
        }
        $data = self::object($decoded);
        if (($data['schema'] ?? null) !== self::SCHEMA) {
            throw new \UnexpectedValueException(
                'Compiled registry artifact schema must be ' . self::SCHEMA . '; got '
                . self::printable($data['schema'] ?? null) . '.',
            );
        }
        $artifact = new self(
            self::string($data, 'registry_fingerprint'),
            self::bindings($data),
            self::nullableString($data, 'application_build_id'),
            self::string($data, 'content_hash'),
        );
        $expected = hash('sha256', self::canonical(
            $artifact->registryFingerprint,
            $artifact->bindings,
            $artifact->applicationBuildId,
        ));
        if (!hash_equals($expected, $artifact->contentHash)) {
            throw new \UnexpectedValueException('Compiled registry artifact hash does not match its content.');
        }

        return $artifact;
    }

    public function registry(): CompiledRegistry
    {
        $bindings = [];
        foreach ($this->bindings as $bindingIndex => $row) {
            foreach ([
                'id', 'message_class', 'role', 'handler_class', 'handler_method',
            ] as $required) {
                if (!\is_string($row[$required] ?? null)) {
                    throw new \UnexpectedValueException(
                        'Compiled registry binding #' . $bindingIndex . ' field "' . $required
                        . '" must be a string; got ' . get_debug_type($row[$required] ?? null) . '.',
                    );
                }
            }
            $messageClass = self::string($row, 'message_class');
            $handlerClass = self::string($row, 'handler_class');
            $contextClass = self::nullableString($row, 'context_class');
            if (!class_exists($messageClass) || !is_a($messageClass, Message::class, true)) {
                throw new \UnexpectedValueException(
                    'Compiled registry binding #' . $bindingIndex . ' message_class "' . $messageClass
                    . '" must be an autoloadable class implementing ' . Message::class . '.',
                );
            }
            if (!class_exists($handlerClass)) {
                throw new \UnexpectedValueException(
                    'Compiled registry binding #' . $bindingIndex . ' handler_class "' . $handlerClass
                    . '" must be an autoloadable class.',
                );
            }
            $handlerMethod = self::string($row, 'handler_method');
            if (!method_exists($handlerClass, $handlerMethod)) {
                throw new \UnexpectedValueException(
                    'Compiled registry binding #' . $bindingIndex . ' handler_method "' . $handlerMethod
                    . '" must exist on handler_class "' . $handlerClass . '".',
                );
            }
            if ($contextClass !== null && !is_a($contextClass, MessageContext::class, true)) {
                throw new \UnexpectedValueException(
                    'Compiled registry binding #' . $bindingIndex . ' context_class "' . $contextClass
                    . '" must be an autoloadable class implementing ' . MessageContext::class . '.',
                );
            }
            $roleValue = self::string($row, 'role');
            $role = MessageRole::tryFrom($roleValue);
            if (!$role instanceof MessageRole) {
                throw new \UnexpectedValueException(
                    'Compiled registry binding #' . $bindingIndex . ' role "' . $roleValue
                    . '" must be one of: ' . implode(', ', array_column(MessageRole::cases(), 'value')) . '.',
                );
            }
            $middleware = $this->stringList($row, 'middleware');
            $validatedMiddleware = [];
            foreach ($middleware as $middlewareIndex => $middlewareClass) {
                if (!is_a($middlewareClass, HandlerMiddleware::class, true)) {
                    throw new \UnexpectedValueException(
                        'Compiled registry binding #' . $bindingIndex . ' middleware[' . $middlewareIndex
                        . '] "' . $middlewareClass . '" must be an autoloadable class implementing '
                        . HandlerMiddleware::class . '.',
                    );
                }
                $validatedMiddleware[] = $middlewareClass;
            }
            $deliveryProfile = $this->enumId($row, 'delivery_profile', WorkerProfileId::class, $bindingIndex);
            $deliveryPolicy = $this->enumId($row, 'delivery_policy', DeliveryPolicyId::class, $bindingIndex);
            $deliveryRoute = null;
            if ($deliveryProfile instanceof \BackedEnum || $deliveryPolicy instanceof \BackedEnum) {
                if (!$deliveryProfile instanceof WorkerProfileId || !$deliveryPolicy instanceof DeliveryPolicyId) {
                    throw new \UnexpectedValueException(
                        'Compiled registry binding #' . $bindingIndex
                        . ' delivery route must contain both a worker profile enum and a delivery policy enum.',
                    );
                }

                try {
                    $deliveryRoute = new DeliveryRoute($deliveryProfile, $deliveryPolicy);
                } catch (\InvalidArgumentException $failure) {
                    throw new \UnexpectedValueException(
                        'Compiled registry binding #' . $bindingIndex
                        . ' delivery route is invalid: ' . $failure->getMessage(),
                        0,
                        $failure,
                    );
                }
            }
            $bindings[$messageClass][] = new HandlerBinding(
                self::string($row, 'id'),
                $messageClass,
                $role,
                $handlerClass,
                $handlerMethod,
                $contextClass,
                self::nullableString($row, 'subscription_id'),
                $validatedMiddleware,
                $deliveryRoute,
            );
        }

        return new CompiledRegistry($bindings, $this->registryFingerprint);
    }

    public function assertApplicationBuildId(string $expected): void
    {
        if ($this->applicationBuildId === null || !hash_equals($this->applicationBuildId, $expected)) {
            throw new \UnexpectedValueException('Compiled registry artifact application build ID does not match.');
        }
    }

    /** @param list<array<string, bool|int|string|list<string>|null>> $bindings */
    private static function canonical(
        string $fingerprint,
        array $bindings,
        ?string $applicationBuildId,
    ): string {
        return json_encode([
            'schema' => self::SCHEMA,
            'registry_fingerprint' => $fingerprint,
            'bindings' => $bindings,
            'application_build_id' => $applicationBuildId,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /** @param array<string, mixed> $data */
    private static function string(array $data, string $key): string
    {
        $value = $data[$key] ?? null;
        if (!\is_string($value)) {
            throw new \UnexpectedValueException('Compiled registry field must be a string: ' . $key);
        }

        return $value;
    }

    /** @param array<string, mixed> $data */
    private static function nullableString(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;
        if ($value !== null && !\is_string($value)) {
            throw new \UnexpectedValueException('Compiled registry field must be string|null: ' . $key);
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $row
     * @param class-string<\BackedEnum> $contract
     */
    private function enumId(
        array $row,
        string $prefix,
        string $contract,
        int $bindingIndex,
    ): ?\BackedEnum {
        $class = self::nullableString($row, $prefix . '_class');
        $case = self::nullableString($row, $prefix . '_case');
        $value = self::nullableString($row, $prefix . '_value');
        if ($class === null && $case === null && $value === null) {
            return null;
        }
        if ($class === null || $case === null || $value === null) {
            throw new \UnexpectedValueException(
                'Compiled registry binding #' . $bindingIndex . ' ' . $prefix
                . ' must contain class, case, and string value together.',
            );
        }
        if (!enum_exists($class) || !is_a($class, $contract, true)) {
            throw new \UnexpectedValueException(
                'Compiled registry binding #' . $bindingIndex . ' ' . $prefix . '_class "' . $class
                . '" must be an autoloadable enum implementing ' . $contract . '.',
            );
        }
        $constant = $class . '::' . $case;
        if (!\defined($constant)) {
            throw new \UnexpectedValueException(
                'Compiled registry binding #' . $bindingIndex . ' ' . $prefix . '_case "' . $case
                . '" does not exist on enum ' . $class . '.',
            );
        }
        $id = \constant($constant);
        if (!$id instanceof $contract || !\is_string($id->value) || $id->value === '') {
            throw new \UnexpectedValueException(
                'Compiled registry binding #' . $bindingIndex . ' ' . $prefix . ' ' . $constant
                . ' must be backed by a non-empty string.',
            );
        }
        if ($id->value !== $value) {
            throw new \UnexpectedValueException(
                'Compiled registry binding #' . $bindingIndex . ' ' . $prefix . ' ' . $constant
                . ' has backed value "' . $id->value . '" but artifact stores "' . $value
                . '"; rebuild the registry artifact.',
            );
        }

        return $id;
    }

    /**
     * @param array<string, mixed> $data
     * @return list<string>
     */
    private function stringList(array $data, string $key): array
    {
        $value = $data[$key] ?? [];
        if (!\is_array($value) || !array_is_list($value)) {
            throw new \UnexpectedValueException('Compiled registry field must be a list of strings: ' . $key);
        }

        $strings = [];
        foreach ($value as $item) {
            if (!\is_string($item)) {
                throw new \UnexpectedValueException('Compiled registry field must be a list of strings: ' . $key);
            }
            $strings[] = $item;
        }

        return $strings;
    }

    /**
     * @param array<string, mixed> $data
     * @return list<array<string, bool|int|string|list<string>|null>>
     */
    private static function bindings(array $data): array
    {
        $value = $data['bindings'] ?? null;
        if (!\is_array($value) || !array_is_list($value)) {
            throw new \UnexpectedValueException('Compiled registry bindings must be a list.');
        }
        $bindings = [];
        foreach ($value as $bindingIndex => $row) {
            if (!\is_array($row) || array_is_list($row)) {
                throw new \UnexpectedValueException(
                    'Compiled registry binding #' . $bindingIndex . ' must be a JSON object; got '
                    . (\is_array($row) ? 'list' : get_debug_type($row)) . '.',
                );
            }
            $binding = [];
            foreach ($row as $key => $field) {
                $stringList = $key === 'middleware'
                    && \is_array($field)
                    && array_is_list($field)
                    && array_filter($field, \is_string(...)) === $field;
                if (!\is_string($key)
                    || (!\is_bool($field) && !\is_int($field) && !\is_string($field)
                        && !$stringList && $field !== null)) {
                    throw new \UnexpectedValueException(
                        'Compiled registry binding #' . $bindingIndex . ' field ' . self::printable($key)
                        . ' must use a string key and '
                        . ($key === 'middleware' ? 'bool|int|string|list<string>|null' : 'bool|int|string|null')
                        . ' value; got '
                        . get_debug_type($field) . '.',
                    );
                }
                $binding[$key] = $field;
            }
            $bindings[] = $binding;
        }

        return $bindings;
    }

    /**
     * @param array<mixed> $value
     * @return array<string, mixed>
     */
    private static function object(array $value): array
    {
        $object = [];
        foreach ($value as $key => $field) {
            if (!\is_string($key)) {
                throw new \UnexpectedValueException(
                    'Compiled registry artifact root key must be a string; got ' . self::printable($key) . '.',
                );
            }
            $object[$key] = $field;
        }

        return $object;
    }

    private static function printable(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}

/**
 *  Public tooling root for atomic artifact writes and verified loads.
 *
 * @api tooling
 */
final readonly class RegistryArtifactStore
{
    public function write(RegistryArtifact $artifact, string $path): void
    {
        $directory = \dirname($path);
        if (!is_dir($directory) || !is_writable($directory)) {
            throw new \RuntimeException('Registry artifact directory is not writable: ' . $directory);
        }
        $temporary = $path . '.tmp.' . bin2hex(random_bytes(6));
        if (file_put_contents($temporary, $artifact->toJson(), LOCK_EX) === false
            || !rename($temporary, $path)) {
            @unlink($temporary);

            throw new \RuntimeException('Unable to atomically write registry artifact.');
        }
    }

    public function load(string $path, ?string $expectedApplicationBuildId = null): RegistryArtifact
    {
        $json = file_get_contents($path);
        if (!\is_string($json)) {
            throw new \RuntimeException('Unable to read compiled registry artifact: ' . $path);
        }

        $artifact = RegistryArtifact::fromJson($json);
        if ($expectedApplicationBuildId !== null) {
            $artifact->assertApplicationBuildId($expectedApplicationBuildId);
        }

        return $artifact;
    }
}

/**
 * Controls whether application bootstrap may rebuild a registry artifact.
 *
 * @api tooling
 */
enum RegistryRefreshPolicy: string
{
    /** Load the committed/deployed artifact without touching discovery inputs. */
    case PrecompiledOnly = 'precompiled_only';

    /** Recompile under a process lock when discovery inputs changed. */
    case WhenStale = 'when_stale';
}

/**
 * Loads production artifacts and performs opt-in development refreshes.
 *
 * Refresh checks happen at application bootstrap, never during dispatch. A
 * failed rebuild is returned as its original exception chain; an older
 * artifact is not used as a silent fallback.
 *
 * @api tooling
 */
final readonly class RegistryArtifactLoader
{
    private const int META_SCHEMA = 1;

    public function __construct(
        private RegistryCompiler $compiler = new RegistryCompiler(),
        private RegistryArtifactStore $store = new RegistryArtifactStore(),
    ) {}

    public function load(
        string $artifactPath,
        RegistryRefreshPolicy $policy = RegistryRefreshPolicy::PrecompiledOnly,
        ?RefreshableRegistryClassDiscoverySource $source = null,
        ?string $applicationBuildId = null,
    ): CompiledRegistry {
        if ($policy === RegistryRefreshPolicy::PrecompiledOnly) {
            if ($source instanceof RefreshableRegistryClassDiscoverySource) {
                throw new \InvalidArgumentException(
                    'PrecompiledOnly does not accept a discovery source; production loading must not scan source files.',
                );
            }

            return $this->store->load($artifactPath, $applicationBuildId)->registry();
        }
        if (!$source instanceof RefreshableRegistryClassDiscoverySource) {
            throw new \InvalidArgumentException('WhenStale requires a refreshable registry class discovery source.');
        }

        $resources = $source->resources();
        $resourceFingerprint = $this->resourceFingerprint($resources);
        $fresh = $this->loadFresh($artifactPath, $resources, $resourceFingerprint, $applicationBuildId);
        if ($fresh instanceof CompiledRegistry) {
            return $fresh;
        }

        $lockPath = $artifactPath . '.lock';
        $lock = @fopen($lockPath, 'c+');
        if (!\is_resource($lock)) {
            throw new \RuntimeException('Unable to open registry refresh lock: ' . $lockPath);
        }

        try {
            if (!flock($lock, LOCK_EX)) {
                throw new \RuntimeException('Unable to acquire registry refresh lock: ' . $lockPath);
            }

            $resources = $source->resources();
            $resourceFingerprint = $this->resourceFingerprint($resources);
            $fresh = $this->loadFresh($artifactPath, $resources, $resourceFingerprint, $applicationBuildId);
            if ($fresh instanceof CompiledRegistry) {
                return $fresh;
            }

            $registry = $this->compiler->compile($source)->requireRegistry();
            $artifact = RegistryArtifact::fromRegistry($registry, $applicationBuildId);
            $this->store->write($artifact, $artifactPath);
            $this->writeMeta($artifactPath . '.meta.json', [
                'schema' => self::META_SCHEMA,
                'artifact_content_hash' => $artifact->contentHash,
                'configuration_fingerprint' => $resources->configurationFingerprint,
                'resource_fingerprint' => $resourceFingerprint,
                'application_build_id' => $applicationBuildId,
            ]);

            return $registry;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function loadFresh(
        string $artifactPath,
        RegistryClassDiscoveryResources $resources,
        string $resourceFingerprint,
        ?string $applicationBuildId,
    ): ?CompiledRegistry {
        $metaPath = $artifactPath . '.meta.json';
        if (!is_file($artifactPath) || !is_file($metaPath)) {
            return null;
        }

        try {
            $metaJson = file_get_contents($metaPath);
            if (!\is_string($metaJson)) {
                return null;
            }
            $meta = json_decode($metaJson, true, 512, JSON_THROW_ON_ERROR);
            if (!\is_array($meta) || array_is_list($meta)
                || ($meta['schema'] ?? null) !== self::META_SCHEMA
                || ($meta['configuration_fingerprint'] ?? null) !== $resources->configurationFingerprint
                || ($meta['resource_fingerprint'] ?? null) !== $resourceFingerprint
                || ($meta['application_build_id'] ?? null) !== $applicationBuildId) {
                return null;
            }
            $artifact = $this->store->load($artifactPath, $applicationBuildId);
            if (($meta['artifact_content_hash'] ?? null) !== $artifact->contentHash) {
                return null;
            }

            return $artifact->registry();
        } catch (\Throwable) {
            return null;
        }
    }

    private function resourceFingerprint(RegistryClassDiscoveryResources $resources): string
    {
        $entries = [];
        foreach ($resources->files as $file) {
            $entries[] = $this->fileEntry($file);
        }
        foreach ($resources->directories as $directory) {
            if (!is_dir($directory)) {
                $entries[] = ['missing_directory', $directory];

                continue;
            }

            try {
                $iterator = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
                );
                foreach ($iterator as $file) {
                    if (!$file instanceof \SplFileInfo || !$file->isFile() || $file->isLink()) {
                        continue;
                    }
                    if (!\in_array(strtolower($file->getExtension()), ['php', 'inc'], true)) {
                        continue;
                    }
                    $entries[] = $this->fileEntry($file->getPathname());
                }
            } catch (\Throwable $failure) {
                $entries[] = ['unreadable_directory', $directory, $failure::class];
            }
        }
        sort($entries, SORT_REGULAR);

        return hash('sha256', json_encode([
            'configuration' => $resources->configurationFingerprint,
            'entries' => $entries,
        ], JSON_THROW_ON_ERROR));
    }

    /** @return array{string, string, string|null} */
    private function fileEntry(string $path): array
    {
        if (!is_file($path)) {
            return ['missing_file', $path, null];
        }
        $hash = @hash_file('sha256', $path);

        return ['file', str_replace('\\', '/', $path), $hash === false ? null : $hash];
    }

    /** @param array<string, int|string|null> $meta */
    private function writeMeta(string $path, array $meta): void
    {
        $temporary = $path . '.tmp.' . bin2hex(random_bytes(6));
        $json = json_encode($meta, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        if (file_put_contents($temporary, $json, LOCK_EX) === false || !rename($temporary, $path)) {
            @unlink($temporary);

            throw new \RuntimeException('Unable to atomically write registry refresh metadata: ' . $path);
        }
    }
}
