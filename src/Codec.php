<?php

declare(strict_types=1);

namespace Wolfcharaa\MessageBus\Codec;

use Wolfcharaa\MessageBus\Attribute\MessageName;
use Wolfcharaa\MessageBus\Attribute\Payload;
use Wolfcharaa\MessageBus\Contract\Message;
use Wolfcharaa\MessageBus\Exception\PayloadCodecMismatch;
use Wolfcharaa\MessageBus\Exception\PayloadDepthExceeded;
use Wolfcharaa\MessageBus\Exception\PayloadObjectGraphMismatch;
use Wolfcharaa\MessageBus\Exception\PayloadSizeExceeded;
use Wolfcharaa\MessageBus\Internal\Codec\CodecDepthExceeded;
use Wolfcharaa\MessageBus\Registry\CompiledRegistry;
use Wolfcharaa\MessageBus\Registry\MessageRole;

/**
 *  Canonical versioned payload at the durable boundary.
 *
 * @api application
 */
final readonly class EncodedPayload
{
    public function __construct(
        public string $messageName,
        public int $version,
        public string $codec,
        public string $bytes,
        public ?string $objectGraphFingerprint = null,
    ) {
        if ($this->messageName === '') {
            throw new \InvalidArgumentException('EncodedPayload messageName must not be empty.');
        }
        if ($this->version < 1) {
            throw new \InvalidArgumentException('EncodedPayload version must be at least 1.');
        }
        if ($this->codec === '') {
            throw new \InvalidArgumentException('EncodedPayload codec must not be empty.');
        }
        if ($this->objectGraphFingerprint !== null
            && preg_match('/^[a-f0-9]{64}$/D', $this->objectGraphFingerprint) !== 1) {
            throw new \InvalidArgumentException(
                'EncodedPayload objectGraphFingerprint must be a lowercase SHA-256 digest.',
            );
        }
    }

    public function contentType(): string
    {
        return match ($this->codec) {
            'json' => 'application/json',
            'php-native' => 'application/vnd.php.serialized',
            default => 'application/octet-stream',
        };
    }
}

/**
 * Application-owned resource limits enforced by the durable codec boundary.
 *
 * A zero byte or native-depth limit preserves the previous library behavior:
 * no application byte limit and the PHP runtime's default unserialize depth.
 * JSON remains depth-bounded by default. Custom codecs receive the byte limit
 * from MessageCodecs but own any additional parser-specific depth/count rules.
 *
 * @api application
 */
final readonly class PayloadLimits
{
    public function __construct(
        public int $maximumBytes = 0,
        public int $maximumJsonDepth = 512,
        public int $maximumNativeDepth = 0,
    ) {
        if ($this->maximumBytes < 0) {
            throw new \InvalidArgumentException('PayloadLimits maximumBytes must be zero or greater.');
        }
        if ($this->maximumJsonDepth < 1) {
            throw new \InvalidArgumentException('PayloadLimits maximumJsonDepth must be at least 1.');
        }
        if ($this->maximumNativeDepth < 0) {
            throw new \InvalidArgumentException('PayloadLimits maximumNativeDepth must be zero or greater.');
        }
    }
}

/**
 * Explicit codec for one message type and payload version.
 *
 * @template-covariant TMessage of Message
 * @api spi
 */
interface MessageCodec
{
    /** Stable ID persisted in EncodedPayload and declared by #[Payload]. */
    public function codecId(): string;

    /**
     * Compatibility fingerprint checked before decode, or null when the codec
     * has no additional persisted compatibility graph. A non-null value must
     * be a lowercase SHA-256 digest accepted by EncodedPayload.
     */
    public function compatibilityFingerprint(): ?string;

    /** @param Message<mixed> $message */
    public function encode(Message $message): string;

    /** @return TMessage */
    public function decode(string $payload): Message;
}

/**
 * Transforms one historical decoded JSON shape.
 *
 * The application owns version metadata and registers a distinct decoder for
 * every retained payload version. This contract transforms one shape only; it
 * does not declare or validate `from`/`to` versions.
 *
 * @api spi
 */
