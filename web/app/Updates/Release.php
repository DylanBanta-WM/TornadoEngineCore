<?php

namespace App\Updates;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Releases a site's own changes to Core (no package) or to a module it customized: the changes since the official
 * version it's on go onto the official repository's main branch as one commit, with the next version (patch or
 * minor), tagged and pushed. Core's lock moves to the newest module releases. Only code goes: for Core, the
 * server's own files, overrides and anything outside Core's folders stay on the server. Afterwards
 * DistrictBranch::released() moves the site onto the new version.
 */
class Release
{
    /** Core's folders and files a release takes. */
    public const CORE_PATHS = ['web', 'docker', 'harness', 'host', 'docker-compose.yml', 'README.md', 'StyleGuide.MD', 'LICENSE'];

    /** Inside those, what stays on the server: files Core writes itself, and the district's overrides. */
    public const CORE_KEPT = ['docker/modules.yml', 'docker/php-extensions.txt', 'web/local'];

    /** Files that are never released, whatever they hold. */
    private const SECRET_FILES = '/(^|\/)(\.env(\..*)?|auth\.json|credentials(\.json)?|id_(rsa|ed25519|ecdsa)|.*\.(pem|key|p12|pfx))$/i';

    /** Lines that look like a secret. */
    private const SECRET_LINES = '/-----BEGIN [A-Z ]*PRIVATE KEY-----|\bghp_[A-Za-z0-9]{30,}|\bgithub_pat_[A-Za-z0-9_]{30,}|\bsk-ant-[A-Za-z0-9_-]{20,}|\bAKIA[0-9A-Z]{16}\b|\bxox[abprs]-[A-Za-z0-9-]{10,}/';

    /** What's left on the server after the release (a patch), worked out before it. */
    private string $leftover = '';

    /** The official version the site's changes are on top of. */
    private string $base = '';

    private ?string $head = null;

    public function __construct(private string $repo, private UpdateJob $job, private ?GitCredentials $credentials = null) {}

    private function core(): bool
    {
        return ! $this->job->package;
    }

    /** @return string the new version's tag, for example v1.2.0 */
    public function publish(): string
    {
        $level = (string) $this->job->version;
        if (! in_array($level, ['patch', 'minor'], true)) {
            throw new RuntimeException(__('A release is either patch (fixes, wording) or minor (new features, or changes that need a step on other sites).'));
        }
        $patch = $this->changes(__('Changes made on this server before releasing'));

        $remote = $this->remote();
        $withAuth = $this->auth($remote);
        $this->fetchOfficial($remote, $withAuth);

        $version = null;
        $this->onOfficialMain($patch, function (string $tree) use (&$version, $remote, $withAuth) {
            $version = $this->nextVersion();
            $this->setVersion($tree, $version);
            if ($this->core() && config('tornado.release.lock', true)) {
                $this->lock($tree);
            }
            $this->commit($tree, "{$this->name()} {$version}: ".trim((string) $this->job->message));
            $this->git(['-C', $tree, 'tag', "v{$version}"]);
            $this->log(__('Publishing :name :version.', ['name' => $this->name(), 'version' => $version]));
            $this->git([...$withAuth, '-C', $tree, 'push', '-q', $remote, 'HEAD:refs/heads/main', "refs/tags/v{$version}"]);
        });

        return "v{$version}";
    }

    /**
     * Suggests this site's changes to an official repository it can't push to: one commit on top of the official
     * main branch, pushed to a branch on the person's copy (fork), and a pull request. The site stays as it is; once
     * the suggestion is released, the next update brings the site onto it (DistrictBranch::update()).
     *
     * @return string the pull request's address
     */
    public function suggest(GitSuggestions $suggestions): string
    {
        $patch = $this->changes(__('Changes made on this server before suggesting them'));
        $this->head = trim($this->git(['rev-parse', 'HEAD']));

        $official = $this->remote();
        $this->fetchOfficial($official, $this->auth($official));
        $this->log(__('Getting a copy of :name on GitHub to suggest from.', ['name' => $this->name()]));
        $fork = $suggestions->fork($this->job, $official);
        $branch = 'tornado-engine/suggest-'.now()->format('Ymd-His');

        $this->onOfficialMain($patch, function (string $tree) use ($fork, $branch) {
            $this->commit($tree, trim((string) $this->job->message));
            $this->log(__('Pushing the changes to :branch.', ['branch' => $branch]));
            $this->git([...$this->auth($fork), '-C', $tree, 'push', '-q', '--force', $fork, "HEAD:refs/heads/{$branch}"]);
        });

        $body = __('Suggested from a Tornado Engine site, where these changes are on top of :base.', ['base' => $this->base]);

        return $suggestions->propose($this->job, $official, $branch, trim((string) $this->job->message), $body);
    }

