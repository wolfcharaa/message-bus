<?php

declare(strict_types=1);

namespace Wolfcharaa\MessageBus\Tests;

use Wolfcharaa\MessageBus\Delivery\DeliveryPolicyId;
use Wolfcharaa\MessageBus\Worker\WorkerProfileId;

enum TestWorkerProfile: string implements WorkerProfileId
{
    case Default = 'default';
    case Command = 'command-lane';
    case Event = 'event-lane';
    case Priority = 'priority';
    case Missing = 'missing-profile';
}

enum TestDeliveryPolicy: string implements DeliveryPolicyId
{
    case Empty = '';
    case Default = 'default';
    case Command = 'command-policy';
    case Event = 'event-policy';
    case Override = 'override';
    case Successful = 'successful';
    case Retry = 'retry';
    case ShortRetention = 'short-retention';
    case Retrying = 'retrying';
    case CancelBeforeStart = 'cancel-before-start';
    case CancelRunning = 'cancel-running';
    case LostSafe = 'lost-safe';
    case LeaseRecovery = 'lease-recovery';
    case Replay = 'replay';
    case Source = 'source';
    case NonIdempotentReplay = 'non-idempotent-replay';
    case SafeReplay = 'safe-replay';
    case Idempotent = 'idempotent';
    case Unsafe = 'unsafe';
    case UnsafeLostRetry = 'unsafe-lost-retry';
    case Invalid = 'invalid';
    case Middleware = 'middleware';
    case InvalidPolicy = 'invalid-policy';
    case Integration = 'integration';
    case Manual = 'manual';
    case Policy = 'policy';
    case Safe = 'safe';
    case Operations = 'operations';
    case OperationsReplay = 'operations-replay';
    case Signal = 'signal';
    case Terminal = 'terminal';
    case Classifier = 'classifier';
    case Missing = 'missing-policy';
}

enum IntegerWorkerProfile: int implements WorkerProfileId
{
    case Invalid = 1;
}

enum IntegerDeliveryPolicy: int implements DeliveryPolicyId
{
    case Invalid = 1;
}

enum AlternateWorkerProfile: string implements WorkerProfileId
{
    case Default = 'default';
}

enum AlternateDeliveryPolicy: string implements DeliveryPolicyId
{
    case Default = 'default';
}
