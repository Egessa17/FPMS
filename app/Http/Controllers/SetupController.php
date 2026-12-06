<?php

namespace App\Http\Controllers;

use App\Http\Requests\SetupRequest;
use App\Http\Resources\DepartmentResource;
use App\Http\Resources\ServicePriceResource;
use App\Http\Resources\ServiceResource;
use App\Http\Resources\StaffMemberResource;
use App\Models\Department;
use App\Models\Service;
use App\Models\StaffMember;
use App\Services\SetupService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class SetupController extends Controller
{
    public function __construct(private SetupService $setup) {}

    public function departments(SetupRequest $request): AnonymousResourceCollection
    {
        return DepartmentResource::collection($this->filtered(Department::query(), $request)->orderBy('id')->paginate($request->integer('per_page', 25)));
    }

    public function department(Department $department): DepartmentResource
    {
        return new DepartmentResource($department);
    }

    public function createDepartment(SetupRequest $request): DepartmentResource
    {
        return new DepartmentResource($this->setup->createDepartment($request->user()->id, $request->validated()));
    }

    public function updateDepartment(SetupRequest $request, Department $department): DepartmentResource
    {
        return new DepartmentResource($this->setup->updateDepartment($request->user()->id, $department->id, $request->validated()));
    }

    public function departmentStatus(SetupRequest $request, Department $department): DepartmentResource
    {
        return new DepartmentResource($this->setup->departmentStatus($request->user()->id, $department->id,
            $request->routeIs('departments.reactivate'), $request->validated()));
    }

    public function services(SetupRequest $request): AnonymousResourceCollection
    {
        return ServiceResource::collection($this->filtered(Service::with(['department', 'latestPrice']), $request)->orderBy('id')->paginate($request->integer('per_page', 25)));
    }

    public function service(Service $service): ServiceResource
    {
        return new ServiceResource($service->load(['department', 'latestPrice']));
    }

    public function createService(SetupRequest $request): ServiceResource
    {
        return new ServiceResource($this->setup->createService($request->user()->id, $request->validated()));
    }

    public function updateService(SetupRequest $request, Service $service): ServiceResource
    {
        return new ServiceResource($this->setup->updateService($request->user()->id, $service->id, $request->validated()));
    }

    public function serviceStatus(SetupRequest $request, Service $service): ServiceResource
    {
        return new ServiceResource($this->setup->serviceStatus($request->user()->id, $service->id,
            $request->routeIs('services.reactivate'), $request->validated()));
    }

    public function prices(SetupRequest $request, Service $service): AnonymousResourceCollection
    {
        return ServicePriceResource::collection($service->prices()->orderByDesc('id')->paginate($request->integer('per_page', 25)));
    }

    public function changePrice(SetupRequest $request, Service $service): ServiceResource
    {
        return new ServiceResource($this->setup->changePrice($request->user()->id, $service->id, $request->validated()));
    }

    public function staffMembers(SetupRequest $request): AnonymousResourceCollection
    {
        return StaffMemberResource::collection($this->filtered(StaffMember::with('department'), $request)->orderBy('id')->paginate($request->integer('per_page', 25)));
    }

    public function staffMember(StaffMember $staff): StaffMemberResource
    {
        return new StaffMemberResource($staff->load('department'));
    }

    public function createStaff(SetupRequest $request): StaffMemberResource
    {
        return new StaffMemberResource($this->setup->createStaff($request->user()->id, $request->validated()));
    }

    public function updateStaff(SetupRequest $request, StaffMember $staff): StaffMemberResource
    {
        return new StaffMemberResource($this->setup->updateStaff($request->user()->id, $staff->id, $request->validated()));
    }

    public function staffStatus(SetupRequest $request, StaffMember $staff): StaffMemberResource
    {
        return new StaffMemberResource($this->setup->staffStatus($request->user()->id, $staff->id,
            $request->routeIs('staff.reactivate'), $request->validated()));
    }

    private function filtered(Builder $query, SetupRequest $request): Builder
    {
        if ($request->filled('q')) {
            $query->where('name', 'ilike', '%'.$request->validated('q').'%');
        }
        $status = $request->validated('status', 'active');
        if ($status !== 'all') {
            $query->where('is_active', $status === 'active');
        }
        if ($request->has('department_id')) {
            $query->where('department_id', $request->integer('department_id'));
        }

        return $query;
    }
}
