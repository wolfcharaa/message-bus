<?php

declare(strict_types=1);

use Wolfcharaa\MessageBus\Internal\LibraryVersion;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

$changelog = file_get_contents($root . '/CHANGELOG.md');
if (!\is_string($changelog)) {
    throw new RuntimeException('CHANGELOG.md is not readable.');
}
if (preg_match('/^## (\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?) —/m', $changelog, $match) !== 1) {
    throw new RuntimeException('CHANGELOG.md has no released semantic version heading.');
}
if ($match[1] !== LibraryVersion::CURRENT) {
    throw new RuntimeException(\sprintf(
        'LibraryVersion::CURRENT is %s, but the first released CHANGELOG heading is %s.',
        LibraryVersion::CURRENT,
        $match[1],
    ));
}

$refType = getenv('GITHUB_REF_TYPE');
$refName = getenv('GITHUB_REF_NAME');
if ($refType === 'tag' && \is_string($refName) && $refName !== '') {
    $expectedTag = 'v' . LibraryVersion::CURRENT;
    if ($refName !== $expectedTag) {
        throw new RuntimeException(\sprintf(
            'Release tag is %s, but LibraryVersion::CURRENT requires %s.',
            $refName,
            $expectedTag,
        ));
    }
}

fwrite(STDOUT, 'Library version is consistent: ' . LibraryVersion::CURRENT . ".\n");
