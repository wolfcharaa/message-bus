<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$inventories = [];

foreach (['ru', 'en'] as $locale) {
    $directory = $root . '/docs/' . $locale;
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory));
    $documents = [];
    $ids = [];
    $linksByPath = [];
    $headingsByPath = [];
    $pendingLinks = [];
    foreach ($iterator as $file) {
        if (!$file->isFile() || $file->getExtension() !== 'md') {
            continue;
        }
        $path = substr($file->getPathname(), strlen($directory) + 1);
        $contents = file_get_contents($file->getPathname());
        if (!is_string($contents)) {
            throw new RuntimeException('Cannot read ' . $file->getPathname());
        }
        if (!preg_match('/\A---\Rdoc_id: ([a-z0-9._-]+)\Rcontract_revision: ([0-9]+)\R---\R/', $contents, $match)) {
            throw new RuntimeException($path . ' has invalid frontmatter.');
        }
        if (isset($ids[$match[1]])) {
            throw new RuntimeException($locale . ' has duplicate doc_id ' . $match[1]);
        }
        $ids[$match[1]] = $path;
        $documents[$path] = ['id' => $match[1], 'revision' => (int) $match[2]];
        $linksByPath[$path] = [];
        $headingsByPath[$path] = headingAnchors($contents);

        preg_match_all('/\[[^]]*]\(([^)]+)\)/', $contents, $links);
        foreach ($links[1] as $link) {
            if (preg_match('~^(?:[a-z]+:|//)~i', $link) === 1) {
                continue;
            }
            [$targetLink, $anchor] = array_pad(explode('#', $link, 2), 2, null);
            if (!str_ends_with($targetLink, '.md')) {
                continue;
            }
            $target = realpath(dirname($file->getPathname()) . '/' . rawurldecode($targetLink));
            if ($target === false) {
                throw new RuntimeException($path . ' has broken local link ' . $link);
            }
            if (str_starts_with($target, $root . '/resources/')) {
                continue;
            }
            if (!str_starts_with($target, $directory . '/')) {
                throw new RuntimeException($path . ' has broken local link ' . $link);
            }
            $targetPath = substr($target, strlen($directory) + 1);
            $linksByPath[$path][] = $targetPath;
            $pendingLinks[] = [$path, $targetPath, $anchor, $link];
        }
    }
    ksort($documents);
    if (!isset($documents['README.md'])) {
        throw new RuntimeException($locale . ' documentation index README.md is missing.');
    }
    foreach ($pendingLinks as [$sourcePath, $targetPath, $anchor, $link]) {
        if (!isset($documents[$targetPath])) {
            throw new RuntimeException($sourcePath . ' links to untracked document ' . $link);
        }
        if ($anchor !== null && $anchor !== ''
            && !isset($headingsByPath[$targetPath][rawurldecode($anchor)])) {
            throw new RuntimeException($sourcePath . ' has broken local anchor ' . $link);
        }
    }
    $reachable = ['README.md' => true];
    $queue = ['README.md'];
    while ($queue !== []) {
        $sourcePath = array_shift($queue);
        foreach ($linksByPath[$sourcePath] ?? [] as $targetPath) {
            if (isset($reachable[$targetPath])) {
                continue;
            }
            $reachable[$targetPath] = true;
            $queue[] = $targetPath;
        }
    }
    $orphaned = array_values(array_diff(array_keys($documents), array_keys($reachable)));
    if ($orphaned !== []) {
        throw new RuntimeException(
            $locale . ' documentation is unreachable from docs/' . $locale . '/README.md: '
            . implode(', ', $orphaned),
        );
    }
    $inventories[$locale] = $documents;
}

if ($inventories['ru'] !== $inventories['en']) {
    throw new RuntimeException('RU/EN document inventories, IDs, or revisions differ.');
}

