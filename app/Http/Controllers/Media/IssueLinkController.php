<?php

namespace App\Http\Controllers\Media;

use App\Catalog\Contracts\SupportsIssues;
use App\Catalog\MediaKind;
use App\Catalog\MediaRef;
use App\Catalog\MediaTypeRegistry;
use App\Catalog\ProviderRegistry;
use App\Http\Controllers\Controller;
use App\Http\Responses\IssuePage;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Inertia\Response;

final class IssueLinkController extends Controller
{
    public function __invoke(#[CurrentUser] User $viewer, IssuePage $page, MediaTypeRegistry $types, ProviderRegistry $providers, string $issue): Response
    {
        $type = MediaKind::Comic->value;
        abort_unless(MediaRef::holds($issue) && $types->hasIssues($type), 404);
        $provider = $providers->forType($types->get($type));
        abort_unless($provider instanceof SupportsIssues, 404);

        return $page->render($viewer, $provider->seriesForIssue($issue), $issue);
    }
}
