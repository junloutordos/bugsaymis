<?php

namespace Tests\Feature\StudentSignature\Concerns;

use App\Models\Student;
use Illuminate\Support\Facades\DB;

trait MakesStudentSignatureFixtures
{
    protected function makeSigStudent(array $attrs = []): Student
    {
        $id = DB::table('students')->insertGetId(array_merge([
            'pisaysystemID' => 'PSSIG'.random_int(100000, 999999),
            'lastname' => 'Dela Cruz',
            'firstname' => 'Juan',
            'status' => 'active',
            'student_email' => 'juan.sig@crc.pshs.edu.ph',
        ], $attrs));

        return Student::find($id);
    }

    /** data:image/png;base64 string for a GD image resource (resource is destroyed). */
    protected function dataUriFromGd(\GdImage $img): string
    {
        ob_start();
        imagepng($img);
        $png = ob_get_clean();
        imagedestroy($img);

        return 'data:image/png;base64,'.base64_encode($png);
    }

    /** A signature-like PNG: a thick diagonal stroke. $background = 'transparent' | 'white'. */
    protected function strokePng(string $background = 'transparent', int $w = 400, int $h = 160): string
    {
        $img = imagecreatetruecolor($w, $h);
        imagesavealpha($img, true);
        if ($background === 'white') {
            imagefill($img, 0, 0, imagecolorallocate($img, 255, 255, 255));
        } else {
            imagealphablending($img, false);
            imagefill($img, 0, 0, imagecolorallocatealpha($img, 0, 0, 0, 127));
            imagealphablending($img, true);
        }
        $ink = imagecolorallocate($img, 20, 20, 60);
        imagesetthickness($img, 4);
        imageline($img, 30, 120, 150, 40, $ink);
        imageline($img, 150, 40, 260, 110, $ink);
        imageline($img, 260, 110, 370, 50, $ink);

        return $this->dataUriFromGd($img);
    }
}