$diagnosticCatalog = json_decode(
    (string) file_get_contents($root . '/resources/compatibility/diagnostics.json'),
    true,
    32,
    JSON_THROW_ON_ERROR,
);
$cliCatalog = json_decode(
    (string) file_get_contents($root . '/resources/compatibility/cli.json'),
    true,
    32,
    JSON_THROW_ON_ERROR,
);
$diagnosticCodes = array_merge(
    $diagnosticCatalog['codes'] ?? [],
    $diagnosticCatalog['runtime_codes'] ?? [],
    $cliCatalog['error']['codes'] ?? [],
);
$translationCatalogs = [];
foreach (['en', 'ru'] as $locale) {
    $translationPath = $root . '/resources/translations/message_bus.' . $locale . '.php';
    $translations = require $translationPath;
    if (!is_array($translations) || array_is_list($translations)) {
        throw new RuntimeException($translationPath . ' must return a keyed message catalog.');
    }
    if (array_keys($translations) !== $diagnosticCodes) {
        throw new RuntimeException($locale . ' diagnostic translation IDs differ from compatibility catalogs.');
    }
    foreach ($translations as $code => $message) {
        if (!is_string($code) || !is_string($message) || trim($message) === '') {
            throw new RuntimeException($locale . ' diagnostic translation contains an invalid entry.');
        }
    }
    $translationCatalogs[$locale] = $translations;
}
if (array_keys($translationCatalogs['en']) !== array_keys($translationCatalogs['ru'])) {
    throw new RuntimeException('EN/RU diagnostic translation catalogs differ.');
}
foreach (['ru' => ['Где исправлять:', 'Проверка:'], 'en' => ['Change location:', 'Verify:']] as $locale => $markers) {
    $examplePath = $root . '/docs/' . $locale . '/guides/diagnostic-examples.md';
    $examples = file_get_contents($examplePath);
    if (!is_string($examples)) {
        throw new RuntimeException('Cannot read ' . $examplePath);
    }
    foreach ($diagnosticCodes as $code) {
        if (!is_string($code)) {
            throw new RuntimeException('Diagnostic compatibility catalog contains a non-string code.');
        }
        $pattern = '/^### `' . preg_quote($code, '/') . '`.*?$(.*?)(?=^### `MB|\z)/ms';
        $count = preg_match_all($pattern, $examples, $sections);
        if ($count !== 1) {
            throw new RuntimeException($locale . ' diagnostic examples must contain exactly one section for ' . $code . '.');
        }
        foreach ($markers as $marker) {
            if (!str_contains($sections[1][0], $marker)) {
                throw new RuntimeException($locale . ' diagnostic example ' . $code . ' is missing ' . $marker);
            }
        }
        if (!str_contains($sections[1][0], '```')) {
            throw new RuntimeException($locale . ' diagnostic example ' . $code . ' has no visible code/configuration example.');
        }
    }
}

foreach (['AGENTS.md', 'README.md', 'README.en.md', 'CHANGELOG.md'] as $document) {
    if (!is_file($root . '/' . $document)) {
        throw new RuntimeException($document . ' is missing.');
    }
}
$agentGuide = file_get_contents($root . '/AGENTS.md');
if (!\is_string($agentGuide)) {
    throw new RuntimeException('AGENTS.md cannot be read.');
}
foreach ([
    'resources/skills/integrate-message-bus/SKILL.md',
    'docs/en/README.md',
    'docs/ru/README.md',
    'docs/en/reference/public-api.md',
    'docs/en/reference/diagnostics.md',
    'docs/en/guides/localizing-diagnostics.md',
    'docs/en/operations/doctor.md',
    'docs/en/migration/v6-to-v7.md',
] as $agentRoute) {
    if (!is_file($root . '/' . $agentRoute) || !str_contains($agentGuide, '(' . $agentRoute . ')')) {
        throw new RuntimeException('AGENTS.md has a missing or broken navigation route: ' . $agentRoute);
    }
}
assertLocalMarkdownLinks($root, 'AGENTS.md', $agentGuide);
$entrypoints = [
    'README.md' => 'docs/ru/README.md',
    'README.en.md' => 'docs/en/README.md',
];
foreach ($entrypoints as $readme => $index) {
    $contents = file_get_contents($root . '/' . $readme);
    if (!\is_string($contents) || !str_contains($contents, '(' . $index . ')')) {
        throw new RuntimeException($readme . ' does not link its documentation index ' . $index . '.');
    }
}

fwrite(STDOUT, sprintf(
    "Documentation parity and links are valid (%d paired documents, %d translated diagnostics).\n",
    count($inventories['ru']),
    count($translationCatalogs['en']),
));

/** @return array<string, true> */
function headingAnchors(string $contents): array
{
    preg_match_all('/^#{1,6}\h+(.+?)\h*#*\h*$/mu', $contents, $matches);
    $anchors = [];
    $counts = [];
    foreach ($matches[1] as $heading) {
        $plain = preg_replace('/\[([^]]+)]\([^)]+\)|[`*_~]/u', '$1', $heading) ?? $heading;
        $lower = function_exists('mb_strtolower') ? mb_strtolower($plain, 'UTF-8') : strtolower($plain);
        $slug = preg_replace('/[^\p{L}\p{N}\s_-]/u', '', $lower) ?? '';
        $slug = trim((string) preg_replace('/\s+/u', '-', $slug), '-');
        $count = $counts[$slug] ?? 0;
        $counts[$slug] = $count + 1;
        $anchors[$count === 0 ? $slug : $slug . '-' . $count] = true;
    }

    return $anchors;
}

function assertLocalMarkdownLinks(string $root, string $document, string $contents): void
{
    preg_match_all('/\[[^]]*]\(([^)]+)\)/', $contents, $matches);
    foreach ($matches[1] as $link) {
        if (preg_match('~^(?:[a-z]+:|//|#)~i', $link) === 1) {
            continue;
        }
        [$targetLink] = explode('#', $link, 2);
        $target = realpath(dirname($root . '/' . $document) . '/' . rawurldecode($targetLink));
        if ($target === false || !is_file($target)
            || !str_starts_with($target, rtrim($root, '/') . '/')) {
            throw new RuntimeException($document . ' has a broken local link: ' . $link);
        }
    }
}