    /** The commit the site was on when it suggested its changes (after recording what wasn't committed yet). */
    public function head(): ?string
    {
        return $this->head;
    }

    /**
     * What this site changed since its official version, as a patch, checked for secrets. Also works out what
     * stays on the server (leftover()).
     */
    private function changes(string $recordMessage): string
    {
        if (trim((string) $this->job->message) === '') {
            throw new RuntimeException(__('Say in one line what changed: it\'s the release\'s commit message.'));
        }

        $district = new DistrictBranch($this->repo);
        $district->record($recordMessage);
        $this->base = $district->officialBase() ?? throw new RuntimeException(__('Couldn\'t tell which official version this is on.'));
        $base = $this->base;

        $patch = $this->git(['diff', '--binary', $base, 'HEAD', '--', ...$this->released()]);
        // Core leaves behind anything outside its folders, and the overrides inside them (git can't say both in one go).
        $this->leftover = $this->core()
            ? $this->git(['diff', '--binary', $base, 'HEAD', '--', '.', ...array_map(fn ($p) => ":!{$p}", self::CORE_PATHS)])
                .$this->git(['diff', '--binary', $base, 'HEAD', '--', 'web/local'])
            : '';
        if (trim($patch) === '') {
            throw new RuntimeException(__('There\'s nothing to release: this site has no changes to it since :base.', ['base' => $base]));
        }
        $this->checkSecrets($patch);

        return $patch;
    }

    /** @return list<string> git options that sign in to $url, if the credentials have a way to */
    private function auth(string $url): array
    {
        $header = $this->credentials?->header($this->job, $url);

        return $header ? ['-c', "http.extraHeader={$header}"] : [];
    }

    private function fetchOfficial(string $remote, array $withAuth): void
    {
        $this->log(__('Getting the newest official version.'));
        $this->git([...$withAuth, 'fetch', '-q', $remote, '+refs/heads/main:refs/remotes/release/main', '+refs/tags/*:refs/tags/*']);
    }

    /** Puts $patch on the official main branch in a scratch worktree, and runs $then there. */
    private function onOfficialMain(string $patch, callable $then): void
    {
        $tree = sys_get_temp_dir().'/tornado-release-'.uniqid();
        $this->git(['worktree', 'add', '-q', '--detach', $tree, 'refs/remotes/release/main']);
        try {
            file_put_contents("{$tree}.patch", $patch);
            if (! $this->run(['-C', $tree, 'apply', '--3way', '--index', "{$tree}.patch"])->successful()) {
                throw new RuntimeException(__('The official version has newer changes that clash with this site\'s, so nothing was released. Bring them together first (update, then redo what was set aside), and release again.'));
            }
            $then($tree);
        } finally {
            $this->run(['worktree', 'remove', '--force', $tree]);
            File::delete("{$tree}.patch");
            File::deleteDirectory($tree);
        }
    }

    private function commit(string $tree, string $message): void
    {
        $name = $this->credentials?->name($this->job) ?: 'Tornado Engine';
        $email = $name === 'Tornado Engine' ? 'tornado-engine@localhost' : "{$name}@users.noreply.github.com";
        $this->git(['-C', $tree, 'add', '-A']);
        $this->git(['-C', $tree, '-c', "user.name={$name}", '-c', "user.email={$email}", 'commit', '-q', '-m', $message]);
    }

    /** What stays on the server (a patch to put back on top of the new version). */
    public function leftover(): string
    {
        return $this->leftover;
    }

    /** @return list<string> pathspecs for what's released */
    private function released(): array
    {
        return $this->core() ? self::corePathspecs() : ['.'];
    }

