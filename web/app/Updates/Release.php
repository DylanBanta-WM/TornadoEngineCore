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
        if (trim((string) $this->job->message) === '') {
            throw new RuntimeException(__('Say in one line what changed: it\'s the release\'s commit message.'));
        }

        $district = new DistrictBranch($this->repo);
        $district->record(__('Changes made on this server before releasing'));
        $base = $district->officialBase() ?? throw new RuntimeException(__('Couldn\'t tell which official version this is on.'));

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

        $remote = $this->remote();
        $auth = $this->credentials?->header($this->job, $remote);
        $withAuth = $auth ? ['-c', "http.extraHeader={$auth}"] : [];
        $this->log(__('Getting the newest official version.'));
        $this->git([...$withAuth, 'fetch', '-q', $remote, '+refs/heads/main:refs/remotes/release/main', '+refs/tags/*:refs/tags/*']);

        $tree = sys_get_temp_dir().'/tornado-release-'.uniqid();
        $this->git(['worktree', 'add', '-q', '--detach', $tree, 'refs/remotes/release/main']);
        try {
            file_put_contents("{$tree}.patch", $patch);
            if (! $this->run(['-C', $tree, 'apply', '--3way', '--index', "{$tree}.patch"])->successful()) {
                throw new RuntimeException(__('The official version has newer changes that clash with this site\'s, so nothing was released. Bring them together first (update, then redo what was set aside), and release again.'));
            }

            $version = $this->nextVersion();
            $this->setVersion($tree, $version);
            if ($this->core() && config('tornado.release.lock', true)) {
                $this->lock($tree);
            }

            $name = $this->credentials?->name($this->job) ?: 'Tornado Engine';
            $email = $name === 'Tornado Engine' ? 'tornado-engine@localhost' : "{$name}@users.noreply.github.com";
            $this->git(['-C', $tree, 'add', '-A']);
            $this->git(['-C', $tree, '-c', "user.name={$name}", '-c', "user.email={$email}", 'commit', '-q', '-m', "{$this->name()} {$version}: ".trim((string) $this->job->message)]);
            $this->git(['-C', $tree, 'tag', "v{$version}"]);
            $this->log(__('Publishing :name :version.', ['name' => $this->name(), 'version' => $version]));
            $this->git([...$withAuth, '-C', $tree, 'push', '-q', $remote, 'HEAD:refs/heads/main', "refs/tags/v{$version}"]);
        } finally {
            $this->run(['worktree', 'remove', '--force', $tree]);
            File::delete("{$tree}.patch");
            File::deleteDirectory($tree);
        }

        return "v{$version}";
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
