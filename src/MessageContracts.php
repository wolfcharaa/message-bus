<?php

declare(strict_types=1);

namespace Wolfcharaa\MessageBus\Contract;

use Wolfcharaa\MessageBus\Receipt\CommandReceipt;
use Wolfcharaa\MessageBus\Receipt\PublicationReceipt;

/**
 * Root role contract for every dispatchable message.
 *
 * @template-covariant TResult
 * @api application
 */
interface Message {}

/**
 * Immediate read message whose single handler returns TResult.
 *
 * @template-covariant TResult
 * @extends Message<TResult>
 * @api application
 */
interface Query extends Message {}

/**
 * Immediate request message whose single handler returns TResult.
 *
 * @template-covariant TResult
 * @extends Message<TResult>
 * @api application
 */
interface Request extends Message {}

/**
 * Durable command accepted for exactly one compiled target.
 *
 * @extends Message<CommandReceipt>
 *
 * @api application
 */
interface Command extends Message {}

/**
 * Published event with independently inline or durable subscriptions.
 *
 * @extends Message<PublicationReceipt>
 *
 * @api application
 */
interface Event extends Message {}

/**
 * Single application dispatch boundary for all four message roles.
 *
 * Query and Request return the handler result immediately. Command returns
 * durable acceptance, while Event returns publication evidence. Handler and
 * DI failures are rethrown unchanged; safe MBD diagnostics are emitted through
 * runtime observation and retained status instead of replacing the original
 * throwable.
 *
 * @api application
 */
interface MessageBus
{
    /** @template TResult
     * @param Message<TResult> $message
     * @return TResult
     */
    public function dispatch(Message $message): mixed;
}

namespace Wolfcharaa\MessageBus\Attribute;

use Wolfcharaa\MessageBus\Delivery\DeliveryPolicyId;
use Wolfcharaa\MessageBus\Worker\WorkerProfileId;

/**
 * Declares durable delivery for one Command owner or Event subscription.
 *
 * The attribute belongs on the same method as #[Handler]. Query and Request
 * handlers must not declare it. A Command requires exactly one declaration;
 * an Event without it executes inline in the publisher process. The profile
 * selects the worker pool/queue and the policy selects one immutable delivery
 * configuration. Both identifiers are application-owned string-backed enums.
 * DeliveryRoutes::fromRegistry() turns declarations into the canonical route
 * map. The attribute is mechanically repeatable only so the compiler can
 * report MBC010 with the exact method and count; more than one is invalid.
 *
 * @api application
 */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final readonly class Delivery
{
    public function __construct(
        public WorkerProfileId $profile,
        public DeliveryPolicyId $policy,
    ) {
        if (!\is_string($this->profile->value) || $this->profile->value === '') {
            throw new \InvalidArgumentException(
                'Delivery profile ' . $this->profile::class . '::' . $this->profile->name
                . ' must be backed by a non-empty string; got ' . get_debug_type($this->profile->value) . '.',
            );
        }
        if (!\is_string($this->policy->value) || $this->policy->value === '') {
            throw new \InvalidArgumentException(
                'Delivery policy ' . $this->policy::class . '::' . $this->policy->name
                . ' must be backed by a non-empty string; got ' . get_debug_type($this->policy->value) . '.',
            );
        }
    }
}

/**
 * Marks one public handler method, its stable delivery identity, and local
 * middleware that wraps only this binding.
 *
 * Events require `subscriptionId`. Commands may declare `bindingId` when the
 * application needs a stable route/target key independent of the PHP class;
 * omitting it preserves the message class as the binding ID. Query and Request
 * handlers do not accept either durable identity. Middleware class references
 * preserve declared order in the registry artifact and resolve from the same
 * application service scope as the handler.
 *
 * @api application
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final readonly class Handler
{
    /**
     * @param list<class-string> $middleware compiler validation narrows every entry to HandlerMiddleware
     */
    public function __construct(
        public ?string $subscriptionId = null,
        public ?string $bindingId = null,
        public array $middleware = [],
    ) {
        foreach (['subscriptionId' => $this->subscriptionId, 'bindingId' => $this->bindingId] as $name => $value) {
            if ($value !== null && preg_match('/^[a-z0-9][a-z0-9._:-]{2,127}$/D', $value) !== 1) {
                throw new \InvalidArgumentException(
                    'Handler ' . $name . ' must match [a-z0-9][a-z0-9._:-]{2,127}.',
                );
            }
        }
    }
}

