<?php

namespace App\Services\Policy;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Who has and has not accepted the published documents, with their optional choices. */
class PolicyReport
{
    public function __construct(private PolicyService $policies) {}

    /** @return Collection<int, array{name:string, identifier:string, minor:bool, done:bool, accepted_at:?string, choices:array<string,bool>}> */
    public function rows(string $audience): Collection
    {
        $people = $audience === 'student' ? $this->students() : $this->employees();
        $published = $this->policies->published();

        $accepted = DB::table('policy_acceptances as a')
            ->join('policy_versions as v', 'v.id', '=', 'a.policy_version_id')
            ->where('a.subject_type', $audience)
            ->get(['a.subject_key', 'a.accepted_at', 'v.document_key', 'v.version'])
            ->groupBy('subject_key');

        $consents = DB::table('policy_consents')
            ->where('subject_type', $audience)
            ->orderBy('id')
            ->get(['subject_key', 'purpose', 'granted'])
            ->groupBy('subject_key');

        return $people->map(function (array $person) use ($published, $accepted, $consents) {
            $notice = $person['minor'] && isset($published['student_notice']) ? 'student_notice' : 'privacy_notice';
            $needed = array_filter([$notice, 'terms_of_use'], fn ($key) => isset($published[$key]));
            $mine = collect($accepted[$person['key']] ?? []);

            $done = $needed && collect($needed)->every(
                fn ($key) => $mine->where('document_key', $key)->max('version') >= $published[$key]['since']
            );

            return [
                'name' => $person['name'],
                'identifier' => $person['identifier'],
                'minor' => $person['minor'],
                'done' => (bool) $done,
                'accepted_at' => $mine->max('accepted_at'),
                'choices' => collect($consents[$person['key']] ?? [])->pluck('granted', 'purpose')->map(fn ($g) => (bool) $g)->all(),
            ];
        });
    }

    private function employees(): Collection
    {
        return User::employees()->where('status', '<>', 'inactive')->orderBy('name')->get(['id', 'name', 'email'])
            ->map(fn (User $u) => ['key' => (string) $u->id, 'name' => $u->name, 'identifier' => $u->email, 'minor' => false])
            ->toBase();
    }

    private function students(): Collection
    {
        return DB::table('students')->where('status', 'Enrolled')->whereNotNull('pisaysystemID')
            ->orderBy('lastname')->orderBy('firstname')
            ->get(['pisaysystemID', 'lastname', 'firstname', 'birthday'])
            ->map(fn ($s) => [
                'key' => (string) $s->pisaysystemID,
                'name' => trim($s->lastname.', '.$s->firstname, ', '),
                'identifier' => (string) $s->pisaysystemID,
                'minor' => PolicySubject::minorFromBirthday($s->birthday),
            ]);
    }
}
