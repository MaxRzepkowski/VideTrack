<?php

namespace App\Http\Controllers\Settings;

use App\Catalog\Data\DataSourceCredit;
use App\Catalog\DataSources;
use App\Http\Controllers\Controller;
use App\Tasks\Updates\UpdateCheck;
use Illuminate\Http\JsonResponse;
use Inertia\Inertia;
use Inertia\Response;

final class AboutController extends Controller
{
    /** The page says what it knows; when that is nothing fresh, it asks {@see check()} itself. */
    public function show(DataSources $sources, UpdateCheck $updates): Response
    {
        return Inertia::render('settings/About', [
            'dataSources' => array_map(fn (DataSourceCredit $credit): DataSourceCredit => $credit->translated(), $sources->all()),
            'versionStatus' => $updates->known(),
        ]);
    }

    public function check(UpdateCheck $updates): JsonResponse
    {
        return response()->json(['data' => $updates->check()]);
    }
}
