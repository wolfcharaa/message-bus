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
            if ($target === false || !str_starts_with($target, $directory . '/')) {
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

foreach (['README.md', 'README.en.md', 'CHANGELOG.md'] as $document) {
    if (!is_file($root . '/' . $document)) {
        throw new RuntimeException($document . ' is missing.');
    }
}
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

fwrite(STDOUT, sprintf("Documentation parity and links are valid (%d paired documents).\n", count($inventories['ru'])));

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
