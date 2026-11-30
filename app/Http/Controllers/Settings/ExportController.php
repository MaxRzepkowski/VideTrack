<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Integrations\Export\Data\ExportDownload;
use App\Integrations\Export\DependsOnService;
use App\Integrations\Export\ExportFormatRegistry;
use App\Models\User;
use App\Support\Database\Backups;
use App\Tasks\Backups\AccountBackups;
use Illuminate\Container\Attributes\CurrentUser;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The "Export Data" settings section: every download the registered formats
 * offer: the whole backup, flat sheets, other services' import formats.
 */
class ExportController extends Controller
{
    public function index(#[CurrentUser] User $viewer, ExportFormatRegistry $formats, AccountBackups $backups): Response
    {
        return Inertia::render('settings/Export', [
            'formats' => array_map(ExportDownload::of(...), $formats->all()),
            'nightlyBackupAt' => $backups->newestMadeAt($viewer)?->toIso8601String(),
        ]);
    }

    /**
     * The account's newest nightly backup, unpacked: the same file as the
     * backup download, as it stood that night.
     */
    public function nightlyBackup(#[CurrentUser] User $viewer, AccountBackups $backups): StreamedResponse
    {
        [$backup, $madeAt] = $backups->newest($viewer) ?? abort(404);

        return response()->streamDownload(
            fn () => Backups::stream("compress.zlib://{$backup}", 'php://output'),
            'videtrack-'.$viewer->username.'-'.$madeAt->format('Y-m-d').'.json',
            ['Content-Type' => 'application/json'],
        );
    }

    /**
     * The download streams as it is written, so it starts at once however
     * long the history is.
     */
    public function download(#[CurrentUser] User $viewer, ExportFormatRegistry $formats, string $format): StreamedResponse
    {
        $download = $formats->find($format) ?? abort(404);
        abort_if($download instanceof DependsOnService && ! $download->isAvailable(), 503);
        $stem = $viewer->username.($download->part() === null ? '' : '-'.$download->part());

        return response()->streamDownload(
            function () use ($download, $viewer): void {
                $out = fopen('php://output', 'w');

                if ($out !== false) {
                    $download->write($viewer, $out);
                    fclose($out);
                }
            },
            'videtrack-'.$stem.'-'.now()->format('Y-m-d').'.'.$download->extension(),
            ['Content-Type' => $download->contentType()],
        );
    }
}
