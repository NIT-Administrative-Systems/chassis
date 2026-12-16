<?php

declare(strict_types=1);

namespace Northwestern\SysDev\Chassis\Tests\Feature\Console\Commands;

use Dotenv\Dotenv;
use Illuminate\Database\Connection;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Mockery;
use Mockery\MockInterface;
use Northwestern\SysDev\Chassis\Console\Commands\PrepareWorktreeCommand;
use Northwestern\SysDev\Chassis\Console\Concerns\LocatesMainCheckout;
use Northwestern\SysDev\Chassis\Tests\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;

#[CoversClass(PrepareWorktreeCommand::class)]
#[CoversTrait(LocatesMainCheckout::class)]
class PrepareWorktreeCommandTest extends TestCase
{
    private string $repository;

    private string $main;

    /**
     * The databases the server already has.
     *
     * @var list<string>
     */
    private array $databases = [];

    /**
     * The databases the command created.
     *
     * @var list<string>
     */
    private array $created = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->repository = sys_get_temp_dir() . '/chassis-worktree-' . bin2hex(random_bytes(4));
        $this->main = $this->repository . '/app';

        File::ensureDirectoryExists($this->main . '/.git');
        $this->fakeDatabaseServer();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->repository);

        parent::tearDown();
    }

    public function test_it_does_nothing_in_the_main_checkout(): void
    {
        $this->mainEnvironment();
        $this->app->setBasePath($this->main);
        $this->fakeHerd();

        $this->artisan('worktree:prepare')
            ->expectsOutputToContain('not a linked git worktree')
            ->assertSuccessful();

        $this->assertSame([], $this->created);
        Process::assertNothingRan();
    }

    public function test_it_gives_a_worktree_its_own_databases_and_herd_site(): void
    {
        $this->mainEnvironment(['APP_URL' => 'https://app.test']);
        File::put($this->worktree('feature-x') . '/herd.yml', "name: app\nphp: \"8.5\"\n");
        $this->fakeHerd();

        $this->artisan('worktree:prepare')
            ->expectsOutputToContain('Prepared this worktree.')
            ->assertSuccessful();

        $environment = $this->environment('feature-x');
        $this->assertSame('app_local_feature_x', $environment['DB_DATABASE']);
        $this->assertSame('app_test_feature_x', $environment['DB_PHPUNIT_DATABASE']);
        $this->assertSame('db.internal', $environment['DB_HOST']);
        $this->assertSame('https://app-feature-x.test', $environment['APP_URL']);
        $this->assertSame(['app_local_feature_x', 'app_test_feature_x'], $this->created);
        $this->assertSame('db.internal', config('database.connections.chassis_worktree.host'));

        Process::assertRan(fn (PendingProcess $process): bool => $this->command($process) === 'herd link --secure app-feature-x');
        Process::assertRan(fn (PendingProcess $process): bool => $this->command($process) === 'herd isolate --site=app-feature-x 8.5');
    }

    public function test_running_it_again_changes_nothing(): void
    {
        $this->mainEnvironment();
        $this->worktree('feature-x');
        $this->fakeHerd();

        $this->artisan('worktree:prepare')->assertSuccessful();
        $first = (string) file_get_contents($this->worktree('feature-x') . '/.env');

        $this->artisan('worktree:prepare')->assertSuccessful();

        $this->assertSame($first, file_get_contents($this->worktree('feature-x') . '/.env'));
        $this->assertSame(['app_local_feature_x', 'app_test_feature_x'], $this->created);
    }

    public function test_it_keeps_a_worktrees_own_env_and_adds_app_url(): void
    {
        $this->mainEnvironment();
        File::put($this->worktree('feature-x') . '/.env', "APP_NAME=Feature\nDB_CONNECTION=pgsql\nDB_DATABASE=app_local\n");
        $this->fakeHerd();

        $this->artisan('worktree:prepare')->assertSuccessful();

        $environment = $this->environment('feature-x');
        $this->assertSame('Feature', $environment['APP_NAME']);
        $this->assertSame('app_local_feature_x', $environment['DB_DATABASE']);
        $this->assertSame('https://app-feature-x.test', $environment['APP_URL']);
        $this->assertSame('127.0.0.1', config('database.connections.chassis_worktree.host'));
    }

    public function test_it_starts_from_env_example_when_the_main_checkout_has_no_env(): void
    {
        File::put($this->worktree('feature-x') . '/.env.example', "APP_NAME=Example\nDB_CONNECTION=pgsql\nDB_DATABASE=app_local\n");
        $this->fakeHerd(installed: false);

        $this->artisan('worktree:prepare')->assertSuccessful();

        $environment = $this->environment('feature-x');
        $this->assertSame('Example', $environment['APP_NAME']);
        $this->assertSame('app_local_feature_x', $environment['DB_DATABASE']);
        $this->assertArrayNotHasKey('DB_PHPUNIT_DATABASE', $environment);
    }

    public function test_it_leaves_databases_that_are_not_postgresql_alone(): void
    {
        File::put($this->main . '/.env', "APP_NAME=App\nDB_CONNECTION=sqlite\nDB_DATABASE=database/database.sqlite\n");
        $this->worktree('feature-x');
        $this->fakeHerd(installed: false);

        $this->artisan('worktree:prepare')
            ->expectsOutputToContain('Only PostgreSQL databases are prepared.')
            ->assertSuccessful();

        $this->assertSame('database/database.sqlite', $this->environment('feature-x')['DB_DATABASE']);
        $this->assertSame([], $this->created);
    }

    public function test_without_herd_it_says_how_to_serve_the_worktree(): void
    {
        $this->mainEnvironment(['APP_URL' => 'https://app.test']);
        $this->worktree('feature-x');
        $this->fakeHerd(installed: false);

        $this->artisan('worktree:prepare')
            ->expectsOutputToContain('php artisan serve')
            ->assertSuccessful();

        $this->assertSame('https://app.test', $this->environment('feature-x')['APP_URL']);
        Process::assertNotRan(fn (PendingProcess $process): bool => str_starts_with($this->command($process), 'herd link'));
    }

    public function test_herd_keeps_its_default_php_without_a_herd_yml(): void
    {
        $this->mainEnvironment();
        $this->worktree('feature-x');
        $this->fakeHerd();

        $this->artisan('worktree:prepare')->assertSuccessful();

        Process::assertRan(fn (PendingProcess $process): bool => $this->command($process) === 'herd link --secure app-feature-x');
        Process::assertNotRan(fn (PendingProcess $process): bool => str_starts_with($this->command($process), 'herd isolate'));
    }

    public function test_long_names_are_cut_short_and_stay_distinct(): void
    {
        $this->mainEnvironment();

        $this->worktree('starter-patch-release-dependency-updates-19cc3b');
        $this->fakeHerd(tld: 'adoes.northwestern.edu');
        $this->artisan('worktree:prepare')->assertSuccessful();
        $first = $this->environment('starter-patch-release-dependency-updates-19cc3b');

        $this->worktree('starter-patch-release-dependency-updates-ab12cd');
        $this->artisan('worktree:prepare')->assertSuccessful();
        $second = $this->environment('starter-patch-release-dependency-updates-ab12cd');

        $this->assertNotSame($first['DB_PHPUNIT_DATABASE'], $second['DB_PHPUNIT_DATABASE']);
        $this->assertLessThanOrEqual(55, strlen((string) $first['DB_PHPUNIT_DATABASE']));
        $this->assertNotSame($first['APP_URL'], $second['APP_URL']);
        $this->assertSame(64, strlen((string) parse_url((string) $first['APP_URL'], PHP_URL_HOST)));
    }

    public function test_a_worktree_whose_gitdir_is_relative_is_found(): void
    {
        $this->mainEnvironment();
        $this->worktree('feature-x', relativeGitDir: true);
        $this->fakeHerd(installed: false);

        $this->artisan('worktree:prepare')->assertSuccessful();

        $this->assertSame('app_local_feature_x', $this->environment('feature-x')['DB_DATABASE']);
    }

    public function test_a_submodule_is_not_a_worktree(): void
    {
        File::ensureDirectoryExists($this->main . '/.git/modules/lib');
        File::ensureDirectoryExists($this->main . '/lib');
        File::put($this->main . '/lib/.git', 'gitdir: ../.git/modules/lib');
        $this->app->setBasePath($this->main . '/lib');

        $this->artisan('worktree:prepare')
            ->expectsOutputToContain('not a linked git worktree')
            ->assertSuccessful();
    }

    public function test_a_worktree_whose_common_directory_is_gone_is_not_prepared(): void
    {
        $worktree = $this->worktree('feature-x');
        File::put($this->main . '/.git/worktrees/feature-x/commondir', "../../missing\n");

        $this->artisan('worktree:prepare')
            ->expectsOutputToContain('not a linked git worktree')
            ->assertSuccessful();

        $this->assertFileDoesNotExist($worktree . '/.env');
    }

    /**
     * Lays out a linked worktree as git does, and runs the application from it.
     */
    private function worktree(string $name, bool $relativeGitDir = false): string
    {
        $worktree = $this->main . '/.worktrees/' . $name;
        $gitDirectory = $this->main . '/.git/worktrees/' . $name;

        File::ensureDirectoryExists($gitDirectory);
        File::ensureDirectoryExists($worktree);
        File::put($gitDirectory . '/commondir', "../..\n");
        File::put($worktree . '/.git', 'gitdir: ' . ($relativeGitDir ? '../../.git/worktrees/' . $name : $gitDirectory) . "\n");

        $this->app->setBasePath($worktree);

        return $worktree;
    }

    /**
     * @param  array<string, string>  $values
     */
    private function mainEnvironment(array $values = []): void
    {
        $values = [
            'APP_NAME' => 'App',
            ...$values,
            'DB_CONNECTION' => 'pgsql',
            'DB_HOST' => 'db.internal',
            'DB_DATABASE' => 'app_local',
            'DB_PHPUNIT_DATABASE' => 'app_test',
        ];

        File::put($this->main . '/.env', implode(PHP_EOL, array_map(
            fn (string $key, string $value): string => "{$key}={$value}",
            array_keys($values),
            $values,
        )) . PHP_EOL);
    }

    /**
     * A PostgreSQL server that remembers the databases created on it.
     */
    private function fakeDatabaseServer(): void
    {
        $server = Mockery::mock(Connection::class, function (MockInterface $server): void {
            $server->shouldReceive('selectOne')
                ->with('select 1 from pg_database where datname = ?', Mockery::type('array'))
                ->andReturnUsing(fn (string $query, array $bindings): ?object => in_array($bindings[0], $this->databases, true) ? (object) [] : null);

            $server->shouldReceive('statement')
                ->andReturnUsing(function (string $query): bool {
                    preg_match('/^create database "(.+)"$/', $query, $matches);
                    $this->databases[] = $this->created[] = $matches[1];

                    return true;
                });
        });

        DB::shouldReceive('connection')->with('chassis_worktree')->andReturn($server);
        DB::shouldReceive('purge')->with('chassis_worktree');
    }

    private function fakeHerd(bool $installed = true, string $tld = 'test'): void
    {
        // Symfony quotes each argument of an array command.
        Process::preventStrayProcesses();
        Process::fake([
            "'herd' '--version'" => $installed ? Process::result('Laravel Herd 2.1.0') : Process::result(exitCode: 127),
            "'herd' 'tld'" => Process::result($tld . PHP_EOL),
            "'herd' *" => Process::result(),
        ]);
    }

    /**
     * @return array<string, string|null>
     */
    private function environment(string $worktree): array
    {
        return Dotenv::parse((string) file_get_contents($this->main . '/.worktrees/' . $worktree . '/.env'));
    }

    private function command(PendingProcess $process): string
    {
        return is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;
    }
}
