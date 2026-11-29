<?php

declare(strict_types=1);

namespace Wolfcharaa\MessageBus\Tooling\Migration;

use Wolfcharaa\MessageBus\Adapter\Postgres\PostgresDeliveryBackend;
use Wolfcharaa\MessageBus\Codec\MessageCodecs;
use Wolfcharaa\MessageBus\Contract\Message;
use Wolfcharaa\MessageBus\Delivery\DeliveryDraft;
use Wolfcharaa\MessageBus\Delivery\DeliveryPolicies;
use Wolfcharaa\MessageBus\Delivery\DeliveryPolicyId;
use Wolfcharaa\MessageBus\Delivery\DeliveryState;
use Wolfcharaa\MessageBus\Identity\CorrelationId;
use Wolfcharaa\MessageBus\Identity\DeliveryId;
use Wolfcharaa\MessageBus\Identity\IdentityGenerator;
use Wolfcharaa\MessageBus\Identity\MessageId;
use Wolfcharaa\MessageBus\Internal\Postgres\QualifiedSql;
use Wolfcharaa\MessageBus\Internal\Runtime\FailurePreservingCleanup;
use Wolfcharaa\MessageBus\Metadata\MessageMetadata;
use Wolfcharaa\MessageBus\Registry\CompiledRegistry;
use Wolfcharaa\MessageBus\Registry\HandlerBinding;
use Wolfcharaa\MessageBus\Worker\WorkerProfileId;

/**
 *  Explicit legacy decoder for one v6 wire name.
 *
 * @api tooling
 */
final readonly class V6MessageMigration
{
    /** @var \Closure(string, string): Message<mixed> */
    public \Closure $decode;

    /** @param callable(string, string): Message<mixed> $decode Payload and content type. */
    public function __construct(callable $decode)
    {
        $this->decode = \Closure::fromCallable($decode);
    }
}

/**
 * Explicit legacy binding to a current target/profile/policy mapping.
 *
 * @api tooling
 */
final readonly class V6TargetMigration
{
    public function __construct(
        public string $targetId,
        public WorkerProfileId $profile,
        public DeliveryPolicyId $policy,
    ) {
        if ($this->targetId === '') {
            throw new \InvalidArgumentException('V6 target migration targetId must not be empty.');
        }
        if (!\is_string($this->profile->value) || $this->profile->value === '') {
            throw new \InvalidArgumentException('V6 target migration profile must be backed by a non-empty string.');
        }
        if (!\is_string($this->policy->value) || $this->policy->value === '') {
            throw new \InvalidArgumentException('V6 target migration policy must be backed by a non-empty string.');
        }
    }

    public function profileValue(): string
    {
        return $this->profile->value;
    }
}

/**
 *  Complete fail-closed migration map; no legacy name or binding fallback exists.
 *
 * @api tooling
 */
final readonly class V6ImportConfiguration
{
    /**
     * @param array<string, V6MessageMigration> $messages legacy MessageName to decoder
     * @param array<string, V6TargetMigration> $targets legacy binding ID to current target
     */
    public function __construct(
        private array $messages,
        private array $targets,
    ) {}

    public function message(string $legacyName): V6MessageMigration
    {
        return $this->messages[$legacyName]
            ?? throw new \LogicException('No v6 message migration for ' . $legacyName . '.');
    }

    public function target(string $legacyBindingId): V6TargetMigration
    {
        return $this->targets[$legacyBindingId]
            ?? throw new \LogicException('No v6 target migration for ' . $legacyBindingId . '.');
    }
}

/**
 * One bounded offline import page.
 *
 * `nextCursor` is the stable continuation position after this page: the last
 * legacy PostgreSQL `bigint` ID examined, or the supplied cursor when the page
 * is empty. Reuse it unchanged as `afterLegacyQueueJobId` for the next dry-run
 * or execute call. `hasMore` only indicates that the same fixed scan currently
 * has another page; it is not a total-count guarantee.
 *
 * @api tooling
 */
final readonly class V6ImportReport
{
    public function __construct(
        public int $examined,
        public int $imported,
        public int $alreadyImported,
        public bool $hasMore,
        public bool $dryRun,
        public ?string $nextCursor = null,
    ) {}
}

/**
 *  Row-specific fail-closed importer diagnostic.
 *
 * @api tooling
 */
final class V6ImportFailed extends \RuntimeException
{
    public function __construct(public readonly string $legacyQueueJobId, \Throwable $previous)
    {
        parent::__construct(
            'V6 queue row "' . $legacyQueueJobId
                . '" cannot be imported; inspect getPrevious() for the protected original cause.',
            0,
            $previous,
        );
    }
}

