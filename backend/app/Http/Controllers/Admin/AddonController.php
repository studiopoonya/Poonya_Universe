<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Addon;
use App\Services\{Activity, Receipt};
use Illuminate\Http\{JsonResponse, Request};

class AddonController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(Addon::orderBy('sort_order')->orderBy('id')->get());
    }

    public function store(Request $request): JsonResponse
    {
        $addon = Addon::create($this->validated($request));
        Activity::log('addon.created', "Add-on \"{$addon->name}\" ditambahkan (" . Receipt::rupiah($addon->price) . ')', $addon);

        return response()->json($addon, 201);
    }

    public function update(Request $request, Addon $addon): JsonResponse
    {
        $addon->update($this->validated($request));
        Activity::log('addon.updated', "Add-on \"{$addon->name}\" diubah", $addon, $addon->getChanges());

        return response()->json($addon->fresh());
    }

    public function destroy(Addon $addon): JsonResponse
    {
        // Past bookings keep their copy of the name and price
        $addon->delete();
        Activity::log('addon.deleted', "Add-on \"{$addon->name}\" dihapus");

        return response()->json(['message' => 'Add-on dihapus.']);
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'name'        => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:255'],
            'price'       => ['required', 'integer', 'min:0', 'max:100000000'],
            'max_qty'     => ['required', 'integer', 'between:1,20'],
            'studio_type' => ['nullable', 'in:' . implode(',', \App\Models\Studio::TYPES)], // null = every studio
            'adds_people' => ['boolean'], // each one bought = one more person
            'is_active'   => ['boolean'],
            'sort_order'  => ['nullable', 'integer', 'min:0'],
        ]);
    }
}
