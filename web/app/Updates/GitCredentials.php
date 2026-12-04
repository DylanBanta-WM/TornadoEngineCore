<?php

namespace App\Updates;

/**
 * How a release reaches the official repository. The GitHub module provides it (bound in the container), so
 * tokens stay there; without it a release can only push to repositories that need no sign-in.
 */
interface GitCredentials
{
    /** An HTTP header for git (for example "Authorization: Basic …") for the person who asked for the release, or null. */
    public function header(UpdateJob $job, string $url): ?string;

    /** Whether the signed-in person can release Core (null) or $package from here. */
    public function canRelease(?string $package): bool;

    /** The name the release commit is made as (the person's GitHub login), or null for the website's. */
    public function name(UpdateJob $job): ?string;
}
