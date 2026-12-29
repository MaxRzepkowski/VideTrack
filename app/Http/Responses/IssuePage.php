<?php

namespace App\Http\Responses;

use App\Actions\Media\BuildIssueDetails;
use App\Catalog\MediaRef;
use App\Models\User;
use Illuminate\Support\Facades\App;
use Inertia\Response;
use Inertia\ResponseFactory;

/** Resolve links and refreshes in the same request, even without a shared provider cache. */
final readonly class IssuePage
{
    public function __construct(private BuildIssueDetails $build, private ResponseFactory $inertia) {}

    public function render(User $viewer, string $ref, string $issue): Response
    {
        abort_unless(MediaRef::holds($ref.':'.$issue), 404);
        $props = $this->build->execute($viewer, $ref, $issue, App::getLocale());
        abort_if($props === null, 404);

        $page = clone $this->inertia;
        $page->resolveUrlUsing(fn (): string => route('issue.details', ['ref' => $ref, 'issue' => $issue], absolute: false));

        return $page->render('media/IssueDetails', $props);
    }
}
