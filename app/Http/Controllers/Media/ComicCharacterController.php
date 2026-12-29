<?php

namespace App\Http\Controllers\Media;

use App\Catalog\Contracts\SupportsComicCharacters;
use App\Catalog\Data\ComicCharacter;
use App\Catalog\MediaKind;
use App\Catalog\MediaRef;
use App\Catalog\MediaTypeRegistry;
use App\Catalog\ProviderRegistry;
use App\Http\Controllers\Controller;
use App\Library\LibraryStates;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class ComicCharacterController extends Controller
{
    public function __invoke(#[CurrentUser] User $viewer, Request $request, MediaTypeRegistry $types, ProviderRegistry $providers, LibraryStates $states, string $ref): Response
    {
        $type = MediaKind::Comic->value;
        abort_unless(MediaRef::holds($ref) && $types->hasIssues($type), 404);
        $provider = $providers->forType($types->get($type));
        abort_unless($provider instanceof SupportsComicCharacters, 404);

        $page = $request->integer('page', 1);
        $cards = fn (): array => once(fn (): array => $provider->characterCards($ref, $page));
        $library = fn (): array => $states->resolve($viewer, $cards());
        $defer = ! $request->has('page') && $provider->sharesCharacterIndex();

        return Inertia::render('media/ComicCharacterPage', [
            'character' => fn (): ComicCharacter => $provider->character($ref, $page),
            'cards' => $defer ? Inertia::defer($cards) : $cards,
            'userStates' => $defer ? Inertia::defer($library) : $library,
        ]);
    }
}
