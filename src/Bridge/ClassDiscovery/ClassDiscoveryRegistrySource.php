<?php

declare(strict_types=1);

namespace Wolfcharaa\MessageBus\Bridge\ClassDiscovery;

use Wolfcharaa\ClassDiscovery\DescribedDiscoverySource;
use Wolfcharaa\ClassDiscovery\DiscoveryEngine;
use Wolfcharaa\ClassDiscovery\DiscoveryFailed;
use Wolfcharaa\MessageBus\Bridge\ClassDiscovery\Internal\MessageRegistryCandidateListener;
use Wolfcharaa\MessageBus\Internal\Registry\RegistryDiagnosticFactory;
use Wolfcharaa\MessageBus\Registry\RefreshableRegistryClassDiscoverySource;
use Wolfcharaa\MessageBus\Registry\RegistryClassDiscoveryResources;
use Wolfcharaa\MessageBus\Registry\RegistryClassDiscoveryResult;

/**
 * Adapts an explicit Class Discovery source to MessageBus registry compilation.
 *
 * The adapter does not own artifact storage or refresh policy. Use it with
 * RegistryArtifactLoader::load(..., RegistryRefreshPolicy::WhenStale, $source)
 * in development and omit it entirely from PrecompiledOnly production loads.
 *
 * @api tooling
 */
final readonly class ClassDiscoveryRegistrySource implements RefreshableRegistryClassDiscoverySource
{
    public function __construct(private DescribedDiscoverySource $source) {}

    /** @return iterable<class-string> */
    public function classes(): iterable
    {
        foreach ($this->discover()->candidates as $candidate) {
            yield $candidate->class;
        }
    }

    public function discover(): RegistryClassDiscoveryResult
    {
        $listener = new MessageRegistryCandidateListener();

        try {
            (new DiscoveryEngine())->run([$this->source], [$listener]);
        } catch (DiscoveryFailed $failure) {
            $diagnostic = $failure->diagnostics()[0];

            return new RegistryClassDiscoveryResult(
                candidates: [],
                diagnostics: [RegistryDiagnosticFactory::error(
                    code: 'MBR031',
                    summary: 'Class Discovery could not build the MessageBus registry candidate set.',
                    symbol: $diagnostic->subject,
                    expected: 'the configured Class Discovery source completes and yields Message or Handler classes',
                    actual: \sprintf(
                        'Class Discovery stopped with %s during %s',
                        $diagnostic->code,
                        $diagnostic->phase->value,
                    ),
                    causeClass: $diagnostic->causeClass ?? $failure::class,
                    sourcePath: $diagnostic->sourcePath,
                    subjectKind: $diagnostic->subjectKind,
                )],
                primaryCause: $failure,
            );
        }

        return new RegistryClassDiscoveryResult($listener->candidates());
    }

    public function resources(): RegistryClassDiscoveryResources
    {
        $description = $this->source->describe();
        $files = [];
        $directories = [];
        foreach ($description->resources as $resource) {
            if ($resource->directory) {
                $directories[] = $resource->path;
            } else {
                $files[] = $resource->path;
            }
        }

        return new RegistryClassDiscoveryResources(
            $description->configurationFingerprint,
            $files,
            $directories,
        );
    }
}
