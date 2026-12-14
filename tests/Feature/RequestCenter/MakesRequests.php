<?php

namespace Tests\Feature\RequestCenter;

use App\Models\Permission;
use App\Models\Role;
use App\Models\RequestCenter\DocumentType;
use App\Models\RequestCenter\RecordRequest;
use App\Models\User;
use App\Services\RequestCenter\RequestService;

trait MakesRequests
{
    private array $staff = [];

    private function staff(string $role): User
    {
        return $this->staff[$role] ??= tap(User::factory()->create(), function (User $u) use ($role) {
            // Mirrors the seed migration, which only reaches roles that already exist when it runs.
            $record = Role::firstOrCreate(['name' => $role]);
            $names = array_merge(
                ['request-center.file'],
                in_array($role, ['Registrar', 'Guidance', 'Records', 'Accountant', 'Cashier'], true) ? ['request-center.process'] : [],
                $role === 'Registrar' ? ['request-center.manage'] : [],
                in_array($role, ['Registrar', 'OCD'], true) ? ['request-center.reports'] : [],
            );
            $record->permissions()->syncWithoutDetaching(Permission::whereIn('name', $names)->pluck('id'));
            $u->roles()->attach($record->id);
        });
    }

    private function service(): RequestService
    {
        return app(RequestService::class);
    }

    private function pdf(string $key): array
    {
        return ['key' => $key, 'name' => "$key.pdf", 'data_uri' => 'data:application/pdf;base64,'.base64_encode("%PDF-1.4\n% $key")];
    }

    private function typeId(string $code): int
    {
        return DocumentType::where('code', $code)->value('id');
    }

    /** @return array{0:RecordRequest,1:string} */
    private function fileRequest(array $codes, array $data = [], ?array $attachments = null): array
    {
        return $this->service()->file(
            $data + ['series' => 'A', 'requester_kind' => 'self', 'requester_name' => 'Maria Santos', 'scholar_name' => 'Maria Santos', 'email' => 'maria@example.com', 'purpose' => 'Scholarship'],
            array_map(fn ($c) => $this->typeId($c), $codes),
            $attachments ?? [$this->pdf('valid_id'), $this->pdf('clearance')],
            null,
        );
    }

    private function received(array $codes): RecordRequest
    {
        [$request] = $this->fileRequest($codes);
        // The office of the first document receives it (Guidance for Good Moral).
        $office = $this->staff($request->items->first()->steps->first()->role_name);
        foreach ($request->attachments as $a) {
            $this->service()->verify($a, $office);
        }
        $this->service()->receive($request, $office);

        return $request->fresh();
    }

    /** Completes the current step of the given document. */
    private function complete(RecordRequest $request, string $code, string $role, array $input = []): void
    {
        $item = $request->items()->where('document_type_id', $this->typeId($code))->firstOrFail();
        $this->service()->completeStep($item->currentStep(), $this->staff($role), $input);
    }
}
