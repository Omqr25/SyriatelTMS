<?php

namespace App\Services\File;

use App\Services\Certificate\CertificatePhpProcess;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

final class UploadValidator
{
    private const REQUEST_SECONDS = 20;
    private const FILE_SECONDS = 8;

    public function validate(array $files): void
    {
        $deadline = hrtime(true) + self::REQUEST_SECONDS * 1e9;
        foreach ($files as $field => $file) {
            $end = min($deadline, hrtime(true) + self::FILE_SECONDS * 1e9);
            $path = $file->getRealPath();
            if (! $path) {
                $this->reject($field, 'invalid');
            }
            $mime = $file->getMimeType();
            if ($mime === 'application/pdf') {
                $key = str_starts_with($field, 'evidences.') ? 'evidence' : $field;
                $this->pdf($path, $field, config('upload_validation.pages')[$key], $end);
            } else {
                $process = CertificatePhpProcess::make('validate-image.php', [$path, $mime], dirname($path), self::FILE_SECONDS, 256);
                $exit = $this->run($process, $field, $end);
                if ($exit !== 0) {
                    $this->reject($field, $exit === 2 ? 'image' : 'unavailable');
                }
            }
        }
    }

    private function pdf(string $path, string $field, int $limit, float $end): void
    {
        if (! str_contains((string) file_get_contents($path, false, null, 0, 1024), '%PDF-')) {
            $this->reject($field, 'invalid');
        }
        $binary = config('upload_validation.qpdf');
        if (! $binary || ! function_exists('proc_open')) {
            $this->reject($field, 'unavailable');
        }

        // --requires-password uses different exit codes from the inspection commands.
        $password = $this->run(new Process([$binary, '--requires-password', $path]), $field, $end);
        if ($password === 0) {
            $this->reject($field, 'password');
        }
        if (! in_array($password, [2, 3], true)) {
            $this->reject($field, 'unavailable');
        }
        $pages = new Process([$binary, '--suppress-recovery', '--show-npages', $path]);
        if (! in_array($this->run($pages, $field, $end, true), [0, 3], true)
            || ! preg_match('/^[1-9][0-9]*$/D', $count = trim($pages->getOutput()))) {
            $this->reject($field, 'invalid');
        }
        if ((int) $count > $limit) {
            $this->reject($field, 'pages', ['limit' => $limit]);
        }
        if (! in_array($this->run(new Process([$binary, '--suppress-recovery', '--check', $path]), $field, $end), [0, 3], true)) {
            $this->reject($field, 'invalid');
        }
    }

    private function run(?Process $process, string $field, float $end, bool $output = false): int
    {
        if (! $process) {
            $this->reject($field, 'unavailable');
        }
        $remaining = ($end - hrtime(true)) / 1e9;
        if ($remaining <= 0) {
            $this->reject($field, 'timeout');
        }
        try {
            $process->setTimeout($remaining);
            if (! $output) {
                return $process->disableOutput()->run();
            }

            // Only --show-npages needs stdout. Discard parser diagnostics.
            return $process->run(function (string $type, string $data) use ($process, $field) {
                if ($type === Process::ERR) {
                    $process->clearErrorOutput();
                } elseif (strlen($data) > 32) {
                    $this->reject($field, 'invalid');
                }
            });
        } catch (ProcessTimedOutException) {
            $this->reject($field, 'timeout');
        } catch (ExceptionInterface) {
            $this->reject($field, 'unavailable');
        }
    }

    private function reject(string $field, string $key, array $parameters = []): never
    {
        throw ValidationException::withMessages([$field => __("uploads.$key", $parameters)]);
    }
}