/**
 *  Offline standard-v6 importer; it never deletes or dual-writes the legacy table.
 *
 * @api tooling
 */
final readonly class V6QueueImporter
{
    public function __construct(
        private \PDO $pdo,
        private PostgresDeliveryBackend $backend,
        private CompiledRegistry $registry,
        private MessageCodecs $codecs,
        private DeliveryPolicies $policies,
        private IdentityGenerator $identities,
        private V6ImportConfiguration $configuration,
        private string $schema = 'public',
    ) {
        QualifiedSql::validateSchema($this->schema);
    }

    /**
     * Examines one stable keyset page of the read-only legacy queue.
     *
     * Keep one `terminalCutoff` for the complete dry-run and execute scans.
     * Start with a null cursor, then pass each report's non-null `nextCursor`
     * to the next call until `hasMore` is false. Dry-run and execute use the
     * same page boundaries; already mapped rows are counted and never prevent
     * the cursor from reaching later rows.
     *
     * The optional cursor is a canonical signed PostgreSQL `bigint` string so
     * callers do not lose precision on platforms where PHP integers are
     * narrower than the database key.
     *
     * @throws \InvalidArgumentException for an invalid limit or cursor
     * @throws \LogicException when a legacy job is still running
     * @throws V6ImportFailed when one identified legacy row cannot be imported
     */
    public function import(
        \DateTimeImmutable $terminalCutoff,
        int $limit = 100,
        bool $execute = false,
        ?string $afterLegacyQueueJobId = null,
    ): V6ImportReport {
        if ($limit < 1 || $limit > 10_000) {
            throw new \InvalidArgumentException('V6 import limit must be between 1 and 10000.');
        }
        $this->assertCursor($afterLegacyQueueJobId);
        $this->assertOffline();
        $sql = <<<'SQL'
            SELECT *
            FROM message_bus__queue_jobs
            WHERE (status = 'pending' OR updated_at >= :terminal_cutoff)
            SQL;
        if ($afterLegacyQueueJobId !== null) {
            $sql .= "\nAND id > :after_legacy_queue_job_id";
        }
        $sql .= "\nORDER BY id\nLIMIT :limit";
        $statement = $this->prepare($sql);
        $statement->bindValue('terminal_cutoff', $terminalCutoff->format(DATE_ATOM));
        if ($afterLegacyQueueJobId !== null) {
            $statement->bindValue('after_legacy_queue_job_id', $afterLegacyQueueJobId);
        }
        $statement->bindValue('limit', $limit + 1, \PDO::PARAM_INT);
        $statement->execute();
        $rows = $this->rows($statement);
        $hasMore = \count($rows) > $limit;
        $rows = \array_slice($rows, 0, $limit);
        $nextCursor = $rows === []
            ? $afterLegacyQueueJobId
            : $this->string($rows[array_key_last($rows)], 'id');
        $imported = 0;
        $already = 0;

        foreach ($rows as $row) {
            $legacyId = $this->string($row, 'id');

            try {
                if ($this->existing($legacyId) instanceof DeliveryId) {
                    ++$already;

                    continue;
                }
                $draft = $this->draft($row);
                if (!$execute) {
                    ++$imported;

                    continue;
                }
                $this->pdo->beginTransaction();

                try {
                    $this->backend->accept($draft);
                    $this->restoreState($draft->deliveryId, $row);
                    $mapping = $this->prepare(<<<'SQL'
                        INSERT INTO message_bus__legacy_delivery_map (legacy_queue_job_id, delivery_id)
                        VALUES (:legacy_id, :delivery_id)
                        SQL);
                    $mapping->execute([
                        'legacy_id' => $legacyId,
                        'delivery_id' => $draft->deliveryId->value,
                    ]);
                    $this->pdo->commit();
                    ++$imported;
                } catch (\Throwable $failure) {
                    FailurePreservingCleanup::rethrowAfter(
                        $failure,
                        'PostgreSQL v6 queue row import rollback',
                        function (): void {
                            if ($this->pdo->inTransaction()) {
                                $this->pdo->rollBack();
                            }
                        },
                    );
                }
            } catch (\Throwable $failure) {
                throw new V6ImportFailed($legacyId, $failure);
            }
        }

        return new V6ImportReport(\count($rows), $imported, $already, $hasMore, !$execute, $nextCursor);
    }

    private function assertCursor(?string $cursor): void
    {
        if ($cursor === null) {
            return;
        }
        if (preg_match('/^(?:0|[1-9][0-9]*|-[1-9][0-9]*)$/D', $cursor) !== 1) {
            throw new \InvalidArgumentException(
                'V6 import cursor must be a canonical PostgreSQL bigint string or null.',
            );
        }
        $negative = str_starts_with($cursor, '-');
        $digits = $negative ? substr($cursor, 1) : $cursor;
        $boundary = $negative ? '9223372036854775808' : '9223372036854775807';
        if (\strlen($digits) > \strlen($boundary)
            || (\strlen($digits) === \strlen($boundary) && strcmp($digits, $boundary) > 0)) {
            throw new \InvalidArgumentException(
                'V6 import cursor must be a canonical PostgreSQL bigint string or null.',
            );
        }
    }

    private function assertOffline(): void
    {
        $statement = $this->prepare(
            "SELECT count(*) FROM message_bus__queue_jobs WHERE status = 'running'",
        );
        $statement->execute();
        if ((int) $statement->fetchColumn() !== 0) {
            throw new \LogicException('V6 import is blocked while running legacy jobs exist.');
        }
    }

    /** @param array<string, mixed> $row */
    private function draft(array $row): DeliveryDraft
    {
        $envelope = $this->jsonObject($row['serialized_envelope'] ?? null, 'serialized_envelope');
        $wire = $this->objectField($envelope, 'message');
        $legacyName = $this->string($wire, 'name');
        $contentType = $this->eitherString($wire, 'contentType', 'content_type');
        $payload = $this->string($wire, 'payload');
        $encoding = $this->eitherString($wire, 'payloadEncoding', 'payload_encoding', 'plain');
        if ($encoding === 'base64') {
            $decoded = base64_decode($payload, true);
            if (!\is_string($decoded)) {
                throw new \UnexpectedValueException('Legacy payload has invalid base64 encoding.');
            }
            $payload = $decoded;
        } elseif ($encoding !== 'plain') {
            throw new \UnexpectedValueException('Legacy payload encoding is unsupported: ' . $encoding);
        }
        $message = ($this->configuration->message($legacyName)->decode)($payload, $contentType);
        $canonical = $this->codecs->encode($message);
        $target = $this->configuration->target($this->string($row, 'binding_id'));
        $binding = $this->binding($message, $target->targetId);

        $legacyMessageId = $this->string($row, 'message_id');
        $legacyCorrelationId = $this->string($row, 'correlation_id');
        $causation = $envelope['causationId'] ?? $envelope['causation_id'] ?? null;
        $createdAt = $this->eitherString(
            $envelope,
            'createdAt',
            'created_at',
            $this->string($row, 'created_at'),
        );

        return new DeliveryDraft(
            $this->identities->deliveryId(),
            new MessageMetadata(
                new MessageId($this->opaque('legacy-msg', $legacyMessageId)),
                new CorrelationId($this->opaque('legacy-cor', $legacyCorrelationId)),
                \is_string($causation) && $causation !== ''
                    ? new MessageId($this->opaque('legacy-msg', $causation))
                    : null,
                new \DateTimeImmutable($createdAt),
                [
                    'legacy_history_incomplete' => true,
                ],
            ),
            $canonical,
            $binding->id,
            $binding->handlerClass,
            $binding->method,
            $target->profileValue(),
            $this->policies->get($target->policy),
            role: $binding->role,
        );
    }

    /** @param array<string, mixed> $row */
    private function restoreState(DeliveryId $deliveryId, array $row): void
    {
        $attempts = $this->integer($row, 'attempts');
        $legacyState = $this->string($row, 'status');
        $state = match ($legacyState) {
            'pending' => $attempts === 0 ? DeliveryState::Accepted : DeliveryState::RetryWait,
            'succeeded' => DeliveryState::Succeeded,
            'failed' => DeliveryState::Failed,
            'cancelled' => DeliveryState::Cancelled,
            'interrupted' => DeliveryState::OutcomeUnknown,
            default => throw new \LogicException('Unsupported legacy state: ' . $legacyState),
        };
        $statement = $this->prepare(<<<'SQL'
            UPDATE message_bus__deliveries
            SET state = :state,
                attempt_count = :attempt_count,
                available_at = :available_at,
                cancellation_requested = :cancellation_requested,
                last_failure_category = :last_failure_category,
                accepted_at = :accepted_at,
                updated_at = :updated_at,
                finished_at = :finished_at
            WHERE delivery_id = :delivery_id
            SQL);
        $statement->execute([
            'state' => $state->value,
            'attempt_count' => $attempts,
            'available_at' => $this->string($row, 'available_at'),
            'cancellation_requested' => $this->postgresBool($row['cancellation_requested'] ?? false),
            'last_failure_category' => ($row['last_error'] ?? null) === null ? null : 'legacy',
            'accepted_at' => $this->string($row, 'created_at'),
            'updated_at' => $this->string($row, 'updated_at'),
            'finished_at' => $state->isTerminal()
                ? $this->nullableString($row, 'finished_at') ?? $this->string($row, 'updated_at')
                : null,
            'delivery_id' => $deliveryId->value,
        ]);
    }

    /** @param Message<mixed> $message */
    private function binding(Message $message, string $targetId): HandlerBinding
    {
        foreach ($this->registry->handlersFor($message) as $binding) {
            if ($binding->id === $targetId) {
                return $binding;
            }
        }

        throw new \LogicException('Current registry has no mapped target ' . $targetId . '.');
    }

    private function existing(string $legacyId): ?DeliveryId
    {
        $statement = $this->prepare(<<<'SQL'
            SELECT delivery_id FROM message_bus__legacy_delivery_map
            WHERE legacy_queue_job_id = :legacy_id
            SQL);
        $statement->execute(['legacy_id' => $legacyId]);
        $value = $statement->fetchColumn();

        return \is_string($value) ? new DeliveryId($value) : null;
    }

    /** @return array<string, mixed> */
    private function jsonObject(mixed $value, string $field): array
    {
        $decoded = \is_string($value) ? json_decode($value, true, 512, JSON_THROW_ON_ERROR) : $value;
        if (!\is_array($decoded) || array_is_list($decoded)) {
            throw new \UnexpectedValueException('Legacy ' . $field . ' must be a JSON object.');
        }
        $object = [];
        foreach ($decoded as $key => $item) {
            if (!\is_string($key)) {
                throw new \UnexpectedValueException('Legacy ' . $field . ' has a non-string key.');
            }
            $object[$key] = $item;
        }

        return $object;
    }

    /**
     * @param array<string, mixed> $value
     * @return array<string, mixed>
     */
    private function objectField(array $value, string $field): array
    {
        $fieldValue = $value[$field] ?? null;
        if (!\is_array($fieldValue) || array_is_list($fieldValue)) {
            throw new \UnexpectedValueException('Legacy envelope has no message object.');
        }
        $object = [];
        foreach ($fieldValue as $key => $item) {
            if (!\is_string($key)) {
                throw new \UnexpectedValueException('Legacy envelope message has a non-string key.');
            }
            $object[$key] = $item;
        }

        return $object;
    }

    private function opaque(string $prefix, string $legacy): string
    {
        if (preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._:-]{7,127}$/D', $legacy) === 1) {
            return $legacy;
        }

        return $prefix . ':' . hash('sha256', $legacy);
    }

    private function postgresBool(mixed $value): string
    {
        return \in_array($value, [true, 1, '1', 't', 'true'], true) ? 'true' : 'false';
    }

    private function prepare(string $sql): \PDOStatement
    {
        return $this->pdo->prepare(QualifiedSql::qualify($sql, $this->schema));
    }

    /** @return list<array<string, mixed>> */
    private function rows(\PDOStatement $statement): array
    {
        $values = $statement->fetchAll(\PDO::FETCH_ASSOC);
        $rows = [];
        foreach ($values as $value) {
            if (!\is_array($value)) {
                throw new \UnexpectedValueException('PostgreSQL row must be an array.');
            }
            $row = [];
            foreach ($value as $key => $field) {
                if (!\is_string($key)) {
                    throw new \UnexpectedValueException('PostgreSQL row has a non-string key.');
                }
                $row[$key] = $field;
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /** @param array<string, mixed> $row */
    private function string(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        if (!\is_string($value) && !\is_int($value)) {
            throw new \UnexpectedValueException('PostgreSQL field must be string-compatible: ' . $key);
        }

        return (string) $value;
    }

    /** @param array<string, mixed> $row */
    private function nullableString(array $row, string $key): ?string
    {
        $value = $row[$key] ?? null;
        if ($value !== null && !\is_string($value)) {
            throw new \UnexpectedValueException('PostgreSQL field must be string|null: ' . $key);
        }

        return $value;
    }

    /** @param array<string, mixed> $row */
    private function integer(array $row, string $key): int
    {
        $value = $row[$key] ?? null;
        if (!\is_int($value) && (!\is_string($value) || preg_match('/^-?[0-9]+$/D', $value) !== 1)) {
            throw new \UnexpectedValueException('PostgreSQL field must be an integer: ' . $key);
        }

        return (int) $value;
    }

    /** @param array<string, mixed> $row */
    private function eitherString(
        array $row,
        string $first,
        string $second,
        ?string $default = null,
    ): string {
        $value = $row[$first] ?? $row[$second] ?? $default;
        if (!\is_string($value)) {
            throw new \UnexpectedValueException('Legacy field must be a string: ' . $first);
        }

        return $value;
    }
}
