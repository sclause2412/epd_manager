<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('format:check {--dirty : Check only changed files}')]
#[Description('Check PHP code with Pint (--test mode, no changes written), including Livewire SFC Blade files')]
final class FormatCheckCommand extends Command
{
    use ResolvesFormatFiles;

    public function handle(): int
    {
        if ($this->option('dirty')) {
            $this->info('Running in --dirty mode: checking only changed files.');
            $changedFiles = $this->resolveChangedFiles();
        } else {
            $changedFiles = $this->resolveAllFiles();
        }

        if ($changedFiles === null) {
            return self::FAILURE;
        }

        $phpFiles = $changedFiles->values();

        if ($phpFiles->isNotEmpty()) {
            return $this->runPint($phpFiles->all());
        }

        $this->info('No PHP files found — skipping Pint.');

        return self::SUCCESS;
    }

    /** @param array<int,string> $files */
    private function runPint(array $files): int
    {
        $this->info(sprintf('Checking Pint on %d PHP file(s)...', count($files)));

        $pint = $this->makeProcess([
            PHP_BINARY,
            base_path('vendor/bin/pint'),
            '--parallel',
            '--test',
            ...$files,
        ]);

        $pint->setWorkingDirectory(base_path());
        $pint->run(function (string $type, string $output): void {
            $this->output->write($output);
        });

        return $pint->isSuccessful() ? self::SUCCESS : self::FAILURE;
    }
}