/**
 *  Declares the canonical durable wire identity of a Command or Event.
 *
 * @api application
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class MessageName
{
    public function __construct(public string $value)
    {
        if (preg_match('/^[a-z][a-z0-9._:-]{2,127}$/D', $this->value) !== 1) {
            throw new \InvalidArgumentException(
                'MessageName value must match [a-z][a-z0-9._:-]{2,127}.',
            );
        }
    }
}

/**
 *  Declares the current payload version and codec identity for durable messages.
 *
 * @api application
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class Payload
{
    public function __construct(
        public int $version = 1,
        public string $codec = 'json',
    ) {
        if ($this->version < 1) {
            throw new \InvalidArgumentException('Payload version must be at least 1.');
        }
        if (preg_match('/^[a-z][a-z0-9._-]{1,31}$/D', $this->codec) !== 1) {
            throw new \InvalidArgumentException('Payload codec must match [a-z][a-z0-9._-]{1,31}.');
        }
    }
}

namespace Wolfcharaa\MessageBus\Exception;

use Wolfcharaa\MessageBus\Identity\AttemptId;
use Wolfcharaa\MessageBus\Identity\DeliveryId;
use Wolfcharaa\MessageBus\Identity\MessageId;
use Wolfcharaa\MessageBus\Observability\FailureStage;
use Wolfcharaa\MessageBus\Receipt\PublicationEntry;
use Wolfcharaa\MessageBus\Receipt\PublicationOutcome;
use Wolfcharaa\MessageBus\Receipt\PublicationReceipt;
use Wolfcharaa\MessageBus\Registry\RegistryDiagnostic;

/**
 *  Raised when a Command could not reach durable acceptance.
 *
 * @api application
 */
final class CommandNotAccepted extends \RuntimeException
{
    public function __construct(
        string $message,
        int $code = 0,
        ?\Throwable $previous = null,
        public readonly ?MessageId $messageId = null,
        public readonly ?string $messageName = null,
        public readonly ?string $targetId = null,
        public readonly ?FailureStage $stage = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}

/**
 *  Raised after every Event subscription was attempted and at least one failed.
 *
 * @api application
 */
final class PublicationFailed extends \RuntimeException
{
    /**
     * @param list<\Throwable> $failures original failures in receipt order
     */
    public function __construct(
        public readonly PublicationReceipt $receipt,
        public readonly array $failures = [],
    ) {
        parent::__construct(
            'Event publication ' . $this->receipt->messageId->value . ' failed for targets ['
                . implode(', ', array_map(
                    static fn(PublicationEntry $entry): string => $entry->targetId,
                    array_values(array_filter(
                        $this->receipt->entries,
                        static fn(PublicationEntry $entry): bool => $entry->outcome === PublicationOutcome::Failed,
                    )),
                )) . ']; inspect receipt and failures.',
            0,
            $this->failures[0] ?? null,
        );
    }
}

/**
 *  Explicit terminal classification for a known handler failure.
 *
 * @api application
 */
final class TerminalDeliveryFailure extends \RuntimeException {}

/**
 * Terminal persisted payload/codec/target incompatibility.
 *
 * @api application
 */
final class IncompatibleDeliveryFailure extends \RuntimeException {}

/**
 * Explicit terminal classification when an external effect may have happened.
 *
 * Throw this from a handler only after the application can no longer prove
 * whether an external mutation completed. The worker persists
 * `outcome_unknown`, skips ordinary retry, and retains the original failure as
 * `previous` for the process-local runtime failure sink.
 *
 * @api application
 */
final class OutcomeUnknownDeliveryFailure extends \RuntimeException
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct(
            'Delivery outcome is unknown because an external effect may have completed; ordinary retry is disabled.',
            0,
            $previous,
        );
    }
}

/**
 * Stored payload selected a codec different from the registered version decoder.
 *
 * The decoder has not received payload bytes when this exception is raised.
 *
 * @api application
 */
final class PayloadCodecMismatch extends \UnexpectedValueException
{
    public function __construct(
        public readonly string $messageName,
        public readonly int $payloadVersion,
        public readonly string $expectedCodec,
        public readonly string $actualCodec,
    ) {
        parent::__construct(\sprintf(
            'Stored payload codec mismatch for message "%s" v%d: expected "%s", got "%s"; decoder was not invoked.',
            $this->messageName,
            $this->payloadVersion,
            $this->expectedCodec,
            $this->actualCodec,
        ));
    }
}

/**
 * Stored payload object graph differs from the graph accepted by its decoder.
 *
 * The decoder has not received payload bytes when this exception is raised.
 *
 * @api application
 */
