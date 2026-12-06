<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Cache;

class WilayahController extends Controller
{
    private function loadJson(string $filename, string $cacheKey): array
    {
        return Cache::remember($cacheKey, now()->addDays(30), function () use ($filename) {
            $path = database_path('data/wilayah/' . $filename);
            if (!file_exists($path)) {
                return [];
            }

            $decoded = json_decode((string) file_get_contents($path), true);
            return is_array($decoded) ? $decoded : [];
        });
    }

    public function provinces()
    {
        $provinces = $this->loadJson('provinces.json', 'wilayah_provinces_v1');

        return response()->json([
            'status' => 'success',
            'data' => $provinces,
        ]);
    }

    public function regencies(string $provinceId)
    {
        $byProvince = $this->loadJson('regencies_by_province.json', 'wilayah_regencies_v1');
        $regencies = $byProvince[$provinceId] ?? [];

        return response()->json([
            'status' => 'success',
            'data' => array_values($regencies),
        ]);
    }

    public function districts(string $regencyId)
    {
        $byRegency = $this->loadJson('districts_by_regency.json', 'wilayah_districts_v1');
        $districts = $byRegency[$regencyId] ?? [];

        return response()->json([
            'status' => 'success',
            'data' => array_values($districts),
        ]);
    }
}
