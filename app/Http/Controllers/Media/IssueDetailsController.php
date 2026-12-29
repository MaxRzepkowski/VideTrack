<?php

namespace App\Http\Controllers\Media;

use App\Http\Controllers\Controller;
use App\Http\Responses\IssuePage;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Inertia\Response;

final class IssueDetailsController extends Controller
{
    public function __invoke(#[CurrentUser] User $viewer, IssuePage $page, string $ref, string $issue): Response
    {
        return $page->render($viewer, $ref, $issue);
    }
}
