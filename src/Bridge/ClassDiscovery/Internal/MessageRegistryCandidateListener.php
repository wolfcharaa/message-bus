<?php

declare(strict_types=1);

namespace Wolfcharaa\MessageBus\Bridge\ClassDiscovery\Internal;

use Wolfcharaa\ClassDiscovery\DiscoveredClass;
use Wolfcharaa\ClassDiscovery\DiscoveryListener;
use Wolfcharaa\ClassDiscovery\MatchCollection;
use Wolfcharaa\ClassDiscovery\MethodAttributeTarget;
use Wolfcharaa\ClassDiscovery\MethodScope;
use Wolfcharaa\ClassDiscovery\TypeTarget;
use Wolfcharaa\MessageBus\Attribute\Handler;
use Wolfcharaa\MessageBus\Contract\Message;
use Wolfcharaa\MessageBus\Registry\RegistryClassCandidate;

/** @internal */
#[MethodAttributeTarget(Handler::class, MethodScope::Effective)]
#[TypeTarget(Message::class)]
final class MessageRegistryCandidateListener implements DiscoveryListener
{
    /** @var array<class-string, RegistryClassCandidate> */
    private array $candidates = [];

    private bool $finalized = false;

    public function listen(DiscoveredClass $class, MatchCollection $matches): void
    {
        if ($this->finalized) {
            throw new \LogicException('MessageBus registry candidates are already finalized.');
        }

        $this->candidates[$class->name()] = new RegistryClassCandidate(
            $class->name(),
            $class->sourcePath,
        );
    }

    public function finalize(): void
    {
        ksort($this->candidates, SORT_STRING);
        $this->finalized = true;
    }

    /** @return list<RegistryClassCandidate> */
    public function candidates(): array
    {
        if (!$this->finalized) {
            throw new \LogicException('MessageBus registry candidates are not finalized.');
        }

        return array_values($this->candidates);
    }
}
