<?php

namespace App\Livewire\Settings;

use App\Services\Authorization\PermissionDefinition;
use App\Services\Authorization\StaleAccessEdit;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;
use Spatie\Permission\Models\Permission;

class PermissionsManagement extends Component
{
    use WithPagination;

    protected $paginationTheme = 'bootstrap';

    public $search = '';

    public $sortField = 'name';

    public $sortDirection = 'asc';

    public $categoryFilter = '';

    // Form properties for add/edit permission
    #[Locked]
    public $permissionId = null;

    #[Locked]
    public ?string $definitionSnapshot = null;

    #[Locked]
    public ?int $deleteId = null;

    #[Locked]
    public ?string $deleteSnapshot = null;

    public $name;

    public $description;

    public $category;

    public $guardName = 'web';

    public $isOpen = false;

    #[Locked]
    public $editMode = false;

    #[Locked]
    public $viewMode = false;

    protected $listeners = [
        'deleteConfirmed' => 'deletePermission',
        'editPermission' => 'editPermission',
        'viewPermission' => 'viewPermission',
        'closeModalAction' => 'closeModal',
    ];

    protected $rules = [
        'name' => 'required|string|max:100',
        'description' => 'nullable|string|max:255',
        'category' => 'required|string|max:50',
        'guardName' => 'required|in:web,api',
    ];

    public function updated($propertyName)
    {
        $this->validateOnly($propertyName);
    }

    public function updatingSearch()
    {
        $this->resetPage();
    }

    public function updatingCategoryFilter()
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
        abort_unless(auth()->user()?->hasRole('System'),403);
        abort_unless($mode === 'add',403);
        $this->permissionId = null;
        $this->definitionSnapshot = null;
        $this->resetValidation();
        $this->reset(['name', 'description', 'category', 'guardName']);

        if ($mode === 'add') {
            $this->guardName = 'web';
        }

        $this->editMode = $mode === 'edit';
        $this->viewMode = $mode === 'view';
        $this->isOpen = true;

        // Dispatch events to notify JavaScript to open modal
        $this->dispatch('permissionModalStateChanged', ['isOpen' => true]);

        // Also dispatch permissionDataLoaded event to ensure modal is shown
        // This is needed for consistency with edit and view operations
        $this->dispatch('permissionDataLoaded');

