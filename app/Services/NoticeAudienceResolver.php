<?php

namespace App\Services;

use App\Models\Student;
use App\Models\StudentAttendance\ParentContact;
use App\Models\User;
use Illuminate\Support\Collection;

class NoticeAudienceResolver
{
    /**
     * @return array{users: Collection<int, User>, students: Collection<int, Student>, parents: Collection<int, ParentContact>}
     */
    public function resolve(string $audience): array
    {
        return match ($audience) {
            'employees' => [
                'users'    => $this->employees(),
                'students' => collect(),
                'parents'  => collect(),
            ],
            'students' => [
                'users'    => collect(),
                'students' => $this->students(),
                'parents'  => collect(),
            ],
            'parents' => [
                'users'    => collect(),
                'students' => collect(),
                'parents'  => $this->parents(),
            ],
            'all' => [
                'users'    => $this->employees(),
                'students' => $this->students(),
                'parents'  => $this->parents(),
            ],
            default => [
                'users' => collect(), 'students' => collect(), 'parents' => collect(),
            ],
        };
    }

    /** Head-counts per audience group, without hydrating every model. @return array{employees:int,students:int,parents:int} */
    public function counts(): array
    {
        return [
            'employees' => User::employees()->where('status', '<>', 'inactive')->count(),
            'students'  => Student::where(fn ($q) => $q->whereHas('credential')->orWhereHas('deviceToken'))->count(),
            'parents'   => ParentContact::where('status', 'active')->count(),
        ];
    }

    private function employees(): Collection
    {
        return User::employees()->where('status', '<>', 'inactive')->get();
    }

    private function students(): Collection
    {
        // Only students who actually use AtlasGo can receive anything (no other
        // delivery channel exists): email+password students have a credential
        // row, Google-login students are recognised by their registered device token.
        return Student::where(fn ($q) => $q->whereHas('credential')->orWhereHas('deviceToken'))->get();
    }

    private function parents(): Collection
    {
        return ParentContact::where('status', 'active')->get();
    }
}
