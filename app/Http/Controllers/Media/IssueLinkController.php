<?php

namespace App\Http\Controllers\Media;

use App\Catalog\Contracts\SupportsIssues;
use App\Catalog\MediaKind;
use App\Catalog\MediaRef;
use App\Catalog\MediaTypeRegistry;
use App\Catalog\ProviderRegistry;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;

final class IssueLinkController extends Controller
{
    public function __invoke(MediaTypeRegistry $types, ProviderRegistry $providers, string $issue): RedirectResponse
    {
        $type = MediaKind::Comic->value;
        abort_unless(MediaRef::holds($issue) && $types->hasIssues($type), 404);
        $provider = $providers->forType($types->get($type));
        abort_unless($provider instanceof SupportsIssues, 404);

        return to_route('issue.details', ['ref' => $provider->seriesForIssue($issue), 'issue' => $issue]);
    }
}
