<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\AppControls;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ControlController extends Controller
{
    public function update(Request $request, AppControls $controls): JsonResponse
    {
        $validated = $request->validate([
            'announcement' => ['sometimes', 'present', 'nullable', 'string', 'max:300'],
            'maintenance_enabled' => ['sometimes', 'required', 'boolean'],
            'maintenance_message' => ['sometimes', 'required', 'string', 'max:300'],
            'registration_enabled' => ['sometimes', 'required', 'boolean'],
            'ai_enabled' => ['sometimes', 'required', 'boolean'],
            'import_enabled' => ['sometimes', 'required', 'boolean'],
        ]);

        $values = [];
        foreach ($validated as $key => $value) {
            $values[$key] = is_bool(AppControls::DEFAULTS[$key]) ? (bool) $value : trim((string) $value);
        }
        $controls->update($values);

        return response()->json(['data' => $controls->all()]);
    }
}
