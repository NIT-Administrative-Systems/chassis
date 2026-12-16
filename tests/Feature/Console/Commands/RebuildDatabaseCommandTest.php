<?php

declare(strict_types=1);

namespace Northwestern\SysDev\Chassis\Tests\Feature\Console\Commands;

use Illuminate\Console\OutputStyle;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Northwestern\SysDev\Chassis\Console\Commands\RebuildDatabaseCommand;
use Northwestern\SysDev\Chassis\Tests\TestCase;
use ReflectionMethod;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

class RebuildDatabaseCommandTest extends TestCase
{
    private string $repository;

    protected function setUp(): void
    {
        parent::setUp();

        $this->repository = sys_get_temp_dir() . '/chassis-rebuild-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->repository);

        parent::tearDown();
    }

    public function test_refuses_to_run_in_production(): void
    {
        App::shouldReceive('isProduction')->andReturn(true);

        $this->artisan('db:rebuild')
            ->assertFailed();
    }

    public function test_refuses_to_run_in_a_worktree_that_shares_the_main_checkouts_database(): void
    {
        $this->useWorktree(mainDatabase: 'app_local', worktreeDatabase: 'app_local');

        $this->artisan('db:rebuild')
            ->expectsOutputToContain('shares the app_local database')
            ->expectsOutputToContain('php artisan worktree:prepare')
            ->doesntExpectOutputToContain('Rebuilding Database')
            ->assertFailed();
    }

    public function test_a_worktree_with_its_own_database_does_not_share_it(): void
    {
        $this->useWorktree(mainDatabase: 'app_local', worktreeDatabase: 'app_local_feature');

        $this->assertNull($this->sharedWith());
    }

    public function test_a_worktree_whose_gitdir_is_relative_is_found(): void
    {
        $this->useWorktree(mainDatabase: 'app_local', worktreeDatabase: 'app_local', relativeGitDir: true);

        $this->assertSame(realpath($this->repository . '/main'), $this->sharedWith());
    }

    public function test_the_main_checkout_does_not_share_its_own_database(): void
    {
        File::ensureDirectoryExists($this->repository . '/main/.git');
        File::put($this->repository . '/main/.env', "DB_DATABASE=app_local\n");
        $this->app->setBasePath($this->repository . '/main');
        $this->useDatabase('pgsql', 'app_local');

        $this->assertNull($this->sharedWith());
    }

    public function test_a_main_checkout_without_a_database_name_is_not_compared(): void
    {
        $this->useWorktree(mainDatabase: null, worktreeDatabase: 'laravel');

        $this->assertNull($this->sharedWith());
    }

    public function test_sqlite_databases_are_not_compared(): void
    {
        $this->useWorktree(mainDatabase: 'database.sqlite', worktreeDatabase: 'database.sqlite', driver: 'sqlite');

        $this->assertNull($this->sharedWith());
    }

    public function test_a_submodule_is_not_a_worktree(): void
    {
        File::ensureDirectoryExists($this->repository . '/main/.git/modules/lib');
        File::ensureDirectoryExists($this->repository . '/main/lib');
        File::put($this->repository . '/main/lib/.git', 'gitdir: ../.git/modules/lib');
        $this->app->setBasePath($this->repository . '/main/lib');
        $this->useDatabase('pgsql', 'app_local');

        $this->assertNull($this->sharedWith());
    }

    public function test_command_is_registered_with_correct_signature(): void
    {
        $this->artisan('db:rebuild --help')
            ->assertSuccessful();
    }

    public function test_base_steps_returns_canonical_rebuild_flow(): void
    {
        $steps = $this->invokeProtectedMethod(new RebuildDatabaseCommand(), 'baseSteps');

        $this->assertSame([
            'Clearing cache',
            'Clearing queue',
            'Clearing schedule cache',
            'Running migrations',
            'Seeding database',
        ], array_keys($steps));
    }

