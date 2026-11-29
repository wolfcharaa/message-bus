<?php

declare(strict_types=1);

namespace Wolfcharaa\MessageBus\Tests;

use PHPUnit\Framework\TestCase;
use Wolfcharaa\MessageBus\Context\MessageContext;
use Wolfcharaa\MessageBus\Contract\Query;
use Wolfcharaa\MessageBus\Middleware\HandlerMiddleware;
use Wolfcharaa\MessageBus\Registry\RegistryArtifact;
use Wolfcharaa\MessageBus\Worker\WorkerProfileId;

final class RegistryArtifactValidationTest extends TestCase
{
    public function testArtifactBuildIdentityErrorsNameTheExactContract(): void
    {
        try {
            new RegistryArtifact('fingerprint', [], ' invalid build', 'hash');
            self::fail('Invalid application build ID was accepted.');
        } catch (\InvalidArgumentException $failure) {
            self::assertSame(
                'Registry artifact applicationBuildId must match [a-zA-Z0-9][a-zA-Z0-9._:-]{0,127}.',
                $failure->getMessage(),
            );
        }

        $artifact = new RegistryArtifact('fingerprint', [], 'release-1', 'hash');

        try {
            $artifact->assertApplicationBuildId('release-2');
            self::fail('Registry artifact accepted another application build ID.');
        } catch (\UnexpectedValueException $failure) {
            self::assertSame(
                'Compiled registry artifact application build ID does not match.',
                $failure->getMessage(),
            );
        }
    }

    public function testMalformedJsonStructuresNameTheExactArtifactLocationAndExpectedShape(): void
    {
        $cases = [
            'root list' => [
                '[]',
                'Compiled registry artifact root must be a JSON object; got list.',
            ],
            'schema' => [
                '{"schema":1}',
                'Compiled registry artifact schema must be 2; got 1.',
            ],
            'root key' => [
                '{"0":"invalid","schema":2}',
                'Compiled registry artifact root key must be a string; got 0.',
            ],
            'registry fingerprint' => [
                '{"schema":2,"bindings":[],"application_build_id":null,"content_hash":"hash"}',
                'Compiled registry field must be a string: registry_fingerprint',
            ],
            'application build ID type' => [
                '{"schema":2,"registry_fingerprint":"fingerprint","bindings":[],"application_build_id":42,"content_hash":"hash"}',
                'Compiled registry field must be string|null: application_build_id',
            ],
            'bindings type' => [
                '{"schema":2,"registry_fingerprint":"fingerprint","bindings":"invalid","application_build_id":null,"content_hash":"hash"}',
                'Compiled registry bindings must be a list.',
            ],
            'binding shape' => [
                '{"schema":2,"registry_fingerprint":"fingerprint","bindings":[[]],"application_build_id":null,"content_hash":"hash"}',
                'Compiled registry binding #0 must be a JSON object; got list.',
            ],
            'binding field type' => [
                '{"schema":2,"registry_fingerprint":"fingerprint","bindings":[{"id":[]}],"application_build_id":null,"content_hash":"hash"}',
                'Compiled registry binding #0 field "id" must use a string key and bool|int|string|null value; got array.',
            ],
            'content hash' => [
                '{"schema":2,"registry_fingerprint":"fingerprint","bindings":[],"application_build_id":null,"content_hash":"invalid"}',
                'Compiled registry artifact hash does not match its content.',
            ],
        ];

        foreach ($cases as $case => [$json, $message]) {
            try {
                RegistryArtifact::fromJson($json);
                self::fail('Malformed registry artifact was accepted: ' . $case);
            } catch (\UnexpectedValueException $failure) {
                self::assertSame($message, $failure->getMessage(), $case);
            }
        }
    }

