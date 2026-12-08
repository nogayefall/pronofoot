<?php

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Models\BetCoverage;
use App\Services\CoverageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Couverture : décision de l’admin (Joué / Ignoré / non renseignée), comme les options. Rien n’est misé par PronoFoot.
 */
final class CoverageController extends Controller
{
    public function update(Request $request, BetCoverage $betCoverage, CoverageService $coverages): JsonResponse
    {
        $validated = $request->validate(['decision' => ['required', 'in:'.implode(',', BetCoverage::DECISIONS)]]);

        return response()->json(['coverage' => CoverageService::serialize($coverages->decide($betCoverage, $validated['decision']))]);
    }
}
