<?php

namespace App\Http\Controllers\MasterData;

use App\Http\Controllers\Controller;
use App\Models\MasterData\SkuAlias;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SkuAliasController extends Controller
{
    public function index(Request $request)
    {
        $rows = SkuAlias::query()
            ->when($request->query('type'), fn($q, $type) => $q->where('type', $type))
            ->orderBy('type')->orderBy('alias')
            ->get();

        return response()->json(['success' => true, 'data' => $rows]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(SkuAlias::TYPES)],
            'alias' => 'required|string|max:255',
            'target' => 'required|string|max:255',
        ]);
        $key = SkuAlias::normalize($data['alias']);
        if ($key === '') {
            return response()->json(['success' => false, 'message' => 'Alias tidak valid'], 422);
        }

        // Re-saving the same alias updates where it points.
        $row = SkuAlias::updateOrCreate(
            ['type' => $data['type'], 'alias_key' => $key],
            ['alias' => trim($data['alias']), 'target' => trim($data['target'])]
        );

        return response()->json(['success' => true, 'data' => $row], 201);
    }

    public function destroy($id)
    {
        SkuAlias::findOrFail($id)->delete();

        return response()->json(['success' => true]);
    }
}