    public function testInvalidBindingReferencesNameTheBindingFieldAndValue(): void
    {
        $base = [
            'id' => ArtifactValidationQuery::class,
            'message_class' => ArtifactValidationQuery::class,
            'role' => 'query',
            'handler_class' => ArtifactValidationHandler::class,
            'handler_method' => '__invoke',
            'context_class' => null,
            'subscription_id' => null,
        ];
        $cases = [
            'missing required field' => [
                ['id' => 'binding'],
                'Compiled registry binding #0 field "message_class" must be a string; got null.',
            ],
            'message class' => [
                [...$base, 'message_class' => 'Application\MissingMessage'],
                'Compiled registry binding #0 message_class "Application\MissingMessage" must be an autoloadable class implementing Wolfcharaa\MessageBus\Contract\Message.',
            ],
            'handler class' => [
                [...$base, 'handler_class' => 'Application\MissingHandler'],
                'Compiled registry binding #0 handler_class "Application\MissingHandler" must be an autoloadable class.',
            ],
            'handler method' => [
                [...$base, 'handler_method' => 'missingMethod'],
                'Compiled registry binding #0 handler_method "missingMethod" must exist on handler_class "'
                    . ArtifactValidationHandler::class . '".',
            ],
            'context class' => [
                [...$base, 'context_class' => \stdClass::class],
                'Compiled registry binding #0 context_class "stdClass" must be an autoloadable class implementing ' . MessageContext::class . '.',
            ],
            'role' => [
                [...$base, 'role' => 'invalid'],
                'Compiled registry binding #0 role "invalid" must be one of: query, request, command, event.',
            ],
        ];

        foreach ($cases as $case => [$binding, $message]) {
            $artifact = new RegistryArtifact('fingerprint', [$binding], null, 'unchecked-in-memory-hash');

            try {
                $artifact->registry();
                self::fail('Invalid registry binding was accepted: ' . $case);
            } catch (\UnexpectedValueException $failure) {
                self::assertSame($message, $failure->getMessage(), $case);
            }
        }
    }

    public function testInvalidMiddlewareReferenceNamesArtifactBindingAndListPosition(): void
    {
        $artifact = new RegistryArtifact('fingerprint', [[
            'id' => ArtifactValidationQuery::class,
            'message_class' => ArtifactValidationQuery::class,
            'role' => 'query',
            'handler_class' => ArtifactValidationHandler::class,
            'handler_method' => '__invoke',
            'context_class' => null,
            'subscription_id' => null,
            'middleware' => [\stdClass::class],
        ]], null, 'unchecked-in-memory-hash');

        try {
            $artifact->registry();
            self::fail('Invalid artifact middleware was accepted.');
        } catch (\UnexpectedValueException $failure) {
            self::assertSame(
                'Compiled registry binding #0 middleware[0] "stdClass" must be an autoloadable class implementing '
                . HandlerMiddleware::class . '.',
                $failure->getMessage(),
            );
        }
    }

    public function testInvalidDeliveryRouteNamesArtifactBindingAndExactCause(): void
    {
        $base = [
            'id' => ArtifactValidationQuery::class,
            'message_class' => ArtifactValidationQuery::class,
            'role' => 'query',
            'handler_class' => ArtifactValidationHandler::class,
            'handler_method' => '__invoke',
            'context_class' => null,
            'subscription_id' => null,
            'middleware' => [],
            'delivery_profile_class' => TestWorkerProfile::class,
            'delivery_profile_case' => TestWorkerProfile::Default->name,
            'delivery_profile_value' => TestWorkerProfile::Default->value,
            'delivery_policy_class' => TestDeliveryPolicy::class,
            'delivery_policy_case' => TestDeliveryPolicy::Default->name,
            'delivery_policy_value' => TestDeliveryPolicy::Default->value,
        ];

        try {
            (new RegistryArtifact('fingerprint', [[
                ...$base,
                'delivery_profile_class' => \stdClass::class,
            ]], null, 'unchecked-in-memory-hash'))->registry();
            self::fail('Non-enum artifact worker profile was accepted.');
        } catch (\UnexpectedValueException $failure) {
            self::assertSame(
                'Compiled registry binding #0 delivery_profile_class "stdClass" must be an autoloadable enum '
                    . 'implementing ' . WorkerProfileId::class . '.',
                $failure->getMessage(),
            );
            self::assertNull($failure->getPrevious());
        }

        try {
            (new RegistryArtifact('fingerprint', [[
                ...$base,
                'delivery_policy_value' => 'changed-after-build',
            ]], null, 'unchecked-in-memory-hash'))->registry();
            self::fail('Changed enum-backed policy value was accepted.');
        } catch (\UnexpectedValueException $failure) {
            self::assertSame(
                'Compiled registry binding #0 delivery_policy '
                    . TestDeliveryPolicy::class . '::Default has backed value "default" '
                    . 'but artifact stores "changed-after-build"; rebuild the registry artifact.',
                $failure->getMessage(),
            );
            self::assertNull($failure->getPrevious());
        }
    }

