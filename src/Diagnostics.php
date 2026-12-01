<?php

declare(strict_types=1);

namespace Wolfcharaa\MessageBus\Diagnostics;

/**
 * Primary owner expected to correct one library diagnostic.
 *
 * The owner identifies the first boundary to inspect, not legal blame. A
 * protected cause may still show that a secondary dependency failed.
 *
 * @api application
 */
enum DiagnosticOwner: string
{
    case ApplicationDeveloper = 'application_developer';
    case HostIntegrator = 'host_integrator';
    case BuildRelease = 'build_release';
    case OperatorInfrastructure = 'operator_infrastructure';
    case DataMigration = 'data_migration';
}

/**
 * Deferred framework-neutral diagnostic text for a presentation translator.
 *
 * The stable diagnostic code is the message ID in the `message_bus` domain.
 * `$fallback` is safe canonical English text used when no translator or catalog
 * entry is available. Machine-readable diagnostic fields remain unchanged.
 *
 * @api application
 */
final readonly class DiagnosticMessage
{
    public const string TRANSLATION_DOMAIN = 'message_bus';

    public function __construct(
        public string $id,
        public string $fallback,
    ) {
        if (preg_match('/^[A-Z][A-Z0-9._-]{2,31}$/D', $this->id) !== 1) {
            throw new \InvalidArgumentException(
                'Diagnostic translation ID must match [A-Z][A-Z0-9._-]{2,31}.',
            );
        }
        if ($this->fallback === '') {
            throw new \InvalidArgumentException('Diagnostic translation fallback must not be empty.');
        }
    }
}

/**
 * Safe actionable meaning attached to a stable MessageBus diagnostic code.
 *
 * Advice never contains payloads, credentials, arbitrary exception messages,
 * or private paths. Use the protected previous exception or RuntimeFailureSink
 * for sensitive operational detail.
 *
 * @api application
 */
final readonly class DiagnosticAdvice
{
    public function __construct(
        public DiagnosticOwner $owner,
        public string $cause,
        public string $remediation,
        public string $verification,
        public string $retryGuidance,
    ) {
        foreach ([
            'cause' => $this->cause,
            'remediation' => $this->remediation,
            'verification' => $this->verification,
            'retryGuidance' => $this->retryGuidance,
        ] as $field => $value) {
            if ($value === '') {
                throw new \InvalidArgumentException('Diagnostic advice field ' . $field . ' must not be empty.');
            }
        }
    }

    /** Creates the deferred localized headline for this diagnostic code. */
    public function translation(string $code): DiagnosticMessage
    {
        return new DiagnosticMessage($code, $this->cause);
    }

    /**
     * @return array{
     *     owner: string,
     *     cause: string,
     *     remediation: string,
     *     verification: string,
     *     retry_guidance: string
     * }
     */
    public function normalized(): array
    {
        return [
            'owner' => $this->owner->value,
            'cause' => $this->cause,
            'remediation' => $this->remediation,
            'verification' => $this->verification,
            'retry_guidance' => $this->retryGuidance,
        ];
    }
}
