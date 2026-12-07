<?php

namespace App\Updates;

/**
 * Suggesting a site's changes to an official repository it can't push to: a pull request from a copy (fork) on the
 * person's GitHub account. The GitHub module provides it (bound in the container), with GitCredentials for pushing.
 */
interface GitSuggestions
{
    /** Whether the signed-in person can suggest changes to Core (null) or $package from here (they can't release it). */
    public function canSuggest(?string $package): bool;

    /** The git URL of a copy of the official repository ($official, a git URL) that the person can push to. */
    public function fork(UpdateJob $job, string $official): string;

    /** Opens a pull request from $branch on the copy to the official repository's main branch; returns its address. */
    public function propose(UpdateJob $job, string $official, string $branch, string $title, string $body): string;
}