    public function testMalformedDeliveryMetadataAndMiddlewareNameTheExactArtifactLocation(): void
    {
        $base = [
            'id' => ArtifactValidationQuery::class,
            'message_class' => ArtifactValidationQuery::class,
            'role' => 'query',
            'handler_class' => ArtifactValidationHandler::class,
            'handler_method' => '__invoke',
            'context_class' => null,
            'subscription_id' => null,
            'middleware' => [],
            'delivery_profile_class' => TestWorkerProfile::class,
            'delivery_profile_case' => TestWorkerProfile::Default->name,
            'delivery_profile_value' => TestWorkerProfile::Default->value,
            'delivery_policy_class' => TestDeliveryPolicy::class,
            'delivery_policy_case' => TestDeliveryPolicy::Default->name,
            'delivery_policy_value' => TestDeliveryPolicy::Default->value,
        ];
        $cases = [
            'route with only a profile' => [[
                ...$base,
                'delivery_policy_class' => null,
                'delivery_policy_case' => null,
                'delivery_policy_value' => null,
            ], 'Compiled registry binding #0 delivery route must contain both a worker profile enum '
                . 'and a delivery policy enum.', null],
            'incomplete profile tuple' => [[
                ...$base,
                'delivery_profile_value' => null,
            ], 'Compiled registry binding #0 delivery_profile must contain class, case, and string value together.', null],
            'missing profile case' => [[
                ...$base,
                'delivery_profile_case' => 'MissingCase',
            ], 'Compiled registry binding #0 delivery_profile_case "MissingCase" does not exist on enum '
                . TestWorkerProfile::class . '.', null],
            'integer-backed profile case' => [[
                ...$base,
                'delivery_profile_class' => IntegerWorkerProfile::class,
                'delivery_profile_case' => IntegerWorkerProfile::Invalid->name,
                'delivery_profile_value' => '1',
            ], 'Compiled registry binding #0 delivery route is invalid: DeliveryRoute profile '
                . IntegerWorkerProfile::class . '::Invalid must be backed by a non-empty string; got int.',
                \InvalidArgumentException::class],
            'middleware object instead of list' => [[
                ...$base,
                'middleware' => ['first' => HandlerMiddleware::class],
            ], 'Compiled registry field must be a list of strings: middleware', null],
            'non-string middleware item' => [[
                ...$base,
                'middleware' => [42],
            ], 'Compiled registry field must be a list of strings: middleware', null],
        ];

        foreach ($cases as $case => [$binding, $message, $causeClass]) {
            try {
                $this->artifactWithUncheckedBinding($binding)->registry();
                self::fail('Malformed registry artifact was accepted: ' . $case);
            } catch (\UnexpectedValueException $failure) {
                self::assertSame($message, $failure->getMessage(), $case);
                if ($causeClass === null) {
                    self::assertNull($failure->getPrevious(), $case);
                } else {
                    self::assertInstanceOf($causeClass, $failure->getPrevious(), $case);
                }
            }
        }
    }

    /** @param array<string, mixed> $binding */
    private function artifactWithUncheckedBinding(array $binding): RegistryArtifact
    {
        // Deliberately bypass the constructor PHPDoc to emulate corrupted persisted artifacts.
        /** @var list<array<string, bool|int|string|list<string>|null>> $bindings */
        $bindings = [$binding];

        return new RegistryArtifact('fingerprint', $bindings, null, 'unchecked-in-memory-hash');
    }
}

/** @implements Query<string> */
final readonly class ArtifactValidationQuery implements Query {}

final readonly class ArtifactValidationHandler
{
    public function __invoke(ArtifactValidationQuery $query): string
    {
        return $query::class;
    }
}