    public function test_cache_steps_pass_before_the_cache_tables_exist(): void
    {
        // An empty database: the database cache store has no tables yet,
        // and clearing an overlapping task's lock reads its lock table.
        config(['cache.default' => 'database']);
        $this->app->make(Schedule::class)->command('inspire')->withoutOverlapping();

        /** @var RebuildDatabaseCommand $command */
        $command = Artisan::all()['db:rebuild'];
        $command->setInput(new ArrayInput([]));
        $command->setOutput(new OutputStyle(new ArrayInput([]), new BufferedOutput()));
        $steps = $this->invokeProtectedMethod($command, 'baseSteps');

        $steps['Clearing cache']();
        $steps['Clearing schedule cache']();

        $this->addToAssertionCount(1);
    }

    public function test_default_append_steps_is_empty(): void
    {
        $steps = $this->invokeProtectedMethod(new RebuildDatabaseCommand(), 'appendSteps');

        $this->assertSame([], $steps);
    }

    public function test_steps_merges_base_and_append(): void
    {
        $command = new class extends RebuildDatabaseCommand
        {
            protected function appendSteps(): array
            {
                return [
                    'App custom step' => fn () => null,
                ];
            }
        };

        $steps = $this->invokeProtectedMethod($command, 'steps');

        $this->assertSame([
            'Clearing cache',
            'Clearing queue',
            'Clearing schedule cache',
            'Running migrations',
            'Seeding database',
            'App custom step',
        ], array_keys($steps));
    }

    public function test_steps_can_be_fully_overridden_for_custom_ordering(): void
    {
        $command = new class extends RebuildDatabaseCommand
        {
            protected function steps(): array
            {
                // Interleave an app step between base steps.
                $base = $this->baseSteps();

                return [
                    'Clearing cache' => $base['Clearing cache'],
                    'Pre-migration check' => fn () => null,
                    'Running migrations' => $base['Running migrations'],
                    'Seeding database' => $base['Seeding database'],
                ];
            }
        };

        $steps = $this->invokeProtectedMethod($command, 'steps');

        $this->assertSame([
            'Clearing cache',
            'Pre-migration check',
            'Running migrations',
            'Seeding database',
        ], array_keys($steps));
    }

    /**
     * Lays out a main checkout and a linked worktree as git does, and
     * runs the application from the worktree with its own database.
     */
    private function useWorktree(?string $mainDatabase, string $worktreeDatabase, bool $relativeGitDir = false, string $driver = 'pgsql'): void
    {
        $main = $this->repository . '/main';
        $worktree = $this->repository . '/main/.worktrees/feature';
        $gitDir = $main . '/.git/worktrees/feature';

        File::ensureDirectoryExists($gitDir);
        File::ensureDirectoryExists($worktree);
        File::put($gitDir . '/commondir', "../..\n");
        File::put($worktree . '/.git', 'gitdir: ' . ($relativeGitDir ? '../../.git/worktrees/feature' : $gitDir) . "\n");
        File::put($main . '/.env', $mainDatabase === null ? "APP_NAME=App\n" : "APP_NAME=App\nDB_DATABASE={$mainDatabase}\n");

        $this->app->setBasePath($worktree);
        $this->useDatabase($driver, $worktreeDatabase);
    }

    private function useDatabase(string $driver, string $database): void
    {
        config([
            'database.default' => 'app',
            'database.connections.app' => ['driver' => $driver, 'database' => $database],
        ]);
    }

    private function sharedWith(): ?string
    {
        $command = new RebuildDatabaseCommand();
        $command->setLaravel($this->app);

        /** @var string|null $result */
        $result = (new ReflectionMethod($command, 'mainCheckoutSharingDatabase'))->invoke($command);

        return $result;
    }

    /**
     * @return array<string, callable(): mixed>
     */
    private function invokeProtectedMethod(RebuildDatabaseCommand $command, string $method): array
    {
        $reflection = new ReflectionMethod($command, $method);
        /** @var array<string, callable(): mixed> $result */
        $result = $reflection->invoke($command);

        return $result;
    }
}
