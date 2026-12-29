<?php

namespace App\Http\Controllers\Media;

use App\Actions\Media\BuildIssueDetails;
use App\Catalog\MediaRef;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Inertia\Inertia;
use Inertia\Response;

final class IssueDetailsController extends Controller
{
    public function __invoke(
        #[CurrentUser] User $viewer,
        BuildIssueDetails $build,
        Request $request,
        string $ref,
        string $issue,
    ): Response {
        abort_unless(MediaRef::holds($ref.':'.$issue), 404);

        $props = $build->execute($viewer, $ref, $issue, App::getLocale(), $request->session()->get('refreshedIssue') === $ref.':'.$issue);
        abort_if($props === null, 404);

        return Inertia::render('media/IssueDetails', $props);
    }
}
