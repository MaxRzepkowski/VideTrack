<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Media\ResolveIssueMatches;
use App\Actions\Media\ResolveStoredIssues;
use App\Actions\Media\ResolveTitleDetails;
use App\Catalog\Contracts\SupportsIssues;
use App\Catalog\Data\TitleCredits;
use App\Catalog\ItemMetadata;
use App\Catalog\MediaTypeRegistry;
use App\Catalog\ProviderRegistry;
use App\Catalog\TitleIds;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\MediaRequest;
use App\Http\Requests\Api\V1\ShowMediaRequest;
use App\Http\Resources\Api\V1\MediaDetailsResource;
use App\Http\Resources\Api\V1\TitleCreditsResource;
use App\Library\LibraryStates;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\App;

/**
 * One position, whatever its type — the core asks the type's provider, it
 * never knows which one that is. Reading does not persist the position:
 * only acting on it does.
 */
class MediaController extends Controller
{
    public function show(
        #[CurrentUser] User $viewer,
        ShowMediaRequest $request,
        ResolveTitleDetails $resolve,
        LibraryStates $states,
        TitleIds $ids,
        MediaTypeRegistry $types,
        ProviderRegistry $providers,
        ResolveIssueMatches $matches,
        ResolveStoredIssues $stored,
    ): JsonResponse {
        // Same rule as the pages: a position already in the library survives
        // its provider going dark, and says so.
        $title = $resolve->execute($viewer, $request->mediaType(), $request->mediaRef(), App::getLocale());
        $details = $title->details;
        $type = $types->get($request->mediaType());
        $index = [];
        if (! $title->fromLibrary && ($provider = $providers->forType($type)) instanceof SupportsIssues) {
            $comic = $type->parentType !== null && $request->isIssue()
                ? $provider->details($type->parentType, $provider->issueParent($details->summary->ref), App::getLocale())->summary
                : $details->summary;
            $index = $provider->datedIndex($comic->ref);
            $resolved = $states->forIssues($viewer, $comic, [$comic, ...$details->cards()], $index);
        } else {
            $resolved = $states->resolveForDetails($viewer, $details);
        }

        $meta = ['fromLibrary' => $title->fromLibrary];
        if ($request->has('issue_number') && $type->childType !== null) {
            $ref = $details->summary->ref;
            if ($index === []) {
                $index = $stored->execute($type->code, $ref)?->indexFor($title) ?? [];
            }
            $meta['issues'] = $matches->execute($ref, $index, $request->string('issue_number')->toString(), $type->childType);
        }

        return response()->json([
            'data' => new MediaDetailsResource(
                $details,
                $resolved,
                $ids->of($details->summary->type, $details->summary->ref, ItemMetadata::fromDetails($details)),
                $request->includesCredits() ? TitleCredits::head($details->cast, $details->crew, TitleCredits::CAST_SHOWN) : null,
            ),
            /** @var array{fromLibrary: bool, issues?: list<array{type: string, ref: string, issueNumber: string, title: string}>} */
            'meta' => $meta,
        ]);
    }

    /** The whole cast and crew of a position, as its catalog credits them. */
    public function credits(#[CurrentUser] User $viewer, MediaRequest $request, ResolveTitleDetails $resolve): JsonResponse
    {
        $title = $resolve->execute($viewer, $request->mediaType(), $request->mediaRef(), App::getLocale());

        return response()->json([
            'data' => new TitleCreditsResource(TitleCredits::all($title->details)),
            'meta' => ['fromLibrary' => $title->fromLibrary],
        ]);
    }
}
