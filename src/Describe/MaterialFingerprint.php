<?php

namespace ClarionApp\ProjectPortfolio\Describe;

/**
 * The fingerprint of a project's README and manifests as read: SHA-256 of
 * a domain tag followed by each part's name, byte length and bytes (the
 * README first, then the manifests in the order given), NUL-separated.
 *
 * It covers no path, node, listing or commit, so the same README and
 * manifests give the same value on any node. It always returns a hash:
 * deciding that a project with an empty listing has no fingerprint is the
 * caller's job. Pure.
 */
final class MaterialFingerprint
{
    private const DOMAIN = 'project-portfolio/material/v1';

    /**
     * @param array{name: string, text: string}|null $readme the raw bytes read
     * @param list<array{name: string, text: string}> $manifests the raw bytes read
     */
    public static function of(?array $readme, array $manifests): string
    {
        $fields = [self::DOMAIN];
        foreach (array_merge($readme === null ? [] : [$readme], $manifests) as $part) {
            $fields[] = $part['name'];
            $fields[] = (string) strlen($part['text']);
            $fields[] = $part['text'];
        }

        return hash('sha256', implode("\0", $fields));
    }
}