        // Log the action for debugging
        Log::info('Permission modal opened in mode: '.$mode);
    }

    public function closeModal()
    {
        $this->definitionSnapshot = null;
        $this->isOpen = false;
        $this->reset(['permissionId', 'name', 'description', 'category', 'guardName', 'editMode', 'viewMode']);

        // Dispatch event to notify JavaScript to close modal
        $this->dispatch('closeModal');
    }

    public function editPermission($id)
    {
        abort_unless(auth()->user()?->hasRole('System'),403);
        try {
            // Load the permission
            $permission = Permission::findOrFail($id);

            // Reset form values first
            $this->reset(['name', 'description', 'category', 'guardName']);

            // Extract category from permission name
            $category = $this->extractCategoryFromName($permission->name);

            // Set component properties
            $this->permissionId = $permission->id;
            $this->definitionSnapshot = app(PermissionDefinition::class)->fingerprint($permission);
            $this->name = $permission->name;
            $this->description = $permission->description ?? '';
            $this->category = $category;
            $this->guardName = $permission->guard_name;

            // Log the data loading process
            Log::info('Permission data loaded for editing', [
                'permission_id' => $permission->id,
                'name' => $permission->name,
            ]);

            // Set modal state
            $this->editMode = true;
            $this->viewMode = false;
            $this->isOpen = true;

            // Dispatch events
            $this->dispatch('permissionModalStateChanged', ['isOpen' => true]);
            $this->dispatch('permissionDataLoaded');

        } catch (\Exception $e) {
            Log::error('Error editing permission: '.$e->getMessage(), [
                'permission_id' => $id,
                'trace' => $e->getTraceAsString(),
            ]);
            session()->flash('error', 'Failed to load permission for editing.');
        }
    }

    public function viewPermission($id)
    {
        abort_unless(auth()->user()?->hasAnyRole(['System','Super Admin','Administrator']),403);
        try {
            // Load the permission
            $permission = Permission::findOrFail($id);

            // Reset form values first
            $this->reset(['name', 'description', 'category', 'guardName']);

            // Extract category from permission name
            $category = $this->extractCategoryFromName($permission->name);

            // Set component properties
            $this->permissionId = $permission->id;
            $this->definitionSnapshot = null;
            $this->name = $permission->name;
            $this->description = $permission->description ?? '';
            $this->category = $category;
            $this->guardName = $permission->guard_name;

            // Log the data loading process
            Log::info('Permission data loaded for viewing', [
                'permission_id' => $permission->id,
                'name' => $permission->name,
            ]);

            // Set modal state
            $this->editMode = false;
            $this->viewMode = true;
            $this->isOpen = true;

            // Dispatch events
            $this->dispatch('permissionModalStateChanged', ['isOpen' => true]);
            $this->dispatch('permissionDataLoaded');

        } catch (\Exception $e) {
            Log::error('Error viewing permission: '.$e->getMessage(), [
                'permission_id' => $id,
                'trace' => $e->getTraceAsString(),
            ]);
            session()->flash('error', 'Failed to load permission details.');
        }
    }

    public function savePermission()
    {
        abort_unless(auth()->user()?->hasRole('System'),403);
        abort_if($this->viewMode,403);
        $this->validate();

        try {
            // Format permission name to include category (e.g., users.create)
            if (! empty($this->category) && ! $this->editMode) {
                // Only format name for new permissions or if specifically requested
                // For new permissions, we want to ensure proper formatting
                if (strpos($this->name, '.') === false && strpos($this->name, '-') === false) {
                    $categorySlug = strtolower(trim($this->category));
                    $nameSlug = strtolower(trim($this->name));
                    $this->name = "{$categorySlug}.{$nameSlug}";
                }

                Log::info('Permission name formatted with category', [
                    'category' => $this->category,
                    'formatted_name' => $this->name,
                ]);
            }

            $permissionData = [
                'name' => $this->name,
                'description' => $this->description,
                'guard_name' => $this->guardName,
            ];

            app(PermissionDefinition::class)->save(auth()->user(), $this->editMode ? (int) $this->permissionId : null, $permissionData, $this->definitionSnapshot);
            session()->flash('success', $this->editMode ? 'Permission updated successfully.' : 'Permission created successfully.');
            $this->closeModal();
        } catch (StaleAccessEdit $e) {
            session()->flash('error', 'Permission changed since you opened this editor. Close and reopen it before saving.');
        } catch (\DomainException $e) {
            session()->flash('error', $e->getMessage());
        } catch (\Exception $e) {
            Log::error('Error saving permission: '.$e->getMessage());
            session()->flash('error', 'Failed to save permission. Please try again later.');
        }
    }

    public function confirmDelete($id)
    {
        abort_unless(auth()->user()?->hasRole('System'),403);
        $permission = Permission::findOrFail($id);
        $this->deleteId = $permission->id;
        $this->deleteSnapshot = app(PermissionDefinition::class)->fingerprint($permission);
        $this->dispatch('showDeleteConfirmation');
    }

    public function deletePermission()
    {
        abort_unless(auth()->user()?->hasRole('System'),403);
        abort_unless($this->deleteId,403);
        try {
            app(PermissionDefinition::class)->delete(auth()->user(),$this->deleteId,$this->deleteSnapshot);
            session()->flash('success', 'Permission deleted successfully.');
        } catch (StaleAccessEdit $e) {
            session()->flash('error', 'Permission changed. Review it again before deleting.');
        } catch (\DomainException $e) {
            session()->flash('error', $e->getMessage());
        } catch (\Exception $e) {
            Log::error('Error deleting permission: '.$e->getMessage());
            session()->flash('error', 'Failed to delete permission. Please try again later.');
        } finally {
            $this->deleteId = null;
            $this->deleteSnapshot = null;
        }
    }

    /**
     * Extract category from permission name
     *
     * @param  string  $name
     * @return string
     */
    private function extractCategoryFromName($name)
    {
        // Convert from camelCase or snake_case to readable format
        if (strpos($name, '-') !== false) {
            return ucwords(strtolower(explode('-', $name)[0]));
        } elseif (strpos($name, '.') !== false) {
            return ucwords(strtolower(explode('.', $name)[0]));
        } else {
            // Default case: use the first word
            $words = preg_split('/(?=[A-Z])/', $name);

            return ucwords(strtolower($words[0]));
        }
    }

    /**
     * Get all available permission categories
     *
     * @return array
     */
    public function getPermissionCategories()
    {
        return Permission::all()->map(function ($permission) {
            return $this->extractCategoryFromName($permission->name);
        })->unique()->sort()->values()->toArray();
    }

    public function render()
    {
        abort_unless(auth()->user()?->hasAnyRole(['System','Super Admin','Administrator']),403);
        // Get permissions with optional filtering
        $permissionTable = (new Permission)->getTable();
        $pivot = config('permission.table_names.model_has_permissions');
        $permissionKey = config('permission.column_names.permission_pivot_key') ?: 'permission_id';
        $permissions = Permission::query()
            ->withCount('roles')
            // The active request guard (e.g. Sanctum) may have no user provider.
            ->addSelect(['users_count' => (new Permission)->getConnection()->table($pivot)
                ->selectRaw('COUNT(*)')
                ->whereColumn($pivot.'.'.$permissionKey, $permissionTable.'.id')
                ->where($pivot.'.model_type', (new User)->getMorphClass())])
            ->when($this->search, function ($query) {
                // Only search in the name field since description may not exist
                return $query->where('name', 'like', '%'.$this->search.'%');
            })
            ->when($this->categoryFilter, function ($query) {
                $categoryPattern = $this->categoryFilter.'%';

                return $query->where(function ($q) use ($categoryPattern) {
                    $q->where('name', 'like', $categoryPattern)
                        ->orWhere('name', 'like', strtolower($categoryPattern));
                });
            })
            ->orderBy(in_array($this->sortField,['name','guard_name'],true) ? $this->sortField : 'name', $this->sortDirection === 'desc' ? 'desc' : 'asc')
            ->paginate(10);

        // Group permissions by category for display
        $permissionsByCategory = $permissions->groupBy(function ($permission) {
            return $this->extractCategoryFromName($permission->name);
        });

        return view('livewire.settings.permissions-management', [
            'permissions' => $permissions,
            'permissionsByCategory' => $permissionsByCategory,
            'categories' => $this->getPermissionCategories(),
        ]);
    }
}
