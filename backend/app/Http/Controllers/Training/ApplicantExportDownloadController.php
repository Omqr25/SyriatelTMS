<?php

namespace App\Http\Controllers\Training;

use App\Services\Audit\SecurityAudit;
use App\Services\Audit\AccessDenial;
use App\Http\Controllers\Controller;
use App\Services\Training\ApplicantExport\ExportFiles;
use App\Services\Training\ApplicantExport\ExportStore;
use App\Services\Training\ApplicantExport\ExportCredential;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Cookie;
use Throwable;

class ApplicantExportDownloadController extends Controller
{
    public function authorizeDownload(string $snapshot, int $artifact)
    {
        $this->artifact($snapshot, $artifact);
        $expires = min(now()->timestamp + 60, (int) auth('api')->payload()->get('exp'));
        $ticket = ExportCredential::issue('handoff', $snapshot, $artifact, $expires);

        return response()->json(['ticket' => $ticket], 200, ['Cache-Control' => 'private, no-store']);
    }

    public function redeem(Request $request, string $snapshot, int $artifact)
    {
        $user = $request->user('api');
        $this->artifact($snapshot, $artifact);
        $expires = min(now()->addMinutes(config('applicant_exports.ticket_minutes'))->timestamp, (int) auth('api')->payload()->get('exp'));
        abort_if($expires <= now()->timestamp, 401);
        $credential = ExportCredential::issue('download', $snapshot, $artifact, $expires);
        $parameters = ['snapshot' => $snapshot, 'artifact' => $artifact, 'user' => $user->id,
            'grant' => hash('sha256', $credential)];
        $signed = URL::temporarySignedRoute('applicant-exports.download', Carbon::createFromTimestamp($expires), $parameters, absolute: false);
        $path = route('applicant-exports.download', ['snapshot' => $snapshot, 'artifact' => $artifact], absolute: false);
        $cookie = Cookie::create('tms_export', $credential, $expires, $path,
            secure: $request->isSecure() || app()->isProduction(), httpOnly: true, sameSite: Cookie::SAMESITE_LAX);

        return (new RedirectResponse($signed, 303))->withCookie($cookie)
            ->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function download(Request $request, string $snapshot, int $artifact, ExportFiles $files)
    {
        $user = $request->user('api');
        AccessDenial::unless((string) $user->id === $request->query('user'), 403);
        $this->artifact($snapshot, $artifact);
        $lock = $files->lock($snapshot);
        abort_unless($lock, 404);
        try {
            $task = $this->artifact($snapshot, $artifact);
            $path = $files->directory($snapshot).'/'.$task->file;
            abort_unless(is_file($path) && filesize($path) === (int) $task->bytes, 404);
            $extension = $task->kind === 'zip' ? 'zip' : 'xlsx';
            $filename = 'applicants-'.$snapshot.($task->kind === 'zip' ? '-part-'.$task->part : '').'.'.$extension;
            $headers = [
                'Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer',
                'X-Content-Type-Options' => 'nosniff',
                'Content-Type' => $extension === 'zip' ? 'application/zip' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ];
            app(SecurityAudit::class)->access('download', 'applicant_export', $task->export_id,
                $task->program_id, ['artifact_id' => $task->id, 'artifact_part' => $task->part]);
            Log::info('Applicant export download authorized', [
                'snapshot_id' => $snapshot, 'artifact_id' => $artifact, 'user_id' => $user->id,
                'range' => $request->headers->has('Range'),
            ]);
            $prefix = config('applicant_exports.accel_prefix');
            if ($prefix && ! $request->headers->has('Range') && ! $request->headers->has('If-Range')) {
                // Nginx opens an immutable file on Linux. Delay unlink through request handoff.
                ExportStore::tasks()->where('id', $task->id)->update(['handoff_until' => now()->addMinutes(15)]);
                fclose($lock);

                return response('', 200, $headers + [
                    'X-Accel-Redirect' => rtrim($prefix, '/').'/'.$snapshot.'/'.$task->file,
                    'Content-Disposition' => 'attachment; filename="'.$filename.'"',
                    'ETag' => '"'.$task->sha256.'"',
                ]);
            }

            $response = new class($path, $headers, $lock) extends BinaryFileResponse
            {
                public function __construct(string $path, array $headers, private $lock)
                {
                    parent::__construct($path, 200, $headers, false);
                }

                public function sendContent(): static
                {
                    try {
                        return parent::sendContent();
                    } finally {
                        $this->release();
                    }
                }

                public function __destruct()
                {
                    $this->release();
                }

                private function release(): void
                {
                    if (is_resource($this->lock)) fclose($this->lock);
                }
            };

            return $response->setContentDisposition('attachment', $filename)->setEtag($task->sha256);
        } catch (Throwable $exception) {
            if (is_resource($lock)) fclose($lock);
            throw $exception;
        }
    }

    private function artifact(string $snapshot, int $id): object
    {
        $task = ExportStore::tasks()->addSelect(['applicant_export_tasks.*',
            'program_id' => ExportStore::exports()->select('program_id')->whereColumn('id', 'applicant_export_tasks.export_id'),
        ])->where('export_id', $snapshot)->where('id', $id)->where('state', 'ready')
            ->whereIn('kind', ['excel', 'zip'])->whereNotNull('file')
            ->where(fn ($query) => $query->whereNull('artifact_expires_at')->orWhere('artifact_expires_at', '>', now()))
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('applicant_exports')
                ->whereColumn('applicant_exports.id', 'applicant_export_tasks.export_id')->where('expires_at', '>', now()))
            ->first();
        abort_unless($task, 404);

        return $task;
    }
}
