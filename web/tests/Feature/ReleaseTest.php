<?php

namespace Tests\Feature;

use App\Updates\DistrictBranch;
use App\Updates\Release;
use App\Updates\UpdateJob;
use App\Updates\Updater;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Tests\TestCase;

/** Real git repositories: an "official" one (bare, like GitHub) and a site's clone with its own changes. */
class ReleaseTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    private string $official;

    private string $site;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/release-'.uniqid();
        $this->official = "{$this->dir}/official.git";
        $this->site = "{$this->dir}/site";
        config(['tornado.release.core_remote' => $this->official, 'tornado.release.lock' => false]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function git(string $repo, string ...$args): string
    {
        return Process::run(array_merge(['git', '-C', $repo, '-c', 'user.name=T', '-c', 'user.email=t@t', '-c', 'safe.directory=*'], $args))->throw()->output();
    }

    /** An official repository at v1.0.0 with $files, and a site cloned from it on its district branch. */
    private function start(array $files): void
    {
        $seed = "{$this->dir}/seed";
        File::ensureDirectoryExists($seed);
        $this->git($seed, 'init', '-q', '-b', 'main');
        $this->files($seed, $files);
        $this->git($seed, 'add', '-A');
        $this->git($seed, 'commit', '-q', '-m', 'v1.0.0');
        $this->git($seed, 'tag', 'v1.0.0');
        Process::run(['git', 'clone', '-q', '--bare', $seed, $this->official])->throw();
        Process::run(['git', 'clone', '-q', $this->official, $this->site])->throw();
        $this->git($this->site, 'checkout', '-q', '-b', 'district');
    }

    private function files(string $repo, array $files): void
    {
        foreach ($files as $path => $content) {
            File::ensureDirectoryExists(dirname("{$repo}/{$path}"));
            file_put_contents("{$repo}/{$path}", $content);
        }
    }

    private function core(): array
    {
        return [
            'web/app/Greeting.php' => "<?php\n\nreturn 'Hello';\n",
            'web/config/tornado.php' => "<?php\n\nreturn ['version' => '1.0.0'];\n",
            'docker/modules.yml' => "# none\n",
        ];
    }

    public function test_cores_changes_are_released_and_the_site_keeps_only_what_wasnt(): void
    {
        $this->start($this->core());
        $this->files($this->site, ['web/app/Greeting.php' => "<?php\n\nreturn 'Hi';\n", 'web/local/local.css' => "body{}\n", '.diag.txt' => "notes\n"]);
        (new DistrictBranch($this->site))->record('Changes made on this server');
        $this->files($this->site, ['docker/modules.yml' => "# rewritten by this server\n"]);

        $job = UpdateJob::release(null, 'minor', 'Greetings say hi');
        $release = new Release($this->site, $job);
        $this->assertSame('v1.1.0', $release->publish());

        // The official repository has the code and the new version, nothing of the server's own.
        $this->assertStringContainsString("'Hi'", $this->git($this->official, 'show', 'v1.1.0:web/app/Greeting.php'));
        $this->assertStringContainsString("'1.1.0'", $this->git($this->official, 'show', 'v1.1.0:web/config/tornado.php'));
        $this->assertSame('Core 1.1.0: Greetings say hi', trim($this->git($this->official, 'log', '-1', '--format=%s', 'main')));
        $files = $this->git($this->official, 'ls-tree', '-r', '--name-only', 'v1.1.0');
        $this->assertStringNotContainsString('.diag.txt', $files);
        $this->assertStringNotContainsString('web/local', $files);

        // The site is on v1.1.0, with what wasn't released as its only change, and the server's file untouched.
        $district = new DistrictBranch($this->site);
        $district->released('v1.1.0', $release->leftover());
        $this->assertSame('v1.1.0', $district->officialBase());
        $this->assertSame(['Changes kept on this server (not released)'], array_column($district->commits(), 'message'));
        $this->assertFileExists("{$this->site}/.diag.txt");
        $this->assertFileExists("{$this->site}/web/local/local.css");
        $this->assertSame("# rewritten by this server\n", file_get_contents("{$this->site}/docker/modules.yml"));
        $this->assertSame('district', trim($this->git($this->site, 'rev-parse', '--abbrev-ref', 'HEAD')));
    }

    public function test_a_patch_release_goes_on_top_of_newer_official_changes(): void
    {
        $this->start($this->core() + ['web/app/Other.php' => "<?php\n\nreturn 1;\n"]);
        // Someone released v1.0.1 elsewhere meanwhile.
        $other = "{$this->dir}/other";
        Process::run(['git', 'clone', '-q', $this->official, $other])->throw();
        $this->files($other, ['web/app/Other.php' => "<?php\n\nreturn 2;\n"]);
        $this->git($other, 'commit', '-qam', 'Core 1.0.1');
        $this->git($other, 'tag', 'v1.0.1');
        $this->git($other, 'push', '-q', 'origin', 'main', 'v1.0.1');

        $this->files($this->site, ['web/app/Greeting.php' => "<?php\n\nreturn 'Hi';\n"]);
        $tag = (new Release($this->site, UpdateJob::release(null, 'patch', 'Greeting')))->publish();

        $this->assertSame('v1.0.2', $tag);
        $this->assertStringContainsString('return 2;', $this->git($this->official, 'show', 'v1.0.2:web/app/Other.php'));
    }

    public function test_a_clash_with_the_official_version_releases_nothing(): void
    {
        $this->start($this->core());
        $other = "{$this->dir}/other";
        Process::run(['git', 'clone', '-q', $this->official, $other])->throw();
        $this->files($other, ['web/app/Greeting.php' => "<?php\n\nreturn 'Howdy';\n"]);
        $this->git($other, 'commit', '-qam', 'Core 1.0.1');
        $this->git($other, 'push', '-q', 'origin', 'main');

        $this->files($this->site, ['web/app/Greeting.php' => "<?php\n\nreturn 'Hi';\n"]);
        try {
            (new Release($this->site, UpdateJob::release(null, 'patch', 'Greeting')))->publish();
            $this->fail('It released.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('clash', $e->getMessage());
        }
        $this->assertSame('', trim($this->git($this->official, 'tag', '-l', 'v1.0.1')));
    }

    public function test_secrets_are_never_released(): void
    {
        $this->start($this->core());
        $this->files($this->site, ['web/app/Greeting.php' => "<?php\n\nreturn 'ghp_".str_repeat('a', 36)."';\n"]);

        try {
            (new Release($this->site, UpdateJob::release(null, 'patch', 'Greeting')))->publish();
            $this->fail('It released.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('web/app/Greeting.php', $e->getMessage());
        }
        $this->assertSame("v1.0.0\n", $this->git($this->official, 'tag', '-l'));

        $this->git($this->site, 'reset', '-q', '--hard', 'v1.0.0');
        $this->files($this->site, ['web/.env.production' => "APP_KEY=x\n"]);
        $this->expectExceptionMessage('web/.env.production');
        (new Release($this->site, UpdateJob::release(null, 'patch', 'Settings')))->publish();
    }

    public function test_a_modules_minor_release_moves_its_branch_alias(): void
    {
        $this->start([
            'composer.json' => json_encode(['name' => 'tornado-engine/notes', 'extra' => ['tornado' => ['name' => 'Notes'], 'branch-alias' => ['dev-main' => '1.0.x-dev']]], JSON_PRETTY_PRINT)."\n",
            'src/Notes.php' => "<?php\n",
        ]);
        $this->files($this->site, ['src/Notes.php' => "<?php\n// more\n"]);

        $release = new Release($this->site, UpdateJob::release('tornado-engine/notes', 'minor', 'More notes'));
        $this->assertSame('v1.1.0', $release->publish());
        $this->assertStringContainsString('"dev-main": "1.1.x-dev"', $this->git($this->official, 'show', 'v1.1.0:composer.json'));
        $this->assertSame('Notes 1.1.0: More notes', trim($this->git($this->official, 'log', '-1', '--format=%s', 'main')));
        $this->assertSame('', $release->leftover());
    }

    public function test_nothing_to_release_says_so(): void
    {
        $this->start($this->core());
        $this->expectExceptionMessage('nothing to release');
        (new Release($this->site, UpdateJob::release(null, 'patch', 'Nothing')))->publish();
    }

    public function test_the_updater_releases_a_customized_module_and_moves_the_site_onto_it(): void
    {
        $modules = "{$this->dir}/modules";
        $this->site = "{$modules}/notes";
        $this->start([
            'composer.json' => json_encode(['name' => 'tornado-engine/notes'], JSON_PRETTY_PRINT)."\n",
            'src/Notes.php' => "<?php\n",
        ]);
        $this->files($this->site, ['src/Notes.php' => "<?php\n// more\n"]);
        $local = "{$this->dir}/composer.local.json";
        config(['tornado.updater.modules_path' => $modules, 'tornado.updater.composer_local' => $local, 'tornado.updater.assets_timeout' => 0]);
        // Composer and artisan are pretend; git is real.
        Process::fake(["'composer' *" => Process::result(), "'php' *" => Process::result()]);

        $job = UpdateJob::release('tornado-engine/notes', 'patch', 'More notes');
        app(Updater::class)->run($job);

        $this->assertSame('done', $job->refresh()->status, (string) $job->log);
        $this->assertSame('1.0.1', $job->version);
        $this->assertSame('Release tornado-engine/notes 1.0.1', $job->label());
        $this->assertStringContainsString('// more', $this->git($this->official, 'show', 'v1.0.1:src/Notes.php'));
        // The working copy is the release now, still customizable, with nothing left to release.
        $this->assertSame([], (new DistrictBranch($this->site))->commits());
        $this->assertSame('v1.0.1', (new DistrictBranch($this->site))->officialBase());
        $this->assertSame([], DistrictBranch::rememberedModules()['tornado-engine/notes']['commits']);
        Process::assertRan(fn ($process) => $process->command === ['composer', 'require', 'tornado-engine/notes:1.0.1', '--update-with-dependencies', '--no-interaction', '--no-progress', '--ignore-platform-req=ext-*']);
    }
}
