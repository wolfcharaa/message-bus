<?php

declare(strict_types=1);

$coveragePath = $argv[1] ?? '/tmp/messagebus-coverage.xml';
$sourceRoot = dirname(__DIR__) . '/src';

if (!is_file($coveragePath)) {
    fwrite(STDERR, 'Throw coverage report does not exist: ' . $coveragePath . PHP_EOL);
    exit(1);
}

$coverage = simplexml_load_file($coveragePath);
if (!$coverage instanceof SimpleXMLElement) {
    fwrite(STDERR, 'Throw coverage report is not valid Clover XML: ' . $coveragePath . PHP_EOL);
    exit(1);
}

/** @var array<string, array<int, int>> $statementCounts */
$statementCounts = [];
foreach ($coverage->xpath('//file') ?: [] as $file) {
    $path = (string) $file['name'];
    foreach ($file->line as $line) {
        if ((string) $line['type'] === 'stmt') {
            $statementCounts[$path][(int) $line['num']] = (int) $line['count'];
        }
    }
}

$files = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($sourceRoot, FilesystemIterator::SKIP_DOTS),
);
$total = 0;
$covered = 0;
$missing = [];

foreach ($files as $file) {
    if (!$file instanceof SplFileInfo || !$file->isFile() || $file->getExtension() !== 'php') {
        continue;
    }
    $path = $file->getPathname();
    $source = file_get_contents($path);
    if (!is_string($source)) {
        fwrite(STDERR, 'Cannot read source file for throw coverage: ' . $path . PHP_EOL);
        exit(1);
    }

    $tokens = token_get_all($source);
    $currentLine = 1;
    foreach ($tokens as $index => $token) {
        $text = is_array($token) ? $token[1] : $token;
        $startLine = is_array($token) ? $token[2] : $currentLine;
        if (is_array($token) && $token[0] === T_THROW) {
            $endLine = throwExpressionEndLine($tokens, $index, $startLine);
            $counts = [];
            for ($line = $startLine; $line <= $endLine; ++$line) {
                if (isset($statementCounts[$path][$line])) {
                    $counts[] = $statementCounts[$path][$line];
                }
            }
            if ($counts !== []) {
                ++$total;
                if (max($counts) > 0) {
                    ++$covered;
                } else {
                    $missing[] = str_replace(dirname(__DIR__) . '/', '', $path)
                        . ':' . $startLine . ($endLine === $startLine ? '' : '-' . $endLine);
                }
            }
        }
        $currentLine = $startLine + substr_count($text, "\n");
    }
}

if ($missing !== []) {
    fwrite(STDERR, 'Executable throw coverage is ' . $covered . '/' . $total . '; missing:' . PHP_EOL);
    fwrite(STDERR, implode(PHP_EOL, $missing) . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, 'Executable throw coverage is ' . $covered . '/' . $total . ' (100%).' . PHP_EOL);

/** @param list<array{int, string, int}|string> $tokens */
function throwExpressionEndLine(array $tokens, int $throwIndex, int $startLine): int
{
    $relativeDepth = 0;
    $endLine = $startLine;
    $tokenCount = count($tokens);

    for ($index = $throwIndex + 1; $index < $tokenCount; ++$index) {
        $token = $tokens[$index];
        $text = is_array($token) ? $token[1] : $token;
        $line = is_array($token) ? $token[2] : $endLine;
        $endLine = $line + substr_count($text, "\n");

        if (in_array($text, ['(', '[', '{'], true)) {
            ++$relativeDepth;
            continue;
        }
        if (in_array($text, [')', ']', '}'], true)) {
            if ($relativeDepth === 0) {
                break;
            }
            --$relativeDepth;
            continue;
        }
        if ($relativeDepth === 0 && ($text === ';' || $text === ',')) {
            break;
        }
    }

    return $endLine;
}