    /** @return list<string> pathspecs for the part of Core a release takes */
    public static function corePathspecs(): array
    {
        return [...self::CORE_PATHS, ...array_map(fn ($p) => ":!{$p}", self::CORE_KEPT)];
    }

    private function remote(): string
    {
        if ($this->core()) {
            return (string) (config('tornado.release.core_remote') ?: 'https://github.com/'.config('tornado.core_repository').'.git');
        }

        return trim($this->git(['remote', 'get-url', 'origin']));
    }

    private function name(): string
    {
        if ($this->core()) {
            return 'Core';
        }
        $composer = json_decode((string) @file_get_contents("{$this->repo}/composer.json"), true);

        return (string) ($composer['extra']['tornado']['name'] ?? $this->job->package);
    }

    private function nextVersion(): string
    {
        $versions = array_values(array_filter(array_map(fn ($tag) => ltrim(trim($tag), 'v'), explode("\n", $this->git(['tag', '-l', 'v*']))),
            fn ($v) => preg_match('/^\d+\.\d+\.\d+$/', $v)));
        usort($versions, 'version_compare');
        [$major, $minor, $patch] = array_map('intval', explode('.', end($versions) ?: '0.0.0'));

        return $this->job->version === 'minor' ? "{$major}.".($minor + 1).'.0' : "{$major}.{$minor}.".($patch + 1);
    }

    /** Core's version number; a module's branch alias on a minor release. */
    private function setVersion(string $tree, string $version): void
    {
        if ($this->core()) {
            $file = "{$tree}/web/config/tornado.php";
            file_put_contents($file, preg_replace("/'version' => '[^']*'/", "'version' => '{$version}'", (string) file_get_contents($file), 1));

            return;
        }
        $file = "{$tree}/composer.json";
        if (is_file($file) && str_ends_with($version, '.0')) {
            [$major, $minor] = explode('.', $version);
            file_put_contents($file, preg_replace('/("dev-main"\s*:\s*")[^"]*(")/', "\${1}{$major}.{$minor}.x-dev\${2}", (string) file_get_contents($file), 1));
        }
    }

    /** Core's lock: the newest release of every official module, so a new install gets them. */
    private function lock(string $tree): void
    {
        $this->log(__('Moving Core\'s lock to the newest module releases.'));
        $result = Process::path("{$tree}/web")->env(['COMPOSER' => 'composer.json'])->timeout(600)
            ->run(['composer', 'update', 'tornado-engine/*', '--no-install', '--no-scripts', '--no-interaction', '--no-progress', '--ignore-platform-reqs']);
        $this->job->addToLog($result->output().$result->errorOutput());
        if (! $result->successful()) {
            throw new RuntimeException(__('Couldn\'t update Core\'s lock, so nothing was released.'));
        }
    }

    private function checkSecrets(string $patch): void
    {
        $file = null;
        foreach (explode("\n", $patch) as $line) {
            if (preg_match('#^diff --git a/(.+?) b/#', $line, $m)) {
                $file = $m[1];
                if (preg_match(self::SECRET_FILES, $file)) {
                    throw new RuntimeException(__(':file looks like it holds secrets, so nothing was released. Take it out of the changes first.', ['file' => $file]));
                }
            } elseif (str_starts_with($line, '+') && ! str_starts_with($line, '+++') && preg_match(self::SECRET_LINES, $line)) {
                throw new RuntimeException(__('A change to :file looks like a password or key, so nothing was released. Take it out first.', ['file' => $file]));
            }
        }
    }

    private function log(string $text): void
    {
        $this->job->addToLog("\n{$text}\n");
    }

    private function git(array $args): string
    {
        $result = $this->run($args);
        if (! $result->successful()) {
            // Never show a token: only git's own message, with any header taken out.
            throw new RuntimeException(preg_replace('/Authorization: \S+ \S+/', 'Authorization: …', trim($result->errorOutput() ?: $result->output())));
        }

        return $result->output();
    }

    private function run(array $args): ProcessResult
    {
        // A later -C (the release's worktree, an absolute path) takes over from the repository's.
        return Process::timeout(600)->env(['GIT_TERMINAL_PROMPT' => '0'])
            ->run(['git', '-C', $this->repo, '-c', 'safe.directory=*', '-c', 'user.name=Tornado Engine', '-c', 'user.email=tornado-engine@localhost', ...$args]);
    }
}
