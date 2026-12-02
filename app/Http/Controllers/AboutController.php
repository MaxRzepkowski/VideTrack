<?php

namespace App\Http\Controllers;

use App\Catalog\Data\DataSourceCredit;
use App\Catalog\DataSources;
use App\Tasks\Updates\AvailableUpdate;
use Inertia\Inertia;
use Inertia\Response;

final class AboutController extends Controller
{
    public function __invoke(DataSources $sources, AvailableUpdate $update): Response
    {
        return Inertia::render('About', [
            'dataSources' => array_map(fn (DataSourceCredit $credit): DataSourceCredit => $credit->translated(), $sources->all()),
            'update' => $update->find(),
        ]);
    }
}
