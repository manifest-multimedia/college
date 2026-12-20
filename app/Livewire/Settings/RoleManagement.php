<?php

namespace App\Livewire\Settings;

use Illuminate\Support\Facades\Log;
use Livewire\Component;
use Livewire\Attributes\Locked;
use Livewire\WithPagination;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class RoleManagement extends Component
{
    use WithPagination;

    protected $paginationTheme = 'bootstrap';

    public $search = '';

    public $sortField = 'name';

    public $sortDirection = 'asc';

    // Form properties for add/edit role
    #[Locked]
    public $roleId = null;

    public $name;

    public $description;

    public $selectedPermissions = [];

    public $isOpen = false;

    #[Locked]
    public $editMode = false;

    #[Locked]
    public $viewMode = false;

    protected $listeners = [
        'deleteConfirmed' => 'deleteRole',
        'editRole' => 'editRole',
        'viewRole' => 'viewRole',
        'closeModalAction' => 'closeModal',
    ];

    protected $rules = [
        'name' => 'required|string|max:100',
        'description' => 'nullable|string|max:255',
        'selectedPermissions' => 'array',
    ];

    public function updated($propertyName)
    {
        $this->validateOnly($propertyName);
    }

    public function updatingSearch()
    {
        $this->resetPage();
    }

    public function sortBy($field)
    {
        if ($this->sortField === $field) {
            $this->sortDirection = $this->sortDirection === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sortField = $field;
            $this->sortDirection = 'asc';
        }
    }

    public function openModal($mode = 'add')
    {
        $this->accessSnapshot = null;
        $this->resetValidation();
        $this->reset(['name', 'description', 'selectedPermissions']);

        $this->editMode = $mode === 'edit';
        $this->viewMode = $mode === 'view';
        $this->isOpen = true;

        // Dispatch event to notify JavaScript to open modal
        $this->dispatch('modalStateChanged', ['isOpen' => true]);
    }

    public function closeModal()
    {
        $this->accessSnapshot = null;
        $this->isOpen = false;
        $this->reset(['roleId', 'name', 'description', 'selectedPermissions', 'editMode', 'viewMode']);

        // Dispatch event to notify JavaScript to close modal
        $this->dispatch('closeModal');
    }

    #[Locked]
    public ?string $accessSnapshot = null;

    private function accessFingerprint(Role $role): string
    {
        return hash('sha256', json_encode([$role->id, $role->name, $role->description, $role->permissions->pluck('id')->sort()->values()->all()], JSON_THROW_ON_ERROR));
    }

    public function editRole($id)
    {
        try {
            // Load the role with all its permissions
            $role = Role::with('permissions')->findOrFail($id);

            if ($role->name === 'System' && ! auth()->user()->hasRole('System')) {
                session()->flash('error', 'Unauthorized action. The System role is protected.');

                return;
            }

            // Reset form values first
            $this->reset(['name', 'description', 'selectedPermissions']);

            // Set component properties
            $this->roleId = $role->id;
            $this->accessSnapshot = $this->accessFingerprint($role);
            $this->name = $role->name;
            $this->description = $role->description ?? '';
            $this->selectedPermissions = $role->permissions->pluck('id')->toArray();

            // Log the data loading process according to Laravel 12 standards
            \Illuminate\Support\Facades\Log::info('Role data loaded for editing', [
                'role_id' => $role->id,
                'name' => $role->name,
                'permissions_count' => count($this->selectedPermissions),
            ]);

            // Set modal state
            $this->editMode = true;
            $this->viewMode = false;
            $this->isOpen = true;

            // Dispatch events
            $this->dispatch('modalStateChanged', ['isOpen' => true]);

            // Add a small delay to ensure Livewire state is updated before showing modal
            $this->dispatch('roleDataLoaded');

        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error('Error editing role: '.$e->getMessage(), [
                'role_id' => $id,
                'trace' => $e->getTraceAsString(),
            ]);
            session()->flash('error', 'Failed to load role for editing.');
        }
    }

    public function viewRole($id)
    {
        try {
            // Load the role with all its permissions
            $role = Role::with('permissions')->findOrFail($id);

            if ($role->name === 'System' && ! auth()->user()->hasRole('System')) {
                session()->flash('error', 'Unauthorized action. The System role is protected.');

                return;
            }

            // Reset form values first
            $this->reset(['name', 'description', 'selectedPermissions']);

            // Set component properties
            $this->roleId = $role->id;
            $this->name = $role->name;
            $this->description = $role->description ?? '';
            $this->selectedPermissions = $role->permissions->pluck('id')->toArray();

            // Log the data loading process according to Laravel 12 standards
            \Illuminate\Support\Facades\Log::info('Role data loaded for viewing', [
                'role_id' => $role->id,
                'name' => $role->name,
                'permissions_count' => count($this->selectedPermissions),
            ]);

            // Set modal state
            $this->editMode = false;
            $this->viewMode = true;
            $this->isOpen = true;

            // Dispatch events
            $this->dispatch('modalStateChanged', ['isOpen' => true]);

            // Add a small delay to ensure Livewire state is updated before showing modal
            $this->dispatch('roleDataLoaded');

        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error('Error viewing role: '.$e->getMessage(), [
                'role_id' => $id,
                'trace' => $e->getTraceAsString(),
            ]);
            session()->flash('error', 'Failed to load role details.');
        }
    }

    public function saveRole()
    {
        abort_unless(auth()->user()?->hasAnyRole(['System', 'Super Admin', 'Administrator']), 403);
        abort_if($this->viewMode, 403);
        $this->validate();

        if (strcasecmp($this->name, 'System') === 0 && ! auth()->user()->hasRole('System')) {
            session()->flash('error', 'The System role name is reserved.');

            return;
        }

        try {
            \Illuminate\Support\Facades\DB::transaction(function () {
            if ($this->editMode) {
                $role = Role::query()->lockForUpdate()->findOrFail($this->roleId);
                if ($this->editMode && $this->accessSnapshot !== $this->accessFingerprint($role)) {
                    throw new \App\Services\Authorization\StaleAccessEdit;
                }

                if ($role->name === 'System' && ! auth()->user()->hasRole('System')) {
                    session()->flash('error', 'Unauthorized action. The System role is protected.');

                    return;
                }

                // Check if this is a system role
                if (in_array(strtolower($role->name), ['super admin', 'administrator', 'admin', 'system']) || $role->users()->lockForUpdate()->exists()) {
                    // Allow updating permissions but not the name for system roles
                    if ($role->name !== $this->name) {
                        session()->flash('error', 'Protected or assigned role names cannot be changed.');

                        return;
                    }
                }

                app(\App\Services\Authorization\AdminBoundary::class)->assertRole(auth()->user(), $role, $this->name, $this->selectedPermissions);
                $before = ['name'=>$role->name, 'permissions'=>$role->permissions()->orderBy('name')->pluck('name')->all()];
                $role->name = $this->name;
                $role->description = $this->description;
                $role->save();

                // Sync permissions
                $permissions = \Spatie\Permission\Models\Permission::where('guard_name', $role->guard_name)->whereIn('id', $this->selectedPermissions)->orderBy('id')->lockForUpdate()->get();
                if ($permissions->count() !== count(array_unique($this->selectedPermissions))) {
                    throw new \DomainException('Invalid permission selection.');
                }
                $revokingCanteen = in_array('canteen.access', $before['permissions'], true) && ! $permissions->contains('name', 'canteen.access');
                $attendants = $revokingCanteen ? $role->users()->orderBy('users.id')->lockForUpdate()->get() : collect();
                $role->syncPermissions($permissions);
                if ($revokingCanteen) {
                    foreach ($attendants as $attendant) {
                        if (! $attendant->checkPermissionTo('canteen.access', 'web')) {
                            $attendant->tokens()->whereJsonContains('abilities', 'canteen:access')->delete();
                        }
                    }
                }

                session()->flash('success', 'Role updated successfully.');
            } else {
                app(\App\Services\Authorization\AdminBoundary::class)->assertRole(auth()->user(), null, $this->name, $this->selectedPermissions);
                $before = [];
                $role = Role::create([
                    'name' => $this->name,
                    'description' => $this->description,
                    'guard_name' => 'web',
                ]);

                // Assign permissions
                $permissions = \Spatie\Permission\Models\Permission::where('guard_name', $role->guard_name)->whereIn('id', $this->selectedPermissions)->orderBy('id')->lockForUpdate()->get();
                if ($permissions->count() !== count(array_unique($this->selectedPermissions))) {
                    throw new \DomainException('Invalid permission selection.');
                }
                $role->syncPermissions($permissions);

                session()->flash('success', 'Role created successfully.');
            }

                $after = ['name'=>$role->name, 'permissions'=>$role->permissions()->orderBy('name')->pluck('name')->all()];
                if ($before !== $after) {
                    \Illuminate\Support\Facades\DB::table('role_permission_change_logs')->insert(['actor_id'=>auth()->id(),'role_id'=>$role->id,'before'=>json_encode($before, JSON_THROW_ON_ERROR),'after'=>json_encode($after, JSON_THROW_ON_ERROR),'created_at'=>now()]);
                }
            });
            $this->closeModal();
        } catch (\App\Services\Authorization\StaleAccessEdit $e) {
            session()->flash('error', 'Access changed since you opened this editor. Close and reopen it before saving.');
        } catch (\Exception $e) {
            Log::error('Error saving role: '.$e->getMessage());
            session()->flash('error', 'Failed to save role. Please try again later.');
        }
    }

    public function confirmDelete($id)
    {
        $this->roleId = $id;
        $this->dispatch('showDeleteConfirmation');
    }

    public function deleteRole()
    {
        abort_unless(auth()->user()?->hasAnyRole(['System', 'Super Admin', 'Administrator']), 403);
        try {
            \Illuminate\Support\Facades\DB::transaction(function () {
                $role = Role::query()->lockForUpdate()->findOrFail($this->roleId);
                app(\App\Services\Authorization\AdminBoundary::class)->assertRole(auth()->user(), $role, $role->name, []);
                if (in_array(strtolower($role->name), ['super admin', 'administrator', 'admin', 'student', 'lecturer', 'system']) || $role->users()->lockForUpdate()->exists()) {
                    throw new \DomainException('Protected or assigned role.');
                }
                $before = ['name'=>$role->name, 'permissions'=>$role->permissions()->orderBy('name')->pluck('name')->all()];
                \Illuminate\Support\Facades\DB::table('role_permission_change_logs')->insert(['actor_id'=>auth()->id(),'role_id'=>$role->id,'before'=>json_encode($before, JSON_THROW_ON_ERROR),'after'=>json_encode(['deleted'=>true], JSON_THROW_ON_ERROR),'created_at'=>now()]);
                $role->delete();
            });
            session()->flash('success', 'Role deleted successfully.');
        } catch (\Exception $e) {
            Log::error('Error deleting role: '.$e->getMessage());
            session()->flash('error', 'Failed to delete role. Please try again later.');
        }
    }

    public function render()
    {
        // Get all permissions grouped by category
        $permissions = Permission::all()->groupBy(function ($permission) {
            // Convert from camelCase or snake_case to readable format
            $name = $permission->name;

            // Extract category (text before first hyphen or period)
            if (strpos($name, '-') !== false) {
                return ucwords(strtolower(explode('-', $name)[0]));
            } elseif (strpos($name, '.') !== false) {
                return ucwords(strtolower(explode('.', $name)[0]));
            } else {
                // Default case: use the first word
                $words = preg_split('/(?=[A-Z])/', $name);

                return ucwords(strtolower($words[0]));
            }
        });

        $roles = Role::query()
            ->when(! auth()->user()->hasRole('System'), function ($query) {
                return $query->where('name', '!=', 'System');
            })
            ->when($this->search, function ($query) {
                return $query->where('name', 'like', '%'.$this->search.'%');
            })
            ->orderBy($this->sortField, $this->sortDirection)
            ->paginate(10);

        return view('livewire.settings.role-management', [
            'roles' => $roles,
            'permissionGroups' => $permissions,
        ]);
    }
}
