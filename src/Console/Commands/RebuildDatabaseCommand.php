<?php

declare(strict_types=1);

namespace Northwestern\SysDev\Chassis\Console\Commands;

use Dotenv\Dotenv;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\App;
use Northwestern\SysDev\Chassis\Console\Concerns\RunsSteps;
use Throwable;

/**
 * Rebuilds the database from scratch with fresh migrations and seeders.
 *
 * Consuming apps typically add one or two app-specific steps (demo seeders,
 * IDE helper generation, cache warmers) after the base flow. The preferred
 * extension point is `appendSteps()`:
 *
 * ```php
 * class RebuildDatabaseCommand extends \Northwestern\SysDev\Chassis\Console\Commands\RebuildDatabaseCommand
 * {
 *     protected function appendSteps(): array
 *     {
 *         return [
 *             'Seeding demo data' => fn () => $this->callSilently('db:seed', ['--class' => 'DemoSeeder', '--force' => true]),
 *             'Generating IDE helpers' => fn () => $this->callSilently('ide-helper:models', ['-N' => true]),
 *         ];
 *     }
 * }
 * ```
 *
 * For full control (removing a base step, interleaving, etc.), override
 * `steps()` and assemble the list directly — `baseSteps()` returns the
 * chassis defaults so you can compose instead of duplicating.
 *
 * It refuses to run in production, and in a linked git worktree whose
 * database is the main checkout's, since a worktree started from a
 * copy of that .env would otherwise wipe the main database.
 */
class RebuildDatabaseCommand extends Command
{
    use RunsSteps;

    protected $signature = 'db:rebuild';

    protected $description = 'Rebuild the database with fresh migrations and seeders';

    public function handle(): int
    {
        if (App::isProduction()) {
            $this->components->error('This command cannot be run in production.');

            return self::FAILURE;
        }

        $mainCheckout = $this->mainCheckoutSharingDatabase();

        if ($mainCheckout !== null) {
            $database = config()->string('database.connections.' . config()->string('database.default') . '.database');

            $this->components->error("This worktree shares the {$database} database with the checkout at {$mainCheckout}.");
            $this->components->bulletList([
                'Set DB_DATABASE in this worktree\'s .env to a database of its own, and create it.',
            ]);

            return self::FAILURE;
        }

        $this->newLine();
        $this->components->info('Rebuilding Database');

        foreach ($this->steps() as $name => $callback) {
            if (! $this->runStep($name, $callback)) {
                $this->displaySummary();

                return self::FAILURE;
            }
        }

        $this->displaySummary();

        if ($this->allPassed()) {
            $this->displayPostBuildInfo();
        }

        return $this->allPassed() ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Display additional information after a successful rebuild.
     *
     * Override to show app-specific details (queue size, demo tokens, etc.).
     */
    protected function displayPostBuildInfo(): void
    {
        //
    }

    protected function successMessage(): string
    {
        return 'Database rebuild complete';
    }

    /**
     * The ordered list of rebuild steps.
     *
     * By default, chassis's base steps followed by anything from appendSteps().
     * Override this method only when you need to remove a base step or
     * interleave app steps inside the base flow.
     *
     * @return array<string, callable(): mixed>
     */
    protected function steps(): array
    {
        return array_merge($this->baseSteps(), $this->appendSteps());
    }

    /**
     * The baseline rebuild steps provided by chassis.
     *
     * Use this from a full `steps()` override when you want to compose with
     * (rather than replace) the default flow.
     *
     * @return array<string, callable(): mixed>
     */
    protected function baseSteps(): array
    {
        return [
            'Clearing cache' => $this->clearCache(...),
            'Clearing queue' => fn () => $this->callSilently('queue:clear', ['--force' => true]),
            'Clearing schedule cache' => $this->clearScheduleCache(...),
            'Running migrations' => fn () => $this->callSilently('migrate:fresh', ['--force' => true]),
            'Seeding database' => fn () => $this->callSilently('db:seed', ['--force' => true]),
        ];
    }

    /**
     * Extra steps to run after the base rebuild flow.
     *
     * Override in a subclass to add app-specific steps. This is the
     * preferred extension point — overriding this instead of `steps()`
     * means you pick up any new base steps chassis adds in future versions.
     *
     * @return array<string, callable(): mixed>
     */
    protected function appendSteps(): array
    {
        return [];
    }

    /**
     * The main checkout's path when the application runs from a linked git
     * worktree that uses the same database as that checkout's .env names.
     *
     * SQLite databases are files, normally in each checkout,
     * so only a database server's databases are compared.
     */
    protected function mainCheckoutSharingDatabase(): ?string
    {
        $connection = config('database.connections.' . config()->string('database.default'));

        if (! is_array($connection) || ($connection['driver'] ?? null) === 'sqlite' || ! is_string($connection['database'] ?? null)) {
            return null;
        }

        $mainCheckout = $this->mainCheckoutPath();

        if ($mainCheckout === null || ! is_file($mainCheckout . '/.env')) {
            return null;
        }

        $mainDatabase = Dotenv::parse((string) file_get_contents($mainCheckout . '/.env'))['DB_DATABASE'] ?? null;

        return $mainDatabase === $connection['database'] ? $mainCheckout : null;
    }

    /**
     * The repository's main checkout when the application runs from a linked
     * worktree. There, .git is a file naming the worktree's git directory,
     * whose commondir file leads back to the main checkout's .git.
     */
    protected function mainCheckoutPath(): ?string
    {
        $base = $this->laravel->basePath();
        $git = $base . '/.git';

        if (! is_file($git) || preg_match('/^gitdir:\s*(.+)$/m', (string) file_get_contents($git), $matches) !== 1) {
            return null;
        }

        $gitDirectory = $this->resolvePath(trim($matches[1]), $base);
        $commonDirectoryFile = $gitDirectory . '/commondir';

        // A submodule's .git is a file too, but its git directory has no commondir.
        if (! is_file($commonDirectoryFile)) {
            return null;
        }

        $commonDirectory = realpath($this->resolvePath(trim((string) file_get_contents($commonDirectoryFile)), $gitDirectory));

        if ($commonDirectory === false || basename($commonDirectory) !== '.git') {
            return null;
        }

        return dirname($commonDirectory);
    }

    /**
     * Clear the scheduler's overlap locks, ignoring errors if the cache table
     * doesn't exist: with the database cache store, an empty database has
     * no lock table until the migrations that follow have created it.
     */
    protected function clearScheduleCache(): void
    {
        try {
            $this->callSilently('schedule:clear-cache');
        } catch (Throwable) {
            // Ignore - database cache table may not exist yet
        }
    }

    /**
     * Clear the application cache, ignoring errors if the cache table doesn't exist.
     */
    protected function clearCache(): void
    {
        try {
            $this->callSilently('cache:clear');
        } catch (Throwable) {
            // Ignore - database cache table may not exist yet
        }
    }

    /**
     * Git writes absolute paths, or relative ones with worktree.useRelativePaths.
     */
    private function resolvePath(string $path, string $from): string
    {
        return preg_match('~^([A-Za-z]:)?[/\\\\]~', $path) === 1 ? $path : $from . '/' . $path;
    }
}
