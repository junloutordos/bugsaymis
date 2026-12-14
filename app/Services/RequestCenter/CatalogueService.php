<?php

namespace App\Services\RequestCenter;

use App\Models\RequestCenter\DocumentType;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Saves a requestable document and its workflow. Requests already filed keep their own copy. */
class CatalogueService
{
    private const FIELDS = ['code', 'name', 'description', 'audiences', 'fee', 'fee_unit', 'arta_class', 'processing_days', 'release_mode', 'requirements', 'is_active'];

    public function save(?DocumentType $type, array $data, array $steps, User $user): DocumentType
    {
        $data = array_intersect_key($data, array_flip(self::FIELDS));
        $data['release_mode'] ??= 'manual';

        if ($data['release_mode'] !== 'manual') {
            $this->refuse('release_mode', 'Digital release is not available yet.');
        }
        $limit = DocumentType::CLASS_LIMITS[$data['arta_class']] ?? null;
        if (! $limit || $data['processing_days'] < 1 || $data['processing_days'] > $limit) {
            $this->refuse('processing_days', "Processing days must be from 1 to {$limit} for this ARTA class.");
        }
        $kinds = array_column($steps, 'kind');
        if (count(array_keys($kinds, 'release', true)) !== 1 || end($kinds) !== 'release') {
            $this->refuse('steps', 'The workflow must end with one Release step.');
        }

        // Payment is asked once per request, so a flow holds one of each step, order first.
        $order = array_keys($kinds, 'order_of_payment', true);
        $pay = array_keys($kinds, 'payment', true);
        if (count($order) > 1 || count($pay) > 1 || ($order && $pay && $order[0] > $pay[0])) {
            $this->refuse('steps', 'Use at most one Order of payment and one Payment step, with the order first.');
        }

        return DB::transaction(function () use ($type, $data, $steps, $user) {
            $old = $type?->load('steps')->toArray();
            $type ? $type->update($data) : $type = DocumentType::create($data + ['defaults' => null]);

            $type->steps()->delete();
            foreach (array_values($steps) as $i => $step) {
                $type->steps()->create([
                    'position' => $i + 1, 'name' => $step['name'], 'kind' => $step['kind'],
                    'role_name' => $step['role_name'] ?? null, 'user_id' => $step['user_id'] ?? null,
                    'target_minutes' => $step['target_minutes'] ?? 5,
                ]);
            }

            AuditLogger::log([
                'user_id' => $user->id, 'action' => 'request_center.catalogue_saved',
                'auditable_type' => DocumentType::class, 'auditable_id' => $type->id,
                'old_values' => $old, 'new_values' => $type->load('steps')->toArray(),
            ]);

            return $type;
        });
    }

    private function refuse(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
