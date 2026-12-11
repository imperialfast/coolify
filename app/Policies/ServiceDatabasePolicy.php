<?php

namespace App\Policies;

use App\Models\ServiceDatabase;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class ServiceDatabasePolicy
{
    /**
     * The database is configured through the page of its parent service or application,
     * so every ability delegates to that parent.
     */
    private function parent(ServiceDatabase $serviceDatabase)
    {
        return $serviceDatabase->service ?? $serviceDatabase->application;
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, ServiceDatabase $serviceDatabase): bool
    {
        $parent = $this->parent($serviceDatabase);

        return $parent !== null && Gate::allows('view', $parent);
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return $user->isAdmin();
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, ServiceDatabase $serviceDatabase): bool
    {
        $parent = $this->parent($serviceDatabase);

        return $parent !== null && Gate::allows('update', $parent);
    }

    /**
     * Determine whether the user can deploy or run lifecycle actions on the parent service stack.
     */
    public function deploy(User $user, ServiceDatabase $serviceDatabase): bool
    {
        $parent = $this->parent($serviceDatabase);

        return $parent !== null && Gate::allows('deploy', $parent);
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, ServiceDatabase $serviceDatabase): bool
    {
        $parent = $this->parent($serviceDatabase);

        return $parent !== null && Gate::allows('delete', $parent);
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, ServiceDatabase $serviceDatabase): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, ServiceDatabase $serviceDatabase): bool
    {
        return false;
    }

    /**
     * Determine whether the user can manage database backups.
     */
    public function manageBackups(User $user, ServiceDatabase $serviceDatabase): bool
    {
        $parent = $this->parent($serviceDatabase);

        return $parent !== null && Gate::allows('manageBackups', $parent);
    }

    /**
     * Determine whether the user can upload a backup archive for this service database.
     */
    public function uploadBackup(User $user, ServiceDatabase $serviceDatabase): bool
    {
        $parent = $this->parent($serviceDatabase);

        return $parent !== null && $user->can('uploadBackup', $parent);
    }
}
