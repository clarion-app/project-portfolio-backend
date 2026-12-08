<?php

namespace ClarionApp\ProjectPortfolio\Git;

/**
 * The result of a streamed `ls-files`: the listed paths (sorted by git) cut
 * at the file cap, and whether git offered more than the cap
 * (`file_count_capped`).
 */
final class FileList
{
    /**
     * @param list<string> $paths the listed paths, sorted, capped at the file cap
     */
    public function __construct(
        public array $paths,
        public bool $capped,
    ) {
    }
}
