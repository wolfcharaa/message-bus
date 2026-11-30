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
