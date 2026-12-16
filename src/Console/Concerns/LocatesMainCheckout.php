<?php

declare(strict_types=1);

namespace Northwestern\SysDev\Chassis\Console\Concerns;

/**
 * Finds the repository's main checkout when the application runs from a
 * linked git worktree, by reading the files git leaves in each checkout.
 *
 * @mixin \Illuminate\Console\Command
 */
trait LocatesMainCheckout
{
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

        $gitDirectory = $this->resolveGitPath(trim($matches[1]), $base);
        $commonDirectoryFile = $gitDirectory . '/commondir';

        // A submodule's .git is a file too, but its git directory has no commondir.
        if (! is_file($commonDirectoryFile)) {
            return null;
        }

        $commonDirectory = realpath($this->resolveGitPath(trim((string) file_get_contents($commonDirectoryFile)), $gitDirectory));

        if ($commonDirectory === false || basename($commonDirectory) !== '.git') {
            return null;
        }

        return dirname($commonDirectory);
    }

    /**
     * Git writes absolute paths, or relative ones with worktree.useRelativePaths.
     */
    private function resolveGitPath(string $path, string $from): string
    {
        return preg_match('~^([A-Za-z]:)?[/\\\\]~', $path) === 1 ? $path : $from . '/' . $path;
    }
}
