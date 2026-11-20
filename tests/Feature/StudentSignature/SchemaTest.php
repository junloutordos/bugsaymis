<?php

namespace Tests\Feature\StudentSignature;

use App\Models\StudentSignatureCredential;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_tables_have_expected_columns_and_credentials_student_id_is_unique(): void
    {
        $this->assertTrue(Schema::hasColumns('student_signature_credentials', [
            'id', 'student_id', 'pin_hash', 'signature_image_id', 'locked_at', 'credentials_changed_at', 'created_at', 'updated_at',
        ]));
        $this->assertTrue(Schema::hasColumns('student_signature_images', [
            'id', 'student_id', 's3_key', 'source', 'sha256', 'superseded_at', 'created_at',
        ]));
        $this->assertTrue(Schema::hasColumns('student_signature_events', [
            'id', 'student_id', 'action', 'meta', 'ip', 'user_agent', 'created_at',
        ]));

        StudentSignatureCredential::create(['student_id' => 501]);

        $this->expectException(QueryException::class);
        StudentSignatureCredential::create(['student_id' => 501]);
    }
}
