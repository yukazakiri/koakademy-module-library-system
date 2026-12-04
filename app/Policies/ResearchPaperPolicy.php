<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Policies;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;
use Modules\LibrarySystem\Models\ResearchPaper;

final class ResearchPaperPolicy
{
    use HandlesAuthorization;

    public function before(AuthUser $authUser): ?bool
    {
        if ($authUser instanceof User && in_array($authUser->role, [
            UserRole::Developer,
            UserRole::SuperAdmin,
            UserRole::Admin,
            UserRole::Librarian,
        ], true)) {
            return true;
        }

        return null;
    }

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:ResearchPaper');
    }

    public function view(AuthUser $authUser, ResearchPaper $researchPaper): bool
    {
        return $authUser->can('View:ResearchPaper');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:ResearchPaper');
    }

    public function update(AuthUser $authUser, ResearchPaper $researchPaper): bool
    {
        return $authUser->can('Update:ResearchPaper');
    }

    public function delete(AuthUser $authUser, ResearchPaper $researchPaper): bool
    {
        return $authUser->can('Delete:ResearchPaper');
    }

    public function restore(AuthUser $authUser, ResearchPaper $researchPaper): bool
    {
        return $authUser->can('Restore:ResearchPaper');
    }

    public function forceDelete(AuthUser $authUser, ResearchPaper $researchPaper): bool
    {
        return $authUser->can('ForceDelete:ResearchPaper');
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('ForceDeleteAny:ResearchPaper');
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('RestoreAny:ResearchPaper');
    }

    public function replicate(AuthUser $authUser, ResearchPaper $researchPaper): bool
    {
        return $authUser->can('Replicate:ResearchPaper');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:ResearchPaper');
    }
}
