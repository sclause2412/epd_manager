<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('format:run {--dirty : Format only changed files}')]
#[Description('Format PHP code (including Livewire SFC Blade files) with Pint and Blade markup with Prettier')]
final class FormatRunCommand extends Command
{
    use ResolvesFormatFiles;

    public function handle(): int
    {
        if (app()->isProduction()) {
            $this->error('This command is not available in production environment.');

            return self::FAILURE;
        }

        if ($this->option('dirty')) {
            $this->info('Running in --dirty mode: formatting only changed files.');
            $changedFiles = $this->resolveChangedFiles();
        } else {
            $changedFiles = $this->resolveAllFiles();
        }

        if ($changedFiles === null) {
            return self::FAILURE;
        }

        $phpFiles = $changedFiles->values();
        $bladeFiles = $changedFiles->filter(fn (string $file) => str_ends_with($file, '.blade.php'))->values();

        $exitCode = self::SUCCESS;

        if ($bladeFiles->isNotEmpty()) {
            $exitCode = max($exitCode, $this->runPrettier($bladeFiles->all()));
        } else {
            $this->info('No changed Blade files found — skipping Prettier.');
        }

        if ($phpFiles->isNotEmpty()) {
            $exitCode = max($exitCode, $this->runPint($phpFiles->all()));
        } else {
            $this->info('No changed PHP files found — skipping Pint.');
        }

        return $exitCode;
    }

    /** @param array<int,string> $files */
    private function runPint(array $files): int
    {
        $this->info(sprintf('Running Pint on %d PHP file(s)...', count($files)));

        $pint = $this->makeProcess([
            PHP_BINARY,
            base_path('vendor/bin/pint'),
            '--parallel',
            ...$files,
        ]);

        $pint->setWorkingDirectory(base_path());
        $pint->run(function (string $type, string $output): void {
            $this->output->write($output);
        });

        return $pint->isSuccessful() ? self::SUCCESS : self::FAILURE;
    }

    /** @param array<int,string> $files */
    private function runPrettier(array $files): int
    {
        $this->info(sprintf('Running Prettier on %d Blade file(s)...', count($files)));

        $npx = $this->makeProcess([
            'npx',
            'prettier',
            '--write',
            '--log-level', 'log',
            '--list-different',
            ...$files,
        ]);

        $npx->setWorkingDirectory(base_path());
        $npx->run(function (string $type, string $output): void {
            $this->output->write($output);
        });

        if ($npx->isSuccessful()) {
            $this->normalizeLineEndings($files);
        }

        return $npx->isSuccessful() ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  array<int,string>  $files
     */
    private function normalizeLineEndings(array $files): void
    {
        $configPath = base_path('.prettierrc');

        $endOfLine = 'lf';

        if (is_file($configPath)) {
            $contents = file_get_contents($configPath);
            $config = $contents === false ? null : json_decode($contents, true);

            if (is_array($config)) {
                $overrides = $config['overrides'] ?? [];

                if (! is_array($overrides)) {
                    return;
                }

                foreach ($overrides as $override) {
                    if (! is_array($override)) {
                        continue;
                    }

                    $options = $override['options'] ?? null;

                    if (
                        isset($override['files'])
                        && is_array($override['files'])
                        && in_array('*.blade.php', $override['files'], true)
                        && is_array($options)
                        && is_string($options['endOfLine'] ?? null)
                    ) {
                        $endOfLine = $options['endOfLine'];

                        break;
                    }
                }
            }
        }

        $lineEnding = match ($endOfLine) {
            'crlf' => "\r\n",
            'cr' => "\r",
            'auto' => null,
            default => "\n",
        };

        if ($lineEnding === null) {
            return;
        }

        foreach ($files as $file) {
            $path = base_path($file);

            $contents = file_get_contents($path);

            if ($contents === false) {
                $this->warn("Could not read file: {$file}");

                continue;
            }

            $contents = str_replace(
                ["\r\n", "\r"],
                "\n",
                $contents,
            );

            if ($lineEnding !== "\n") {
                $contents = str_replace("\n", $lineEnding, $contents);
            }

            if (file_put_contents($path, $contents) === false) {
                $this->warn("Could not write file: {$file}");
            }
        }
    }
}
