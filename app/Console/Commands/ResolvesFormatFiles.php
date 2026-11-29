<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Support\Collection;
use Symfony\Component\Process\Process;

trait ResolvesFormatFiles
{
    /** @param list<string> $command */
    protected function makeProcess(array $command): Process
    {
        return (new Process($command))->setTimeout(null);
    }

    /** @return null|Collection<int, string> */
    protected function resolveChangedFiles(): ?Collection
    {
        $diff = $this->makeProcess(['git', '-c', 'core.quotepath=off', 'diff', '--name-only', '--diff-filter=ACMR', 'HEAD']);
        $diff->setWorkingDirectory(base_path());
        $diff->run();

        if (! $diff->isSuccessful()) {
            $this->error('git diff failed: '.$diff->getErrorOutput());

            return null;
        }

        $untracked = $this->makeProcess(['git', '-c', 'core.quotepath=off', 'ls-files', '--others', '--exclude-standard']);
        $untracked->setWorkingDirectory(base_path());
        $untracked->run();

        if (! $untracked->isSuccessful()) {
            $this->error('git ls-files failed: '.$untracked->getErrorOutput());

            return null;
        }

        /** @var Collection<int, string> $result */
        $result = collect(explode("\n", trim($diff->getOutput())))
            ->merge(explode("\n", trim($untracked->getOutput())))
            ->filter(fn (string $file) => $file !== '')
            ->reject(fn (string $file): bool => str_starts_with($file, 'resources/views/flux/'))
            ->filter(fn (string $file) => file_exists(base_path($file)))
            ->filter(fn (string $file) => str_ends_with($file, '.php'))
            ->unique()
            ->values();

        return $result;
    }

    /** @return null|Collection<int, string> */
    protected function resolveAllFiles(): ?Collection
    {
        $files = $this->makeProcess([
            'git',
            '-c',
            'core.quotepath=off',
            'ls-files',
            '--cached',
            '--others',
            '--exclude-standard',
            '--',
            '*.php',
        ]);
        $files->setWorkingDirectory(base_path());
        $files->run();

        if (! $files->isSuccessful()) {
            $this->error('git ls-files failed: '.$files->getErrorOutput());

            return null;
        }

        /** @var Collection<int, string> $result */
        $result = collect(explode("\n", trim($files->getOutput())))
            ->filter(fn (string $file) => $file !== '')
            ->reject(fn (string $file): bool => str_starts_with($file, 'resources/views/flux/'))
            ->filter(fn (string $file) => file_exists(base_path($file)))
            ->unique()
            ->values();

        return $result;
    }
}
