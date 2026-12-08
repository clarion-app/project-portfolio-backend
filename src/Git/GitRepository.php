<?php

namespace ClarionApp\ProjectPortfolio\Git;

/**
 * The verified result of the detection `rev-parse` (SCAN step 5): the real
 * project path and the verified git and common directories, each confirmed to
 * lie inside an allowed root (else `git_outside_allowed`). Every later call
 * carries `--git-dir=<gitDir> --work-tree=<path>`.
 */
final class GitRepository
{
    public function __construct(
        public string $path,
        public string $gitDir,
        public string $commonDir,
    ) {
    }
}
