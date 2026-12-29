<?php

namespace App\Http\Controllers\Media;

use App\Http\Controllers\Controller;
use App\Http\Requests\Media\TitleDetailsRequest;
use App\Http\Responses\TitlePage;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Inertia\Response;

class TitleDetailsController extends Controller
{
    public function __invoke(#[CurrentUser] User $viewer, TitleDetailsRequest $request, TitlePage $page, string $type, string $ref): Response
    {
        return $page->render($viewer, $request, $type, $ref);
    }
}
