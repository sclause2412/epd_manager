<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Content;
use App\Models\User;

final class ContentPolicy
{
    public function setup(User $user, Content $content): bool
    {
        return $this->view($user, $content);
    }

    public function viewAny(User $user): bool
    {
        return $user->permission_admin
            || $user->permission_edit
            || $user->permission_delete
            || $user->permission_setup;
    }

    public function view(User $user, Content $content): bool
    {
        if (! $user->is_active) {
            return false;
        }

        if ($user->permission_admin) {
            return true;
        }

        if (! ($user->permission_edit || $user->permission_delete || $user->permission_setup)) {
            return false;
        }

        return $content->users()->whereKey($user->id)->exists();
    }

    public function create(User $user): bool
    {
        return $user->is_active && ($user->permission_admin || $user->permission_create);
    }

    public function editAccessible(User $user): bool
    {
        return $user->is_active && ($user->permission_admin || $user->permission_edit);
    }

    public function settingsAccessible(User $user): bool
    {
        return $user->is_active && ($user->permission_admin || $user->permission_edit || $user->permission_delete);
    }

    public function settings(User $user, Content $content): bool
    {
        return $this->settingsAccessible($user) && $this->view($user, $content);
    }

    public function update(User $user, Content $content): bool
    {
        return $this->editAccessible($user) && $this->view($user, $content);
    }

    public function delete(User $user, Content $content): bool
    {
        if (! $user->is_active) {
            return false;
        }

        if ($user->permission_admin) {
            return true;
        }

        return $user->permission_delete
            && $content->users()->whereKey($user->id)->exists();
    }
}
