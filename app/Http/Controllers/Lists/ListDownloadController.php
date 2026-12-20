<?php

namespace App\Http\Controllers\Lists;

use App\Http\Controllers\Controller;
use App\Http\Requests\Lists\ListPageRequest;
use App\Library\ListBrowsing;
use App\Library\ListFile;
use App\Library\ListFileFormat;
use App\Library\ListTitles;
use App\Models\MediaList;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Gate;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A list as a file, holding what its page shows: the same search, filters
 * and sort, every page of them. A file and not the clipboard: a browser
 * refuses the clipboard to a page served over plain http, which is how a
 * home server often is.
 */
class ListDownloadController extends Controller
{
    public function __invoke(#[CurrentUser] User $viewer, ListPageRequest $request, MediaList $list, ListFileFormat $format, ListBrowsing $browsing): StreamedResponse
    {
        Gate::authorize('view', $list);

        $browse = $request->listBrowse();
        $file = new ListFile(App::getLocale());

        return response()->streamDownload(function () use ($browsing, $viewer, $list, $browse, $file, $format): void {
            $out = fopen('php://output', 'w') ?: throw new RuntimeException('The response cannot be written.');

            $file->header($out, $format);

            foreach ($browsing->all($viewer, $list, $browse, App::getLocale()) as $item) {
                $file->line($out, $format, $item);
            }

            fclose($out);
        }, ListFile::fileName(ListTitles::shown($list), $format, __('lists.file_name_fallback')), ['Content-Type' => $format->contentType()]);
    }
}
