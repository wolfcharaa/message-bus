<?php

declare(strict_types=1);

const BASELINE_SCHEMA = 'message-bus-stable-compatibility-baseline/v1';
const BASELINE_LINE = '7.0';
const BASELINE_REF = 'v7.0.0-beta.9';
const BASELINE_COMMIT = '55ba8baccdc4d6083a6c3e454cf0f9e01e1d1ade';

$root = dirname(__DIR__);
$baselinePath = $root . '/resources/compatibility-baselines/7.0.json';
$mode = $argv[1] ?? '--check';
if (!in_array($mode, ['--check', '--freeze-baseline'], true)) {
    fwrite(STDERR, "Usage: php tools/stable-compatibility-check.php [--check|--freeze-baseline]\n");
    exit(2);
}

$candidate = currentContract($root);
if ($mode === '--freeze-baseline') {
    if (is_file($baselinePath)) {
        throw new RuntimeException('Refusing to overwrite immutable baseline: ' . $baselinePath);
    }
    if (!is_dir(dirname($baselinePath))
        && !mkdir(dirname($baselinePath), 0775, true)
        && !is_dir(dirname($baselinePath))) {
        throw new RuntimeException('Cannot create compatibility baseline directory.');
    }
    file_put_contents(
        $baselinePath,
        json_encode($candidate, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL,
    );
    assertCounterexamplesRejected($candidate);
    fwrite(STDOUT, sprintf(
        "Froze stable %s compatibility baseline from %s (%s): %d public symbols, %d catalogs.\n",
        BASELINE_LINE,
        BASELINE_REF,
        BASELINE_COMMIT,
        count($candidate['public_api']['symbols']),
        count($candidate['catalogs']),
    ));
    exit(0);
}

if (!is_file($baselinePath)) {
    throw new RuntimeException('Stable compatibility baseline is missing: ' . $baselinePath);
}
$baseline = jsonDocument($baselinePath);
if (($baseline['schema'] ?? null) !== BASELINE_SCHEMA
    || ($baseline['line'] ?? null) !== BASELINE_LINE
    || ($baseline['source']['ref'] ?? null) !== BASELINE_REF
    || ($baseline['source']['commit'] ?? null) !== BASELINE_COMMIT) {
    throw new RuntimeException('Stable compatibility baseline identity is invalid.');
}

assertStableContract($baseline, $candidate);
assertCounterexamplesRejected($baseline);
fwrite(STDOUT, sprintf(
    "Stable %s compatibility baseline passes: %d public symbols, %d catalogs; destructive self-tests rejected.\n",
    BASELINE_LINE,
    count($baseline['public_api']['symbols']),
    count($baseline['catalogs']),
));

/** @return array<string, mixed> */
function currentContract(string $root): array
{
    $manifest = jsonDocument($root . '/resources/public-api.json');
    if (($manifest['schema'] ?? null) !== 'message-bus-public-api/v1') {
        throw new RuntimeException('Public API manifest schema is invalid.');
    }
    $rawSymbols = $manifest['symbols'] ?? null;
    if (!is_array($rawSymbols) || !array_is_list($rawSymbols)) {
        throw new RuntimeException('Public API symbols must be a list.');
    }

    $symbols = [];
    foreach ($rawSymbols as $rawSymbol) {
        if (!is_array($rawSymbol) || array_is_list($rawSymbol) || !is_string($rawSymbol['name'] ?? null)) {
            throw new RuntimeException('Public API symbol is invalid.');
        }
        $name = $rawSymbol['name'];
        $symbols[$name] = [
            'kind' => value($rawSymbol, 'kind'),
            'role' => value($rawSymbol, 'role'),
            'final' => value($rawSymbol, 'final'),
            'readonly' => value($rawSymbol, 'readonly'),
            'parent' => $rawSymbol['parent'] ?? null,
            'interfaces' => stringList($rawSymbol, 'interfaces', $name),
            'methods' => stringList($rawSymbol, 'methods', $name),
            'properties' => stringList($rawSymbol, 'properties', $name),
            'constants' => stringList($rawSymbol, 'constants', $name),
            'enum_cases' => stringList($rawSymbol, 'enum_cases', $name),
        ];
    }
    ksort($symbols, SORT_STRING);

    $catalogs = [];
    foreach (['cli', 'diagnostics', 'runtime-events', 'wire'] as $name) {
        $catalogs[$name] = jsonDocument($root . '/resources/compatibility/' . $name . '.json');
    }

    return [
        'schema' => BASELINE_SCHEMA,
        'line' => BASELINE_LINE,
        'source' => [
            'ref' => BASELINE_REF,
            'commit' => BASELINE_COMMIT,
        ],
        'public_api' => [
            'schema' => $manifest['schema'],
            'symbols' => $symbols,
        ],
        'catalogs' => $catalogs,
    ];
}

/** @return array<string, mixed> */
function jsonDocument(string $path): array
{
    $contents = file_get_contents($path);
    if (!is_string($contents)) {
        throw new RuntimeException('Cannot read JSON document: ' . $path);
    }
    $value = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($value) || array_is_list($value)) {
        throw new RuntimeException('JSON document must be an object: ' . $path);
    }

    return $value;
}

