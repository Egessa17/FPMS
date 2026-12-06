<?php

namespace App\Services;

use App\Exceptions\SetupException;
use App\Models\Department;
use App\Models\Service;
use App\Models\StaffMember;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class SetupService
{
    public function __construct(private AuditLogger $audit) {}

    public function createDepartment(?int $actor, array $data): Department
    {
        return DB::transaction(function () use ($actor, $data) {
            DB::select('SELECT pg_advisory_xact_lock(7420192)');
            $this->departmentRules($data['code'], (bool) $data['day_shift'], (bool) $data['night_shift']);
            $this->uniqueDepartment($data['code'], $data['name']);
            $department = Department::create($data + ['created_by' => $actor, 'updated_by' => $actor])->refresh();
            $this->record($actor, 'department.created', $department, null, 'Department created');

            return $department;
        }, 3);
    }

    public function updateDepartment(int $actor, int $id, array $data): Department
    {
        return DB::transaction(function () use ($actor, $id, $data) {
            DB::select('SELECT pg_advisory_xact_lock(7420192)');
            $department = Department::whereKey($id)->lockForUpdate()->firstOrFail();
            $this->checkVersion($department, $data['version']);
            $this->requireActive($department);
            $before = $department->toArray();
            $values = array_intersect_key($data, array_flip(['name', 'day_shift', 'night_shift']));
            $department->fill($values);
            $this->departmentRules($department->code, $department->day_shift, $department->night_shift);
            $this->uniqueDepartment($department->code, $department->name, $id);
            $this->saveChange($actor, 'department.updated', $department, $before, $data['reason']);

            return $department;
        }, 3);
    }

    public function departmentStatus(int $actor, int $id, bool $active, array $data): Department
    {
        return DB::transaction(function () use ($actor, $id, $active, $data) {
            $department = Department::whereKey($id)->lockForUpdate()->firstOrFail();
            $this->checkVersion($department, $data['version']);
            if (! $active && ($department->services()->where('is_active', true)->exists()
                || $department->staffMembers()->where('is_active', true)->exists())) {
                throw new SetupException('DEPARTMENT_HAS_ACTIVE_RECORDS', 'Deactivate active services and deactivate or transfer active staff before deactivating this department.');
            }
            $this->changeStatus($actor, $department, $active, $data['reason'], 'department');

            return $department;
        }, 3);
    }

    public function createService(?int $actor, array $data): Service
    {
        return DB::transaction(function () use ($actor, $data) {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['service-code:'.$data['code']]);
            $department = Department::whereKey($data['department_id'])->lockForUpdate()->firstOrFail();
            $this->requireActive($department);
            $this->uniqueService($data['code'], $data['name'], $department->id);
            $service = Service::create(['department_id' => $department->id, 'code' => $data['code'],
                'name' => $data['name'], 'unit' => $data['unit'] ?? 'Unit', 'category' => $data['category'] ?? null,
                'source_product_code' => $data['source_product_code'] ?? null, 'created_by' => $actor, 'updated_by' => $actor])->refresh();
            $price = Money::from($data['price'])->amount;
            $service->prices()->create(['amount' => $price, 'service_version' => 1, 'effective_at' => now(),
                'created_by' => $actor, 'reason' => 'Initial catalogue price']);
            $this->record($actor, 'service.created', $service, null, 'Service created', ['price' => $price]);

            return $service->load(['department', 'latestPrice']);
        }, 3);
    }

    public function updateService(int $actor, int $id, array $data): Service
    {
        return DB::transaction(function () use ($actor, $id, $data) {
            $service = $this->lockedService($id);
            $this->checkVersion($service, $data['version']);
            $this->requireActive($service->department);
            $this->uniqueService($service->code, $data['name'], $service->department_id, $id);
            $before = $service->attributesToArray();
            $service->name = $data['name'];
            $service->fill(array_intersect_key($data, array_flip(['unit', 'category'])));
            $this->saveChange($actor, 'service.updated', $service, $before, $data['reason']);

            return $service->load('latestPrice');
        }, 3);
    }

    public function changePrice(int $actor, int $id, array $data): Service
    {
        return DB::transaction(function () use ($actor, $id, $data) {
            $service = $this->lockedService($id);
            $this->checkVersion($service, $data['version']);
            $this->requireActive($service->department);
            $oldPrice = $service->prices()->latest('id')->firstOrFail()->amount;
            $price = Money::from($data['amount'])->amount;
            if ($price === $oldPrice) {
                throw new SetupException('UNCHANGED_PRICE', 'The service already has this price.');
            }
            $service->version++;
            $service->updated_by = $actor;
            $service->save();
            $service->prices()->create(['amount' => $price, 'service_version' => $service->version,
                'effective_at' => now(), 'created_by' => $actor, 'reason' => $data['reason']]);
            $this->audit->record($actor, 'service.price_changed', 'service', (string) $id,
                ['price' => $oldPrice, 'version' => $service->version - 1],
                ['price' => $price, 'version' => $service->version], $data['reason']);

            return $service->load('latestPrice');
        }, 3);
    }

    public function serviceStatus(int $actor, int $id, bool $active, array $data): Service
    {
        return DB::transaction(function () use ($actor, $id, $active, $data) {
            $service = $this->lockedService($id);
            $this->checkVersion($service, $data['version']);
            if ($active) {
                $this->requireActive($service->department);
                if ($service->source_product_code !== null &&
                    (! preg_match('/[\pL\pN]/u', $service->name) || bccomp($service->prices()->latest('id')->firstOrFail()->amount, '0', 2) <= 0)) {
                    throw new SetupException('PRODUCT_REVIEW_REQUIRED', 'Correct the imported product name and set a positive selling price before reactivation.', 422);
                }
            }
            $this->changeStatus($actor, $service, $active, $data['reason'], 'service');

            return $service->load('latestPrice');
        }, 3);
    }

    public function createStaff(?int $actor, array $data): StaffMember
    {
        return DB::transaction(function () use ($actor, $data) {
            $department = Department::whereKey($data['department_id'])->lockForUpdate()->firstOrFail();
            $this->requireActive($department);
            $staff = StaffMember::create($data + ['staff_number' => 'STF_'.strtoupper(Str::random(12)),
                'created_by' => $actor, 'updated_by' => $actor])->refresh();
            $this->record($actor, 'staff.created', $staff, null, 'Staff member added');

            return $staff->load('department');
        }, 3);
    }

    public function updateStaff(int $actor, int $id, array $data): StaffMember
    {
        return DB::transaction(function () use ($actor, $id, $data) {
            $candidate = StaffMember::findOrFail($id);
            $newDepartment = (int) ($data['department_id'] ?? $candidate->department_id);
            $parents = Department::whereIn('id', [$candidate->department_id, $newDepartment])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $staff = StaffMember::whereKey($id)->lockForUpdate()->firstOrFail();
            $this->checkVersion($staff, $data['version']);
            $this->requireActive($staff);
            if (! $parents->has($staff->department_id) || ! $parents->has($newDepartment)) {
                throw new SetupException('STALE_VERSION', 'The staff department changed. Reload the record and retry.');
            }
            $this->requireActive($parents->get($newDepartment));
            $before = $staff->toArray();
            $staff->fill(array_intersect_key($data, array_flip(['department_id', 'name', 'role'])));
            $this->saveChange($actor, 'staff.updated', $staff, $before, $data['reason']);

            return $staff->load('department');
        }, 3);
    }

    public function staffStatus(int $actor, int $id, bool $active, array $data): StaffMember
    {
        return DB::transaction(function () use ($actor, $id, $active, $data) {
            $candidate = StaffMember::findOrFail($id);
            $department = Department::whereKey($candidate->department_id)->lockForUpdate()->firstOrFail();
            $staff = StaffMember::whereKey($id)->lockForUpdate()->firstOrFail();
            $this->checkVersion($staff, $data['version']);
            if ($staff->department_id !== $department->id) {
                throw new SetupException('STALE_VERSION', 'The staff department changed. Reload the record and retry.');
            }
            if ($active) {
                $this->requireActive($department);
            }
            $this->changeStatus($actor, $staff, $active, $data['reason'], 'staff');

            return $staff->load('department');
        }, 3);
    }

    private function lockedService(int $id): Service
    {
        $candidate = Service::findOrFail($id);
        $department = Department::whereKey($candidate->department_id)->lockForUpdate()->firstOrFail();

        return Service::whereKey($id)->lockForUpdate()->firstOrFail()->setRelation('department', $department);
    }

    private function changeStatus(int $actor, Model $model, bool $active, string $reason, string $type): void
    {
        if ($model->is_active === $active) {
            throw new SetupException('UNCHANGED_STATUS', 'The record already has this status.');
        }
        $before = $model->attributesToArray();
        $model->is_active = $active;
        $model->deactivated_at = $active ? null : now();
        $model->deactivation_reason = $active ? null : $reason;
        $this->saveChange($actor, $type.($active ? '.reactivated' : '.deactivated'), $model, $before, $reason);
    }

    private function saveChange(int $actor, string $action, Model $model, array $before, string $reason): void
    {
        if (! $model->isDirty()) {
            throw new SetupException('NO_CHANGES', 'No changes were supplied.');
        }
        $model->version++;
        $model->updated_by = $actor;
        $model->save();
        $this->record($actor, $action, $model, $before, $reason);
    }

    private function record(?int $actor, string $action, Model $model, ?array $before, string $reason, array $extra = []): void
    {
        $this->audit->record($actor, $action, $model->getTable(), (string) $model->id, $before, $model->attributesToArray() + $extra, $reason);
    }

    private function checkVersion(Model $model, int $version): void
    {
        if ($model->version !== $version) {
            throw new SetupException('STALE_VERSION', 'This record changed. Reload it and retry with its current version.');
        }
    }

    private function requireActive(Model $model): void
    {
        if (! $model->is_active) {
            throw new SetupException('INACTIVE_RECORD', 'This operation requires an active record and department.');
        }
    }

    private function uniqueDepartment(string $code, string $name, ?int $except = null): void
    {
        if (Department::where('id', '!=', $except ?? 0)->where(fn ($query) => $query->where('code', $code)->orWhereRaw('lower(name) = ?', [mb_strtolower($name)]))->exists()) {
            throw new SetupException('DUPLICATE_DEPARTMENT', 'A department with this code or name already exists.', 422);
        }
    }

    private function uniqueService(string $code, string $name, int $department, ?int $except = null): void
    {
        if (Service::where('id', '!=', $except ?? 0)->where(fn ($query) => $query->where('code', $code)
            ->orWhere(fn ($nested) => $nested->where('department_id', $department)->whereRaw('lower(name) = ?', [mb_strtolower($name)])))->exists()) {
            throw new SetupException('DUPLICATE_SERVICE', 'A service with this code or department/name already exists.', 422);
        }
    }

    private function departmentRules(string $code, bool $day, bool $night): void
    {
        $valid = match ($code) {
            'PHARMACY' => ! $day && ! $night,
            'RADIOLOGY', 'DENTAL' => $day && ! $night,
            default => $day || $night,
        };
        if (! $valid) {
            throw new SetupException('INVALID_SHIFT_AVAILABILITY', 'Radiology and Dental use day shifts only; Pharmacy is independent with no shifts; other departments need at least one shift.', 422);
        }
    }
}