final class PayloadObjectGraphMismatch extends \UnexpectedValueException
{
    public function __construct(
        public readonly string $messageName,
        public readonly int $payloadVersion,
        public readonly string $codec,
        public readonly ?string $expectedFingerprint,
        public readonly ?string $actualFingerprint,
    ) {
        parent::__construct(\sprintf(
            'Stored payload object graph fingerprint mismatch for message "%s" v%d with codec "%s": expected %s, got %s; decoder was not invoked.',
            $this->messageName,
            $this->payloadVersion,
            $this->codec,
            $this->fingerprint($this->expectedFingerprint),
            $this->fingerprint($this->actualFingerprint),
        ));
    }

    private function fingerprint(?string $fingerprint): string
    {
        return $fingerprint === null ? 'none' : '"' . $fingerprint . '"';
    }
}

/**
 * Encoded payload exceeded the application-configured durable byte boundary.
 *
 * Codec code has not received persisted bytes when this exception is raised
 * during decode. Encode failures happen before a delivery can be accepted.
 *
 * @api application
 */
final class PayloadSizeExceeded extends \LengthException
{
    public function __construct(
        public readonly string $operation,
        public readonly string $messageName,
        public readonly int $payloadVersion,
        public readonly int $maximumBytes,
        public readonly int $actualBytes,
    ) {
        parent::__construct(\sprintf(
            'Payload %s size limit exceeded for message "%s" v%d: maximum %d bytes, got %d bytes; %s.',
            $this->operation,
            $this->messageName,
            $this->payloadVersion,
            $this->maximumBytes,
            $this->actualBytes,
            $this->operation === 'decode'
                ? 'decoder was not invoked'
                : 'delivery was not accepted',
        ));
    }
}

/**
 * Persisted payload exceeded the application-configured decoder depth boundary.
 *
 * The decoder rejected the bytes before message construction. The original
 * parser failure remains available through the exception chain.
 *
 * @api application
 */
final class PayloadDepthExceeded extends \OverflowException
{
    public function __construct(
        public readonly string $messageName,
        public readonly int $payloadVersion,
        public readonly string $codec,
        public readonly int $maximumDepth,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(\sprintf(
            'Payload decode depth limit exceeded for message "%s" v%d with codec "%s": '
                . 'maximum nesting depth %d; decoder rejected the payload before message construction.',
            $this->messageName,
            $this->payloadVersion,
            $this->codec,
            $this->maximumDepth,
        ), 0, $previous);
    }
}

/**
 * Raised when cleanup fails while another throwable is already primary.
 *
 * @api application
 */
final class CleanupFailed extends \RuntimeException
{
    /**
     * @param non-empty-list<\Throwable> $cleanupFailures
     */
    public function __construct(
        public readonly string $operation,
        public readonly \Throwable $primaryFailure,
        public readonly array $cleanupFailures,
    ) {
        if ($this->operation === '' || $this->cleanupFailures === []) {
            throw new \InvalidArgumentException('CleanupFailed requires an operation and at least one cleanup failure.');
        }
        parent::__construct(
            'Cleanup failed during ' . $this->operation . '; inspect primaryFailure and cleanupFailures.',
            0,
            $this->primaryFailure,
        );
    }
}

/**
 * Raised when a delivery failure and its fenced settlement both fail.
 *
 * @api application
 */
final class DeliverySettlementFailed extends \RuntimeException
{
    public function __construct(
        public readonly DeliveryId $deliveryId,
        public readonly AttemptId $attemptId,
        public readonly \Throwable $primaryFailure,
        public readonly \Throwable $settlementFailure,
    ) {
        parent::__construct(
            'Delivery ' . $this->deliveryId->value . ' attempt ' . $this->attemptId->value
                . ' failed and could not be settled; inspect primaryFailure and settlementFailure.',
            0,
            $this->primaryFailure,
        );
    }
}

/**
 * Stable configuration/registry diagnostic promoted to an exception.
 *
 * The exception text contains one concise, actionable first error, including
 * owner, cause, correction, verification, and retry guidance. The complete
 * structured list remains available in `$diagnostics` for tooling. Consumers
 * should branch on stable codes and fields rather than parse the text.
 *
 * @api application
 */
final class InvalidMessageBusConfiguration extends \RuntimeException
{
    /** @param list<RegistryDiagnostic> $diagnostics */
    public function __construct(
        string $message = 'MessageBus configuration is invalid.',
        public readonly array $diagnostics = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
