<?php

namespace App\Http\Controllers;

use App\Models\FinancialInstitution;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use RuntimeException;

class FinancialInstitutionController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => FinancialInstitution::query()->withCount('financialAccounts')->get(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'code' => ['nullable', 'string', 'max:50', 'unique:financial_institutions,code'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $institution = FinancialInstitution::query()->create($validated);

        return response()->json([
            'data' => $institution,
        ], 201);
    }

    public function show(FinancialInstitution $financialInstitution): JsonResponse
    {
        return response()->json([
            'data' => $financialInstitution->load('financialAccounts.currency'),
        ]);
    }

    public function update(Request $request, FinancialInstitution $financialInstitution): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'code' => [
                'sometimes',
                'nullable',
                'string',
                'max:50',
                Rule::unique('financial_institutions', 'code')->ignore($financialInstitution),
            ],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $financialInstitution->update($validated);

        return response()->json([
            'data' => $financialInstitution->refresh(),
        ]);
    }

    public function uploadLogo(
        Request $request,
        FinancialInstitution $financialInstitution,
    ): JsonResponse {
        $validated = $request->validate([
            'logo' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);

        $path = $validated['logo']->storePublicly('financial-institutions', 'public');
        if (! $path) {
            throw new RuntimeException('Unable to store the financial institution logo.');
        }

        $previousLogo = $financialInstitution->logo;
        $financialInstitution->update(['logo' => $path]);
        $this->deleteStoredLogo($previousLogo);

        return response()->json([
            'data' => $financialInstitution->refresh(),
        ]);
    }

    public function removeLogo(FinancialInstitution $financialInstitution): JsonResponse
    {
        $previousLogo = $financialInstitution->logo;
        $financialInstitution->update(['logo' => null]);
        $this->deleteStoredLogo($previousLogo);

        return response()->json([
            'data' => $financialInstitution->refresh(),
        ]);
    }

    public function destroy(FinancialInstitution $financialInstitution): JsonResponse
    {
        $this->deleteStoredLogo($financialInstitution->logo);
        $financialInstitution->delete();

        return response()->json(status: 204);
    }

    private function deleteStoredLogo(?string $path): void
    {
        if ($path && str_starts_with($path, 'financial-institutions/')) {
            Storage::disk('public')->delete($path);
        }
    }
}
