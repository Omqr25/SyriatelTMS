<?php

namespace App\Services\Certificate;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use JsonException;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

final class CertificateDocumentProcess
{
    public const UNSUPPORTED_PDF_ENCODING = 3;

    /** The child only receives a bounded, private copy and a validated configuration. */
    public function run(string $mode, string $source, array $job): array
    {
        $scratch = Storage::disk(CertificateStorage::DISK)->path(CertificateStorage::SCRATCH.'/'.Str::uuid());
        File::makeDirectory($scratch, 0700, true);
        try {
            if (! is_file($source) || filesize($source) > 5 * 1024 * 1024
                || ! copy($source, $scratch.'/source.'.$job['extension'])) {
                $this->reject();
            }
            if (file_put_contents($scratch.'/job.json', json_encode($job, JSON_THROW_ON_ERROR)) === false) {
                $this->reject();
            }
            $process = CertificatePhpProcess::make('certificate-document.php', [$scratch, $mode], $scratch, 12, 128, $mode === 'issue');
            if ($process === null) {
                $this->reject('document_runtime_unavailable');
            }
            // Avoid Symfony's WindowsPipes temp-file allocation, which fails under
            // `php artisan serve` when TEMP/TMP are stripped and sys_get_temp_dir() resolves to C:\Windows.
            $process->disableOutput();
            $exitCode = $process->run();
            if ($exitCode !== 0) {
                $this->logFailure($process, $mode, 'exit');
                if ($mode === 'normalize' && $job['extension'] === 'pdf') {
                    if ($exitCode === self::UNSUPPORTED_PDF_ENCODING) {
                        $this->reject('pdf_background_unsupported_encoding');
                    }
                    if ($exitCode === 1) {
                        $this->reject('pdf_background_rejected');
                    }
                }
                $this->reject();
            }
            $meta = $scratch.'/result.json';
            if (! is_file($meta) || filesize($meta) > 65536 || filesize($meta) === 0) {
                $this->logFailure($process, $mode, 'invalid_output');
                $this->reject();
            }
            try {
                $result = json_decode((string) file_get_contents($meta), true, 16, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                $this->logFailure($process, $mode, 'invalid_output');
                $this->reject();
            }
            if (! is_array($result)) {
                $this->logFailure($process, $mode, 'invalid_output');
                $this->reject();
            }
            if (empty($result['overflow'])) {
                $file = $scratch.'/result';
                if (! is_file($file) || filesize($file) > 5 * 1024 * 1024 || filesize($file) === 0) {
                    $this->logFailure($process, $mode, 'invalid_artifact');
                    $this->reject();
                }
                $result['bytes'] = file_get_contents($file);
            }

            return $result;
        } catch (ProcessTimedOutException $exception) {
            $this->logFailure($process ?? null, $mode, 'timeout', $exception);
            $this->reject('document_timeout');
        } catch (ExceptionInterface $exception) {
            $this->logFailure($process ?? null, $mode, 'process_error', $exception);
            $this->reject('document_runtime_unavailable');
        } finally {
            File::deleteDirectory($scratch);
        }
    }

    private function logFailure(?Process $process, string $mode, string $stage, ?Throwable $exception = null): void
    {
        $started = $process?->isStarted() ?? false;
        $hasOutput = $started && ! $process->isOutputDisabled();
        Log::warning('Certificate document process failed.', [
            'mode' => $mode,
            'stage' => $stage,
            'platform' => PHP_OS_FAMILY,
            'parent_sapi' => PHP_SAPI,
            'windows_system_root_available' => PHP_OS_FAMILY === 'Windows' ? (bool) getenv('SystemRoot', true) : null,
            'exit_code' => $started ? $process->getExitCode() : null,
            'stdout_bytes' => $hasOutput ? strlen($process->getOutput()) : 0,
            'stderr_bytes' => $hasOutput ? strlen($process->getErrorOutput()) : 0,
            'error' => $exception?->getMessage(),
        ]);
    }

    private function reject(string $key = 'document_rejected'): never
    {
        throw ValidationException::withMessages(['background' => __('certificates.'.$key)]);
    }
}