/** @param array<string, mixed> $values */
function value(array $values, string $key): mixed
{
    if (!array_key_exists($key, $values)) {
        throw new RuntimeException('Missing public API field: ' . $key);
    }

    return $values[$key];
}

/** @param array<string, mixed> $values @return list<string> */
function stringList(array $values, string $key, string $symbol): array
{
    $list = $values[$key] ?? null;
    if (!is_array($list) || !array_is_list($list) || array_filter($list, 'is_string') !== $list) {
        throw new RuntimeException($symbol . ' has an invalid ' . $key . ' list.');
    }
    sort($list, SORT_STRING);

    return $list;
}

function assertContractSubset(mixed $baseline, mixed $candidate, string $path): void
{
    if (is_array($baseline)) {
        if (!is_array($candidate) || array_is_list($baseline) !== array_is_list($candidate)) {
            throw new RuntimeException('Compatibility type changed at ' . $path . '.');
        }
        if (array_is_list($baseline)) {
            foreach ($baseline as $item) {
                if (!in_array($item, $candidate, true)) {
                    throw new RuntimeException(
                        'Compatibility value was removed or changed at ' . $path . ': '
                        . json_encode($item, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                    );
                }
            }

            return;
        }
        foreach ($baseline as $key => $value) {
            if (!array_key_exists($key, $candidate)) {
                throw new RuntimeException('Compatibility key was removed at ' . $path . '.' . $key . '.');
            }
            assertContractSubset($value, $candidate[$key], $path . '.' . $key);
        }

        return;
    }
    if ($baseline !== $candidate) {
        throw new RuntimeException('Compatibility value changed at ' . $path . '.');
    }
}

/** @param array<string, mixed> $baseline @param array<string, mixed> $candidate */
function assertStableContract(array $baseline, array $candidate): void
{
    assertContractSubset($baseline, $candidate, '$');

    $baselineSymbols = $baseline['public_api']['symbols'] ?? null;
    $candidateSymbols = $candidate['public_api']['symbols'] ?? null;
    if (!is_array($baselineSymbols) || !is_array($candidateSymbols)) {
        throw new RuntimeException('Public API symbols are unavailable for stable comparison.');
    }
    foreach ($baselineSymbols as $name => $symbol) {
        $candidateSymbol = $candidateSymbols[$name] ?? null;
        if (!is_string($name) || !is_array($symbol) || !is_array($candidateSymbol)) {
            throw new RuntimeException('Public API symbol is unavailable for stable comparison.');
        }
        if (($symbol['kind'] ?? null) === 'interface') {
            assertExact(
                $symbol['methods'] ?? null,
                $candidateSymbol['methods'] ?? null,
                '$.public_api.symbols.' . $name . '.methods',
            );
        }
    }

    $baselineEvents = $baseline['catalogs']['runtime-events']['events'] ?? null;
    $candidateEvents = $candidate['catalogs']['runtime-events']['events'] ?? null;
    if (!is_array($baselineEvents) || !is_array($candidateEvents)) {
        throw new RuntimeException('Runtime event definitions are unavailable for stable comparison.');
    }
    foreach ($baselineEvents as $name => $definition) {
        assertExact(
            $definition,
            $candidateEvents[$name] ?? null,
            '$.catalogs.runtime-events.events.' . $name,
        );
    }

    $baselineCommands = $baseline['catalogs']['cli']['commands'] ?? null;
    $candidateCommands = $candidate['catalogs']['cli']['commands'] ?? null;
    if (!is_array($baselineCommands) || !is_array($candidateCommands)) {
        throw new RuntimeException('CLI definitions are unavailable for stable comparison.');
    }
    foreach ($baselineCommands as $name => $definition) {
        assertExact(
            $definition,
            $candidateCommands[$name] ?? null,
            '$.catalogs.cli.commands.' . $name,
        );
    }
    assertExact(
        $baseline['catalogs']['cli']['error']['fields'] ?? null,
        $candidate['catalogs']['cli']['error']['fields'] ?? null,
        '$.catalogs.cli.error.fields',
    );
    assertExact(
        $baseline['catalogs']['wire']['payload_contract'] ?? null,
        $candidate['catalogs']['wire']['payload_contract'] ?? null,
        '$.catalogs.wire.payload_contract',
    );
}

function assertExact(mixed $baseline, mixed $candidate, string $path): void
{
    if ($baseline !== $candidate) {
        throw new RuntimeException('Stable compatibility definition changed at ' . $path . '.');
    }
}

/** @param array<string, mixed> $baseline */
function assertCounterexamplesRejected(array $baseline): void
{
    $symbols = $baseline['public_api']['symbols'] ?? null;
    $commands = $baseline['catalogs']['cli']['commands'] ?? null;
    if (!is_array($symbols) || array_is_list($symbols) || !is_array($commands) || array_is_list($commands)) {
        throw new RuntimeException('Baseline cannot run destructive self-tests.');
    }

    $removedSymbol = $baseline;
    $symbolName = array_key_first($symbols);
    if (!is_string($symbolName)) {
        throw new RuntimeException('No public symbol is available for the removal self-test.');
    }
    unset($removedSymbol['public_api']['symbols'][$symbolName]);
    expectRejected($baseline, $removedSymbol, 'public symbol removal');

    $changedSignature = $baseline;
    [$methodSymbol, $methodIndex] = firstListValue($symbols, 'methods');
    $changedSignature['public_api']['symbols'][$methodSymbol]['methods'][$methodIndex] .= ' changed';
    expectRejected($baseline, $changedSignature, 'public method signature change');

    $changedEnum = $baseline;
    [$enumSymbol, $enumIndex] = firstBackedEnumValue($symbols);
    $changedEnum['public_api']['symbols'][$enumSymbol]['enum_cases'][$enumIndex] .= '-changed';
    expectRejected($baseline, $changedEnum, 'backed enum value change');

    $extendedInterface = $baseline;
    $interface = firstSymbolOfKind($symbols, 'interface');
    $extendedInterface['public_api']['symbols'][$interface]['methods'][] = 'newMethod(): void';
    expectRejected($baseline, $extendedInterface, 'SPI interface method addition');

    $removedCommand = $baseline;
    $command = array_key_first($commands);
    if (!is_string($command)) {
        throw new RuntimeException('No CLI command is available for the removal self-test.');
    }
    unset($removedCommand['catalogs']['cli']['commands'][$command]);
    expectRejected($baseline, $removedCommand, 'CLI command removal');

    $changedCommand = $baseline;
    $changedCommand['catalogs']['cli']['commands'][$command]['failure'][] = 99;
    expectRejected($baseline, $changedCommand, 'CLI exit-code addition');

    $changedEvent = $baseline;
    $events = $baseline['catalogs']['runtime-events']['events'] ?? null;
    if (!is_array($events) || array_is_list($events)) {
        throw new RuntimeException('No runtime event is available for a destructive self-test.');
    }
    $event = array_key_first($events);
    if (!is_string($event)) {
        throw new RuntimeException('No runtime event is available for a destructive self-test.');
    }
    $changedEvent['catalogs']['runtime-events']['events'][$event]['required_fields'][] = 'new_required_field';
    expectRejected($baseline, $changedEvent, 'runtime event required-field addition');
}

/**
 * @param array<string, mixed> $symbols
 * @return array{string, int}
 */
function firstListValue(array $symbols, string $field): array
{
    foreach ($symbols as $name => $symbol) {
        if (is_string($name) && is_array($symbol) && is_string($symbol[$field][0] ?? null)) {
            return [$name, 0];
        }
    }
    throw new RuntimeException('No ' . $field . ' value is available for a destructive self-test.');
}

/** @param array<string, mixed> $symbols @return array{string, int} */
function firstBackedEnumValue(array $symbols): array
{
    foreach ($symbols as $name => $symbol) {
        $cases = is_array($symbol) ? ($symbol['enum_cases'] ?? null) : null;
        if (!is_string($name) || !is_array($cases)) {
            continue;
        }
        foreach ($cases as $index => $case) {
            if (is_int($index) && is_string($case) && str_contains($case, ' = ')) {
                return [$name, $index];
            }
        }
    }
    throw new RuntimeException('No backed enum value is available for a destructive self-test.');
}

/** @param array<string, mixed> $symbols */
function firstSymbolOfKind(array $symbols, string $kind): string
{
    foreach ($symbols as $name => $symbol) {
        if (is_string($name) && is_array($symbol) && ($symbol['kind'] ?? null) === $kind) {
            return $name;
        }
    }
    throw new RuntimeException('No ' . $kind . ' is available for a destructive self-test.');
}

/** @param array<string, mixed> $baseline @param array<string, mixed> $candidate */
function expectRejected(array $baseline, array $candidate, string $name): void
{
    try {
        assertStableContract($baseline, $candidate);
    } catch (RuntimeException) {
        return;
    }
    throw new RuntimeException('Compatibility self-test was not rejected: ' . $name . '.');
}
