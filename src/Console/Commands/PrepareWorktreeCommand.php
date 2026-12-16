<?php

declare(strict_types=1);

namespace Northwestern\SysDev\Chassis\Console\Commands;

use Dotenv\Dotenv;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Northwestern\SysDev\Chassis\Console\Concerns\LocatesMainCheckout;

/**
 * Gives a linked git worktree its own .env, databases and Herd site, so
 * an agent or a second session can run the application alongside the
 * main checkout without sharing, or wiping, that checkout's data.
 *
 * Every DB_*DATABASE key in the main checkout's .env, such as DB_DATABASE
 * or a test database's key, gets the worktree's name after its value.
 * In the main checkout, the command does nothing at all.
 */
class PrepareWorktreeCommand extends Command
{
    use LocatesMainCheckout;

    /**
     * PostgreSQL's 63-byte limit, less the _test_N suffix parallel tests add.
     */
    protected const int MAX_DATABASE_NAME_LENGTH = 55;

    /**
     * The longest name a TLS certificate's common name can hold.
     */
    protected const int MAX_HOST_NAME_LENGTH = 64;

    protected $signature = 'worktree:prepare';

    protected $description = 'Give a git worktree its own .env, databases and Herd site';

    public function handle(): int
    {
        $mainCheckout = $this->mainCheckoutPath();

        if ($mainCheckout === null) {
            $this->components->info('This checkout is not a linked git worktree, so there is nothing to prepare.');

            return self::SUCCESS;
        }

        $base = $this->laravel->basePath();
        $environment = $base . '/.env';
        $source = is_file($mainCheckout . '/.env') ? $mainCheckout . '/.env' : $base . '/.env.example';

        if (! is_file($environment)) {
            copy($source, $environment);
        }

        $prepared = $this->prepareDatabases($this->parse($source), $environment, basename($base));
        $url = $this->linkHerdSite($mainCheckout);

        if ($url !== null) {
            $this->write($environment, 'APP_URL', $url);
            $prepared[] = 'APP_URL';
        }

        $this->components->info('Prepared this worktree.');

        foreach ($prepared as $key) {
            $this->components->twoColumnDetail($key, (string) ($this->parse($environment)[$key] ?? ''));
        }

        return self::SUCCESS;
    }

    /**
     * Names each database after the worktree and creates it. Each name comes
     * from the main checkout's value, so a second run changes nothing.
     *
     * @param  array<string, string|null>  $source
     * @return list<string> the keys it set
     */
    protected function prepareDatabases(array $source, string $environment, string $worktree): array
    {
        if (($source['DB_CONNECTION'] ?? null) !== 'pgsql') {
            $this->components->warn('Only PostgreSQL databases are prepared. Give this worktree databases of its own in its .env.');

            return [];
        }

        $keys = [];

        foreach ($source as $key => $database) {
            if (preg_match('/^DB_\w*DATABASE$/', $key) === 1 && $database !== null && $database !== '') {
                $this->write($environment, $key, $name = $this->databaseName($database, $worktree));
                $this->createDatabase($environment, $name);
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * The main checkout's database name with the worktree's after it. A name
     * too long for PostgreSQL ends in a hash of the worktree's name, so
     * two worktrees whose names start alike still get separate ones.
     */
    protected function databaseName(string $database, string $worktree): string
    {
        $name = $database . '_' . Str::slug($worktree, '_');

        if (strlen($name) <= static::MAX_DATABASE_NAME_LENGTH) {
            return $name;
        }

        return substr($name, 0, static::MAX_DATABASE_NAME_LENGTH - 7) . '_' . substr(hash('xxh3', $worktree), 0, 6);
    }

    /**
     * Creates the database on the server .env names, if it doesn't exist.
     * Laravel's migrate can create one too, but the permission tables
     * are missing from a database made that way, so it's made here.
     */
    protected function createDatabase(string $environment, string $name): void
    {
        $settings = $this->parse($environment);

        config(['database.connections.chassis_worktree' => [
            'driver' => 'pgsql',
            'host' => $settings['DB_HOST'] ?? '127.0.0.1',
            'port' => $settings['DB_PORT'] ?? '5432',
            'database' => 'postgres',
            'username' => $settings['DB_USERNAME'] ?? 'root',
            'password' => $settings['DB_PASSWORD'] ?? '',
        ]]);

        $server = DB::connection('chassis_worktree');

        if ($server->selectOne('select 1 from pg_database where datname = ?', [$name]) === null) {
            $server->statement(sprintf('create database "%s"', $name));
        }

        DB::purge('chassis_worktree');
    }

    /**
     * Links the worktree as its own Herd site, served over HTTPS on the PHP
     * version herd.yml names, and returns its URL. Without Herd it says
     * how to serve the worktree instead, and leaves APP_URL as it is.
     */
    protected function linkHerdSite(string $mainCheckout): ?string
    {
        if (! Process::run(['herd', '--version'])->successful()) {
            $this->components->warn('Herd isn\'t installed. Serve this worktree with `php artisan serve --port=<a free port>` and set APP_URL to the address it prints.');

            return null;
        }

        $base = $this->laravel->basePath();
        $tld = trim(Process::run(['herd', 'tld'])->throw()->output());
        $site = $this->siteName(basename($mainCheckout) . '-' . basename($base), $tld);

        Process::path($base)->run(['herd', 'link', '--secure', $site])->throw();

        $herdConfiguration = is_file($base . '/herd.yml') ? (string) file_get_contents($base . '/herd.yml') : '';

        if (preg_match('/^php:\s*["\']?([\d.]+)/m', $herdConfiguration, $matches) === 1) {
            Process::path($base)->run(['herd', 'isolate', '--site=' . $site, $matches[1]])->throw();
        }

        return sprintf('https://%s.%s', $site, $tld);
    }

    /**
     * A certificate's name holds at most 64 characters. Herd links a longer
     * one but can't make its certificate, and nginx then stops for every
     * site, so a long name is cut short and ends in a hash of itself.
     */
    protected function siteName(string $name, string $tld): string
    {
        $site = Str::slug($name);
        $length = static::MAX_HOST_NAME_LENGTH - strlen($tld) - 1;

        if (strlen($site) <= $length) {
            return $site;
        }

        return rtrim(substr($site, 0, $length - 7), '-') . '-' . substr(hash('xxh3', $site), 0, 6);
    }

    /**
     * @return array<string, string|null>
     */
    private function parse(string $environment): array
    {
        return Dotenv::parse((string) file_get_contents($environment));
    }

    private function write(string $environment, string $key, string $value): void
    {
        $contents = (string) file_get_contents($environment);
        $line = $key . '=' . $value;

        $contents = preg_match("/^{$key}=.*$/m", $contents) === 1
            ? (string) preg_replace_callback("/^{$key}=.*$/m", fn (): string => $line, $contents)
            : rtrim($contents) . PHP_EOL . $line . PHP_EOL;

        file_put_contents($environment, $contents);
    }
}
