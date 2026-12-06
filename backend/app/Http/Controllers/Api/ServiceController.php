<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\PublicCatalogueRecord;
use App\Models\Service;

class ServiceController extends Controller
{
    public function index()
    {
        return response()->json(Service::where('active', true)->orderBy('order')->get());
    }

    public function show($slug)
    {
        $service = PublicCatalogueRecord::find(Service::query(), (string) $slug);

        return response()->json($service);
    }
}
