<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\PublicCatalogueRecord;
use App\Models\PortfolioCategory;
use App\Models\PortfolioProject;
use App\Support\PortfolioDescription;
use Illuminate\Http\Request;

class PortfolioController extends Controller
{
    public function index(Request $request)
    {
        $query = PortfolioProject::with('portfolioCategory')->where('active', true);
        if ($request->category) {
            $query->whereHas('portfolioCategory', fn ($q) => $q->where('slug', $request->category));
        }

        return response()->json($query->orderBy('order')->get());
    }

    public function show($slug)
    {
        $project = PublicCatalogueRecord::find(PortfolioProject::with('portfolioCategory'), (string) $slug);

        // Re-sanitize on read so older rows never become trusted markup merely
        // because the frontend now supports section-based descriptions.
        $project->setAttribute('description_html', PortfolioDescription::html($project->description));

        return response()->json($project);
    }

    public function categories()
    {
        return response()->json(PortfolioCategory::withCount(['projects' => fn ($q) => $q->where('active', true)])->get());
    }
}
