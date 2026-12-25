<?php

namespace App\Http\Controllers;

use App\Support\RoutePriority\RoutePrioritySettings;
use Fleetbase\FleetOps\Models\ServiceArea;
use Fleetbase\FleetOps\Support\AdhocDispatch\AdhocDispatch;
use Fleetbase\Support\Auth;
use Illuminate\Http\Request;

/**
 * Lets the administration read and change the "fast bud først" settings of the signed-in company,
 * and overrides for each of its service areas.
 * Choosing the strategy itself happens in Fleet-Ops' own dispatch settings, where it is listed.
 */
class RoutePrioritySettingsController extends Controller
{
    public function show()
    {
        $company = Auth::getCompany();
        if (!$company) {
            return response()->json(['error' => 'No company'], 401);
        }

        return response()->json($this->payload(RoutePrioritySettings::forCompany($company)));
    }

    public function save(Request $request)
    {
        $company = Auth::getCompany();
        if (!$company) {
            return response()->json(['error' => 'No company'], 401);
        }

        $request->validate($this->rules());
        RoutePrioritySettings::save($company, $request->all());

        return $this->show();
    }

    /**
     * Overrides for one service area. Send only the settings that differ from the company's;
     * an empty body removes the area's overrides.
     */
    public function saveArea(Request $request, string $area)
    {
        $company = Auth::getCompany();
        if (!$company) {
            return response()->json(['error' => 'No company'], 401);
        }
        if (!ServiceArea::where('company_uuid', $company->uuid)->where('public_id', $area)->exists()) {
            return response()->json(['error' => 'Unknown service area'], 404);
        }

        $request->validate($this->rules());
        RoutePrioritySettings::saveArea($company, $area, $request->all());

        return $this->show();
    }

    protected function rules(): array
    {
        $rules = [
            'enabled'  => ['sometimes', 'boolean'],
            'fallback' => ['sometimes', 'string'],
        ];
        foreach (RoutePrioritySettings::NUMERIC as $key => $spec) {
            $rules[$key] = ['sometimes', 'integer', 'min:' . $spec['min'], 'max:' . $spec['max']];
        }

        return $rules;
    }

    protected function payload(RoutePrioritySettings $settings): array
    {
        $company   = Auth::getCompany();
        $overrides = RoutePrioritySettings::areaOverrides($company);
        $names     = ServiceArea::where('company_uuid', $company->uuid)->pluck('name', 'public_id');

        $areas = [];
        foreach ($names as $publicId => $name) {
            $areas[] = [
                'id'        => $publicId,
                'name'      => $name,
                'overrides' => $overrides[$publicId] ?? [],
                'effective' => RoutePrioritySettings::forCompany($company, $publicId)->toArray(),
            ];
        }

        return [
            'settings'  => $settings->toArray(),
            'areas'     => $areas,
            'fallbacks' => array_values(array_filter(AdhocDispatch::describe(), fn ($s) => $s['name'] !== 'route_priority')),
        ];
    }
}