interface MessageUpcaster
{
    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function upcast(array $payload): array;
}

/**
 * JSON decoder that applies an application-ordered transition list before construction.
 *
 * The list is executed exactly as supplied. `MessageCodecs` verifies the
 * persisted message name, version and codec registration, but it cannot infer
 * whether this list covers every historical version step.
 *
 * @template TMessage of Message
 * @implements MessageCodec<TMessage>
 * @api adapter
 */
final readonly class UpcastingJsonMessageCodec implements MessageCodec
{
    /**
     * @param class-string<TMessage> $messageClass
     * @param list<MessageUpcaster> $upcasters application-ordered from the registered stored version to current
     */
    public function __construct(
        private string $messageClass,
        private array $upcasters,
        private int $maximumJsonDepth = 512,
    ) {
        if ($this->maximumJsonDepth < 1) {
            throw new \InvalidArgumentException('UpcastingJsonMessageCodec maximumJsonDepth must be at least 1.');
        }
    }

    public function codecId(): string
    {
        return 'json';
    }

    public function compatibilityFingerprint(): ?string
    {
        return null;
    }

    /** @param Message<mixed> $message */
    public function encode(Message $message): string
    {
        if (!$message instanceof $this->messageClass) {
            throw new \InvalidArgumentException('Upcasting JSON codec received an unexpected message type.');
        }

        return json_encode(get_object_vars($message), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    public function decode(string $payload): Message
    {
        $values = $this->jsonObject($payload);
        foreach ($this->upcasters as $upcaster) {
            $values = $upcaster->upcast($values);
        }

        return new ($this->messageClass)(...$values);
    }

    /** @return array<string, mixed> */
    private function jsonObject(string $payload): array
    {
        try {
            $decoded = json_decode($payload, false, $this->maximumJsonDepth, JSON_THROW_ON_ERROR);
        } catch (\JsonException $failure) {
            if ($failure->getCode() === JSON_ERROR_DEPTH) {
                throw new CodecDepthExceeded(
                    'json',
                    $this->messageClass,
                    $this->maximumJsonDepth,
                    $failure,
                );
            }

            throw $failure;
        }
        if (!$decoded instanceof \stdClass) {
            throw new \UnexpectedValueException('JSON message payload must decode to an object.');
        }
        $values = get_object_vars($decoded);
        $object = [];
        foreach ($values as $key => $value) {
            if (!\is_string($key)) {
                throw new \UnexpectedValueException(
                    'JSON message payload for ' . $this->messageClass
                    . ' contains non-string key ' . $key . '.',
                );
            }
            $object[$key] = $value;
        }

        return $object;
    }
}

/**
 * Exact per-message/per-version codec registry.
 *
 * `fromRegistry()` builds the standard JSON and bounded PHP-native codecs for
 * every compiled Command/Event. Applications only need manual construction
 * when they use a custom codec or historical upcasters.
 *
 * Decode fails before codec code runs when the persisted codec ID or object
 * graph fingerprint differs from the registered decoder. A custom codec must
 * therefore return the same `codecId()` declared by the message `#[Payload]`
 * and a stable compatibility fingerprint when its bytes depend on an
 * application-owned structural graph.
 *
 * @api application
 */
final readonly class MessageCodecs
{
    /**
     * @param array<class-string<Message<mixed>>, MessageCodec<Message<mixed>>> $encoders
     * @param array<string, array<int, MessageCodec<Message<mixed>>>> $decoders
     */
    public function __construct(
        private array $encoders,
        private array $decoders,
        private PayloadLimits $limits = new PayloadLimits(),
    ) {}

    /**
     * Builds codecs for every durable message in one compiled registry.
     *
     * `nativeConcretePaths` is only used by messages declaring
     * `#[Payload(codec: 'php-native')]`; its inner keys are property paths
     * accepted by PhpNativeTypeGraphCompiler.
     *
     * @param array<class-string<Message<mixed>>, array<string, list<class-string>>> $nativeConcretePaths
     */
    public static function fromRegistry(
        CompiledRegistry $registry,
        array $nativeConcretePaths = [],
        PhpNativeTypeGraphCompiler $nativeGraphCompiler = new PhpNativeTypeGraphCompiler(),
        PayloadLimits $limits = new PayloadLimits(),
    ): self {
        $encoders = [];
        $decoders = [];

        foreach ($registry->bindings() as $messageClass => $bindings) {
            $binding = $bindings[0] ?? null;
            if ($binding === null
                || ($binding->role !== MessageRole::Command && $binding->role !== MessageRole::Event)) {
                continue;
            }

            $reflection = new \ReflectionClass($messageClass);
            $nameAttributes = $reflection->getAttributes(MessageName::class);
            if (\count($nameAttributes) !== 1) {
                throw new \LogicException(
                    'Cannot build a codec for durable message ' . $messageClass
                    . ': expected exactly one #[MessageName] attribute, found '
                    . \count($nameAttributes) . '.',
                );
            }
            $payloadAttributes = $reflection->getAttributes(Payload::class);
            if (\count($payloadAttributes) > 1) {
                throw new \LogicException(
                    'Cannot build a codec for durable message ' . $messageClass
                    . ': expected at most one #[Payload] attribute, found '
                    . \count($payloadAttributes) . '.',
                );
            }

            try {
                $messageName = $nameAttributes[0]->newInstance()->value;
                $payload = ($payloadAttributes[0] ?? null)?->newInstance() ?? new Payload();
            } catch (\Throwable $failure) {
                throw new \LogicException(
                    'Cannot build a codec for durable message ' . $messageClass
                    . ': its #[MessageName] or #[Payload] attribute is invalid.',
                    0,
                    $failure,
                );
            }

            $codec = match ($payload->codec) {
                'json' => new JsonMessageCodec($messageClass, $limits->maximumJsonDepth),
                'php-native' => new PhpNativeMessageCodec(
                    $messageClass,
                    $nativeGraphCompiler->compile($messageClass, $nativeConcretePaths[$messageClass] ?? []),
                    $limits->maximumNativeDepth,
                ),
                default => throw new \LogicException(
                    'Cannot automatically build codec "' . $payload->codec . '" for durable message '
                    . $messageClass . ' (' . $messageName . ' v' . $payload->version
                    . '); construct MessageCodecs explicitly for custom codecs.',
                ),
            };
            if (isset($decoders[$messageName][$payload->version])) {
                throw new \LogicException(
                    'Cannot build MessageCodecs: duplicate decoder identity '
                    . $messageName . ' v' . $payload->version . '.',
                );
            }

            $encoders[$messageClass] = $codec;
            $decoders[$messageName][$payload->version] = $codec;
        }

        return new self($encoders, $decoders, $limits);
    }

    /** @param Message<mixed> $message */
    public function encode(Message $message): EncodedPayload
    {
        $reflection = new \ReflectionClass($message);
        $nameAttribute = $reflection->getAttributes(MessageName::class)[0] ?? null;
        if ($nameAttribute === null) {
            throw new \InvalidArgumentException('Durable message requires #[MessageName]: ' . $message::class);
        }
        $name = $nameAttribute->newInstance()->value;
        $payload = ($reflection->getAttributes(Payload::class)[0] ?? null)?->newInstance()
            ?? new Payload();
        $codec = $this->encoders[$message::class]
            ?? throw new \LogicException('No encoder is registered for ' . $message::class . '.');
        $registeredCodec = $codec->codecId();
        if ($registeredCodec !== $payload->codec) {
            throw new \LogicException(
                'Encoder codec mismatch for message ' . $message::class . ' (' . $name . ' v' . $payload->version
                . '): #[Payload] declares "' . $payload->codec . '", registered encoder declares "'
                . $registeredCodec . '".',
            );
        }

        $encoded = new EncodedPayload(
            $name,
            $payload->version,
            $payload->codec,
            $codec->encode($message),
            $codec->compatibilityFingerprint(),
        );
        $this->assertBytes('encode', $encoded);

        return $encoded;
    }

    /** @param class-string<Message<mixed>> $messageClass */
    public function canEncode(string $messageClass): bool
    {
        return isset($this->encoders[$messageClass]);
    }

    /** @return Message<mixed> */
    public function decode(EncodedPayload $payload): Message
    {
        $codec = $this->decoders[$payload->messageName][$payload->version]
            ?? throw new \LogicException(\sprintf(
                'No decoder is registered for %s v%d.',
                $payload->messageName,
                $payload->version,
            ));

        $expectedCodec = $codec->codecId();
        if ($payload->codec !== $expectedCodec) {
            throw new PayloadCodecMismatch(
                $payload->messageName,
                $payload->version,
                $expectedCodec,
                $payload->codec,
            );
        }

        $expectedFingerprint = $codec->compatibilityFingerprint();
        $actualFingerprint = $payload->objectGraphFingerprint;
        if (($expectedFingerprint === null) !== ($actualFingerprint === null)
            || ($expectedFingerprint !== null
                && $actualFingerprint !== null
                && !hash_equals($expectedFingerprint, $actualFingerprint))) {
            throw new PayloadObjectGraphMismatch(
                $payload->messageName,
                $payload->version,
                $payload->codec,
                $expectedFingerprint,
                $actualFingerprint,
            );
        }

        $this->assertBytes('decode', $payload);

        try {
            return $codec->decode($payload->bytes);
        } catch (CodecDepthExceeded $failure) {
            throw new PayloadDepthExceeded(
                $payload->messageName,
                $payload->version,
                $payload->codec,
                $failure->maximumDepth,
                $failure,
            );
        }
    }

    private function assertBytes(string $operation, EncodedPayload $payload): void
    {
        $actualBytes = \strlen($payload->bytes);
        if ($this->limits->maximumBytes > 0 && $actualBytes > $this->limits->maximumBytes) {
            throw new PayloadSizeExceeded(
                $operation,
                $payload->messageName,
                $payload->version,
                $this->limits->maximumBytes,
                $actualBytes,
            );
        }
    }
}

/**
 * JSON codec for immutable DTO messages with public constructor properties.
 *
 * @template TMessage of Message
 * @implements MessageCodec<TMessage>
 * @api adapter
 */
final readonly class JsonMessageCodec implements MessageCodec
{
    /** @param class-string<TMessage> $messageClass */
    public function __construct(
        private string $messageClass,
        private int $maximumJsonDepth = 512,
    ) {
        if ($this->maximumJsonDepth < 1) {
            throw new \InvalidArgumentException('JsonMessageCodec maximumJsonDepth must be at least 1.');
        }
    }

    public function codecId(): string
    {
        return 'json';
    }

    public function compatibilityFingerprint(): ?string
    {
        return null;
    }

    /** @param Message<mixed> $message */
    public function encode(Message $message): string
    {
        if (!$message instanceof $this->messageClass) {
            throw new \InvalidArgumentException('JSON codec received an unexpected message type.');
        }

        return json_encode(get_object_vars($message), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    public function decode(string $payload): Message
    {
        try {
            $decoded = json_decode($payload, false, $this->maximumJsonDepth, JSON_THROW_ON_ERROR);
        } catch (\JsonException $failure) {
            if ($failure->getCode() === JSON_ERROR_DEPTH) {
                throw new CodecDepthExceeded(
                    'json',
                    $this->messageClass,
                    $this->maximumJsonDepth,
                    $failure,
                );
            }

            throw $failure;
        }
        if (!$decoded instanceof \stdClass) {
            throw new \UnexpectedValueException('JSON message payload must decode to an object.');
        }
        $values = get_object_vars($decoded);
        foreach (array_keys($values) as $key) {
            if (!\is_string($key)) {
                throw new \UnexpectedValueException(
                    'JSON message payload for ' . $this->messageClass
                    . ' contains non-string key ' . $key . '.',
                );
            }
        }

        return new ($this->messageClass)(...$values);
    }
}

/**
 * Explicit bounded native-PHP codec for legacy object graphs.
 *
 * @template TMessage of Message
 * @implements MessageCodec<TMessage>
 * @api adapter
 */
final readonly class PhpNativeMessageCodec implements MessageCodec
{
    /**
     * @param class-string<TMessage> $messageClass
     */
    public function __construct(
        private string $messageClass,
        private PhpNativeTypeGraph $typeGraph,
        private int $maximumNativeDepth = 0,
    ) {
        if ($this->maximumNativeDepth < 0) {
            throw new \InvalidArgumentException('PhpNativeMessageCodec maximumNativeDepth must be zero or greater.');
        }
    }

    public function codecId(): string
    {
        return 'php-native';
    }

    /** @param Message<mixed> $message */
    public function encode(Message $message): string
    {
        if (!$message instanceof $this->messageClass) {
            throw new \InvalidArgumentException('Native codec received an unexpected message type.');
        }

        return serialize($message);
    }

    public function decode(string $payload): Message
    {
        $options = ['allowed_classes' => $this->typeGraph->classes];
        if ($this->maximumNativeDepth > 0) {
            $options['max_depth'] = $this->maximumNativeDepth;
        }
        $warnings = [];
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            $warnings[] = [$severity, $message];

            return true;
        });

        try {
            $message = unserialize($payload, $options);
        } finally {
            restore_error_handler();
        }
        foreach ($warnings as [$severity, $warning]) {
            if ($this->maximumNativeDepth > 0 && str_contains($warning, 'Maximum depth of')) {
                throw new CodecDepthExceeded(
                    'php-native',
                    $this->messageClass,
                    $this->maximumNativeDepth,
                    new \ErrorException($warning, 0, $severity),
                );
            }
        }
        if (!$message instanceof $this->messageClass) {
            $previous = $warnings === []
                ? null
                : new \ErrorException($warnings[0][1], 0, $warnings[0][0]);

            throw new \UnexpectedValueException(
                'Native payload for ' . $this->messageClass
                    . ' could not be decoded into the declared message type; inspect previous parser failure.',
                0,
                $previous,
            );
        }

        return $message;
    }

    public function compatibilityFingerprint(): string
    {
        return $this->typeGraph->fingerprint;
    }
}

/**
 * Normalized per-message native serialization graph and compatibility hash.
 *
 * Schema 2 fingerprints class identity plus serialization-relevant property
 * structure, including declaring class, visibility, readonly state, normalized
 * nullable type and default-value fingerprint. Built-in native codecs reject
 * classes with active serialization or destruction hooks before producing this
 * graph.
 *
 * @api application
 */
final readonly class PhpNativeTypeGraph
{
    /**
     * @param list<class-string> $classes
     * @param array<class-string, array{parent: class-string|null, final: bool, readonly: bool, enum: bool}> $classMetadata
     * @param array<class-string, array<string, array{
     *     declaring_class: class-string,
     *     visibility: 'public'|'protected'|'private',
     *     readonly: bool,
     *     type: string,
     *     has_default: bool,
     *     default_fingerprint: string|null,
     *     concrete: list<class-string>
     * }>> $properties
     */
    public function __construct(
        public array $classes,
        public array $classMetadata,
        public array $properties,
        public string $fingerprint,
    ) {}

    public function toJson(): string
    {
        return json_encode([
            'schema' => 2,
            'classes' => $this->classes,
            'class_metadata' => $this->classMetadata,
            'properties' => $this->properties,
            'fingerprint' => $this->fingerprint,
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    }
}

/**
 * Compiles a passive native-PHP allowed_classes graph from declared property types.
 *
 * @api application
 */
final readonly class PhpNativeTypeGraphCompiler
{
    /** @var list<string> */
    private const array UNSUPPORTED_METHODS = [
        '__serialize',
        '__unserialize',
        '__sleep',
        '__wakeup',
        '__destruct',
    ];

    /**
     * @param class-string<Message<mixed>> $messageClass
     * @param array<string, list<class-string>> $concretePaths property path to concrete types
     */
    public function compile(string $messageClass, array $concretePaths = []): PhpNativeTypeGraph
    {
        if (!is_a($messageClass, Message::class, true)) {
            throw new \InvalidArgumentException('Native graph root must implement Message.');
        }
        $classes = [];
        $classMetadata = [];
        $properties = [];
        $visiting = [];
        $this->visit(
            $messageClass,
            $messageClass,
            $concretePaths,
            $classes,
            $classMetadata,
            $properties,
            $visiting,
        );
        $classList = array_keys($classes);
        sort($classList, SORT_STRING);
        ksort($classMetadata, SORT_STRING);
        ksort($properties, SORT_STRING);
        foreach ($properties as &$propertyMap) {
            ksort($propertyMap, SORT_STRING);
        }
        unset($propertyMap);
        $canonical = json_encode([
            'schema' => 2,
            'classes' => $classList,
            'class_metadata' => $classMetadata,
            'properties' => $properties,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        return new PhpNativeTypeGraph(
            $classList,
            $classMetadata,
            $properties,
            hash('sha256', $canonical),
        );
    }

    /**
     * @param class-string $class
     * @param array<string, list<class-string>> $overrides
     * @param array<class-string, true> $classes
     * @param array<class-string, array{parent: class-string|null, final: bool, readonly: bool, enum: bool}> $classMetadata
     * @param array<class-string, array<string, array{
     *     declaring_class: class-string,
     *     visibility: 'public'|'protected'|'private',
     *     readonly: bool,
     *     type: string,
     *     has_default: bool,
     *     default_fingerprint: string|null,
     *     concrete: list<class-string>
     * }>> $properties
     * @param array<class-string, true> $visiting
     */
    private function visit(
        string $class,
        string $path,
        array $overrides,
        array &$classes,
        array &$classMetadata,
        array &$properties,
        array &$visiting,
    ): void {
        $classes[$class] = true;
        if (isset($visiting[$class])) {
            return;
        }
        $visiting[$class] = true;
        $reflection = new \ReflectionClass($class);
        $this->assertPassiveGraphClass($reflection);
        $parent = $reflection->getParentClass();
        $classMetadata[$class] = [
            'parent' => $parent instanceof \ReflectionClass ? $parent->getName() : null,
            'final' => $reflection->isFinal(),
            'readonly' => $reflection->isReadOnly(),
            'enum' => $reflection->isEnum(),
        ];
        foreach ($reflection->getProperties() as $property) {
            if ($property->isStatic()) {
                continue;
            }
            $propertyPath = $path . '.' . $property->getName();
            $types = $this->typeNames($property->getType(), $property->getDeclaringClass());
            $objectTypes = array_values(array_filter(
                $types,
                static fn(string $type): bool => class_exists($type) || interface_exists($type),
            ));
            $concrete = $overrides[$propertyPath] ?? [];
            foreach ($objectTypes as $type) {
                $typeReflection = new \ReflectionClass($type);
                if (($typeReflection->isInterface() || $typeReflection->isAbstract()) && $concrete === []) {
                    throw new \LogicException('Native graph path requires concrete types: ' . $propertyPath);
                }
                if (!$typeReflection->isInterface() && !$typeReflection->isAbstract()) {
                    $concrete[] = $type;
                }
            }
            $concrete = array_values(array_unique($concrete));
            sort($concrete, SORT_STRING);
            $properties[$class][$property->getName()] = [
                'declaring_class' => $property->getDeclaringClass()->getName(),
                'visibility' => $this->visibility($property),
                'readonly' => $property->isReadOnly(),
                'type' => $this->typeDescriptor($property->getType(), $property->getDeclaringClass()),
                'has_default' => $property->hasDefaultValue(),
                'default_fingerprint' => $property->hasDefaultValue()
                    ? hash('sha256', serialize($property->getDefaultValue()))
                    : null,
                'concrete' => $concrete,
            ];
            foreach ($concrete as $implementation) {
                if (!class_exists($implementation)) {
                    throw new \LogicException('Native graph concrete type does not exist: ' . $implementation);
                }
                if ($objectTypes !== [] && !$this->matchesObjectType($implementation, $objectTypes)) {
                    throw new \LogicException(
                        'Native graph concrete type ' . $implementation . ' is incompatible with path '
                        . $propertyPath . ' declared as ' . implode('|', $objectTypes) . '.',
                    );
                }
                $this->visit(
                    $implementation,
                    $propertyPath,
                    $overrides,
                    $classes,
                    $classMetadata,
                    $properties,
                    $visiting,
                );
            }
        }
        unset($visiting[$class]);
    }

    /**
     * @param \ReflectionClass<object> $declaringClass
     *
     * @return list<string>
     */
    private function typeNames(?\ReflectionType $type, \ReflectionClass $declaringClass): array
    {
        if ($type instanceof \ReflectionNamedType) {
            return [$this->typeName($type, $declaringClass)];
        }
        if ($type instanceof \ReflectionUnionType || $type instanceof \ReflectionIntersectionType) {
            $names = [];
            foreach ($type->getTypes() as $part) {
                if ($part instanceof \ReflectionNamedType) {
                    $names[] = $this->typeName($part, $declaringClass);
                }
            }

            return $names;
        }

        return [];
    }

    /** @param \ReflectionClass<object> $declaringClass */
    private function typeDescriptor(?\ReflectionType $type, \ReflectionClass $declaringClass): string
    {
        if (!$type instanceof \ReflectionType) {
            return 'mixed';
        }
        if ($type instanceof \ReflectionNamedType) {
            $name = $this->typeName($type, $declaringClass);

            return $type->allowsNull() && $name !== 'mixed' && $name !== 'null' ? '?' . $name : $name;
        }
        if (!$type instanceof \ReflectionUnionType && !$type instanceof \ReflectionIntersectionType) {
            return 'mixed';
        }

        $names = [];
        foreach ($type->getTypes() as $part) {
            if ($part instanceof \ReflectionNamedType) {
                $names[] = $this->typeName($part, $declaringClass);
            }
        }
        sort($names, SORT_STRING);

        return implode($type instanceof \ReflectionUnionType ? '|' : '&', $names);
    }

    /** @param \ReflectionClass<object> $declaringClass */
    private function typeName(\ReflectionNamedType $type, \ReflectionClass $declaringClass): string
    {
        $parent = $declaringClass->getParentClass();

        return match ($type->getName()) {
            'self', 'static' => $declaringClass->getName(),
            'parent' => $parent instanceof \ReflectionClass ? $parent->getName() : 'parent',
            default => $type->getName(),
        };
    }

    /** @return 'public'|'protected'|'private' */
    private function visibility(\ReflectionProperty $property): string
    {
        return match (true) {
            $property->isPublic() => 'public',
            $property->isProtected() => 'protected',
            default => 'private',
        };
    }

    /**
     * @param class-string       $implementation
     * @param list<class-string> $types
     */
    private function matchesObjectType(string $implementation, array $types): bool
    {
        foreach ($types as $type) {
            if (is_a($implementation, $type, true)) {
                return true;
            }
        }

        return false;
    }

    /** @param \ReflectionClass<object> $class */
    private function assertPassiveGraphClass(\ReflectionClass $class): void
    {
        if ($class->implementsInterface(\Serializable::class)) {
            throw new \LogicException(
                'Native graph class ' . $class->getName()
                . ' implements unsupported Serializable; built-in php-native codec only accepts passive property graphs. '
                . 'Use JSON or a custom codec.',
            );
        }
        foreach (self::UNSUPPORTED_METHODS as $method) {
            if ($class->hasMethod($method)) {
                throw new \LogicException(
                    'Native graph class ' . $class->getName() . ' declares unsupported method ' . $method
                    . '; built-in php-native codec only accepts passive property graphs. Use JSON or a custom codec.',
                );
            }
        }
    }
}
