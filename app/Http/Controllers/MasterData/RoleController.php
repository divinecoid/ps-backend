<?php

namespace App\Http\Controllers\MasterData;

use App\Http\Controllers\Controller;
use App\Http\Traits\CrudTrait;
use App\Models\MasterData\Role;
use Illuminate\Http\Request;

class RoleController extends Controller
{
    use CrudTrait;

    private const PROTECTED_ROLES = ['Admin', 'Preparist', 'Checker'];

    private function isProtected($role): bool
    {
        return $role && in_array(strtolower($role->name), array_map('strtolower', self::PROTECTED_ROLES), true);
    }

    private function protectedIds(array $ids): array
    {
        return Role::withTrashed()->whereIn('id', $ids)
            ->whereIn('name', self::PROTECTED_ROLES)->pluck('id')->all();
    }

    private function protectedResponse()
    {
        return $this->errorResponse(403, 'Peran default (Admin, Preparist, Checker) tidak dapat dihapus atau diubah namanya.');
    }

    private function structure()
    {
        return fn($data) => [
            'id' => $data->id,
            'name' => $data->name,
            'description' => $data->description,
            'is_default' => $this->isProtected($data),
        ];
    }

    public function index(Request $request)
    {
        return $this->baseIndex(
            $request,
            Role::class,
            [],
            ['name'],
            $this->structure()
        );
    }

    public function master(Request $request)
    {
        return $this->baseMaster(
            $request,
            Role::class,
            [],
            ['name'],
            $this->structure()
        );
    }

    public function show($id)
    {
        return $this->baseShow(
            Role::class,
            $id,
            [],
            $this->structure()
        );
    }

    public function store(Request $request)
    {
        return $this->baseStore(
            $request,
            Role::class,
            [
                'name' => 'required|string|unique:mdx_roles,name|max:255',
                'description' => 'nullable|string|max:500',
            ],
            null
        );
    }

    public function update(Request $request, $id)
    {
        $role = Role::withTrashed()->find($id);
        if ($this->isProtected($role) && $request->has('name') && $request->input('name') !== $role->name) {
            return $this->protectedResponse();
        }
        return $this->baseUpdate(
            $request,
            Role::class,
            $id,
            [
                'name' => "sometimes|required|string|max:255,unique:mdx_roles,name,{$id}",
                'description' => "sometimes|nullable|string|max:500",
            ],
            null
        );
    }

    public function destroy($id)
    {
        if ($this->isProtected(Role::withTrashed()->find($id))) {
            return $this->protectedResponse();
        }
        return $this->baseDelete(
            Role::class,
            $id
        );
    }

    public function restore($id)
    {
        return $this->baseRestore(Role::class, $id);
    }

    public function multiDestroy(Request $request)
    {
        $ids = $request->all();
        if (!empty($this->protectedIds($ids))) {
            return $this->protectedResponse();
        }
        return $this->baseDelete(
            Role::class,
            $ids
        );
    }

    public function forceDestroy($id)
    {
        if ($this->isProtected(Role::withTrashed()->find($id))) {
            return $this->protectedResponse();
        }
        return $this->baseForceDelete(
            Role::class,
            $id
        );
    }

    public function multiForceDestroy(Request $request)
    {
        $ids = $request->all();
        if (!empty($this->protectedIds($ids))) {
            return $this->protectedResponse();
        }
        return $this->baseForceDelete(
            Role::class,
            $ids
        );
    }
}
