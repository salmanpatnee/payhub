<?php

namespace App\Http\Controllers\Api\Central;

use App\Http\Controllers\Controller;
use App\Models\Brand;
use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * Temporary read only export of this deployment's brands, so Central can copy them once
 * (spec 0022, AC-14). Removed after every deployment is imported. Writes nothing.
 */
class CentralBrandListController extends Controller
{
    public function __invoke(): JsonResponse
    {
        try {
            $brands = Brand::query()
                ->orderBy('name')
                ->get(['name', 'slug', 'website_url', 'primary_color', 'secondary_color', 'logo_path'])
                ->map(fn (Brand $brand) => [
                    'slug' => $brand->slug,
                    'name' => $brand->name,
                    'website_url' => $brand->website_url,
                    'primary_color' => $brand->primary_color,
                    'secondary_color' => $brand->secondary_color,
                    'logo_url' => $brand->logo_path ? asset('storage/'.$brand->logo_path) : null,
                ])
                ->values();
        } catch (Throwable $e) {
            report($e);

            return response()->json(['error' => 'brands_unavailable'], 503);
        }

        return response()->json([
            'contract_version' => 'v1',
            'brands' => $brands,
        ]);
    }
}
