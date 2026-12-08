<?php

namespace ClarionApp\ProjectPortfolio\Scan;

/**
 * DM: the language table. A file's language is its extension (the part
 * after the last dot of the basename, lower-cased) or one of the two
 * recognised file names (Dockerfile, Makefile).
 */
final class Languages
{
    private const BY_EXTENSION = [
        'php'    => 'PHP',
        'js'     => 'JavaScript',
        'mjs'    => 'JavaScript',
        'cjs'    => 'JavaScript',
        'jsx'    => 'JavaScript',
        'ts'     => 'TypeScript',
        'tsx'    => 'TypeScript',
        'py'     => 'Python',
        'rb'     => 'Ruby',
        'go'     => 'Go',
        'rs'     => 'Rust',
        'java'   => 'Java',
        'kt'     => 'Kotlin',
        'kts'    => 'Kotlin',
        'swift'  => 'Swift',
        'c'      => 'C',
        'h'      => 'C',
        'cc'     => 'C++',
        'cpp'    => 'C++',
        'cxx'    => 'C++',
        'hpp'    => 'C++',
        'hh'     => 'C++',
        'cs'     => 'C#',
        'fs'     => 'F#',
        'scala'  => 'Scala',
        'clj'    => 'Clojure',
        'cljs'   => 'Clojure',
        'ex'     => 'Elixir',
        'exs'    => 'Elixir',
        'erl'    => 'Erlang',
        'hs'     => 'Haskell',
        'lua'    => 'Lua',
        'pl'     => 'Perl',
        'pm'     => 'Perl',
        'r'      => 'R',
        'dart'   => 'Dart',
        'sh'     => 'Shell',
        'bash'   => 'Shell',
        'zsh'    => 'Shell',
        'ps1'    => 'PowerShell',
        'sql'    => 'SQL',
        'html'   => 'HTML',
        'htm'    => 'HTML',
        'css'    => 'CSS',
        'scss'   => 'CSS',
        'sass'   => 'CSS',
        'less'   => 'CSS',
        'vue'    => 'Vue',
        'svelte' => 'Svelte',
        'md'     => 'Markdown',
        'tex'    => 'TeX',
        'zig'    => 'Zig',
        'nix'    => 'Nix',
        'tf'     => 'Terraform',
        'yml'    => 'YAML',
        'yaml'   => 'YAML',
    ];

    private const BY_NAME = [
        'Dockerfile' => 'Dockerfile',
        'Makefile'   => 'Makefile',
    ];

    /** The language for a file's extension, or null. */
    public static function ofExtension(string $basename): ?string
    {
        $dot = strrpos($basename, '.');
        if ($dot === false || $dot === strlen($basename) - 1) {
            return null;
        }

        return self::BY_EXTENSION[substr($basename, $dot + 1)] ?? null;
    }

    /** The language for one of the recognised file names, or null. */
    public static function ofName(string $basename): ?string
    {
        return self::BY_NAME[$basename] ?? null;
    }
}
