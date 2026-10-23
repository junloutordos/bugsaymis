<?php

namespace Tests\Unit;

use App\Models\User;
use App\Services\PersonNameFormatter;
use PHPUnit\Framework\TestCase;

/**
 * Pre-/post-nominal titles keep the case the user typed ("Dr.", "PhD", "CESO III"); only the base name is uppercased.
 * The render checks are source scans so a stray `uppercase` on a title-bearing name cannot creep back in.
 */
class NominalTitleCaseTest extends TestCase
{
    private function root(string $path = ''): string
    {
        return dirname(__DIR__, 2).'/'.$path;
    }

    public function test_titles_are_appended_exactly_as_typed_to_an_uppercased_base_name(): void
    {
        $user = new User(['name' => 'Fernando, Michelle B.', 'prenominal_title' => 'Engr.', 'postnominal_title' => 'PhD, CESO III']);

        $this->assertSame('Engr. MICHELLE B. FERNANDO, PhD, CESO III', (new PersonNameFormatter())->withTitles($user, 'MICHELLE B. FERNANDO'));
    }

    public function test_titles_are_never_trimmed_to_a_different_case(): void
    {
        $user = new User(['name' => 'Cruz, Juan', 'prenominal_title' => 'Dr.', 'postnominal_title' => 'Ph.D.']);

        $name = (new PersonNameFormatter())->withTitles($user, 'JUAN CRUZ');

        $this->assertSame('Dr. JUAN CRUZ, Ph.D.', $name);
    }

    public function test_no_php_code_uppercases_the_result_of_formal_or_with_titles(): void
    {
        $offenders = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root('app'), \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            if (preg_match('/(mb_)?strtoupper\([^;\r\n]*->(formal|withTitles)\(/', file_get_contents($file->getPathname()))) {
                $offenders[] = str_replace($this->root(), '', $file->getPathname());
            }
        }

        $this->assertSame([], $offenders, 'Uppercase only the base name; titles keep the user\'s case.');
    }

    /** @return array<string, array{0:string, 1:string}> view => name-class selector pattern */
    public static function nameClassRules(): array
    {
        return [
            'scm packet signatures' => ['resources/views/scm/packet.blade.php', '/\.signame\s*\{[^}]*\}/'],
            'scm summary signatures' => ['resources/views/scm/summary-report.blade.php', '/\.signame\s*\{[^}]*\}/'],
            'ila summary signatures' => ['resources/views/class-record/ila-summary-pdf.blade.php', '/\.sig \.name\s*\{[^}]*\}/'],
        ];
    }

    /** @dataProvider nameClassRules */
    public function test_signature_name_classes_do_not_force_uppercase(string $view, string $pattern): void
    {
        $this->assertSame(1, preg_match($pattern, file_get_contents($this->root($view)), $m), "$view: name rule not found");
        $this->assertStringNotContainsString('text-transform', $m[0], "$view forces the case of signature names");
    }

    public function test_title_bearing_names_are_not_uppercased_in_the_views_that_print_them(): void
    {
        $facultyLoad = file_get_contents($this->root('resources/js/Pages/FacultyLoading/Print.vue'));
        $this->assertDoesNotMatchRegularExpression('/(faculty|auh|cid_chief|director)\??\.name\??\.toUpperCase\(\)/', $facultyLoad);

        $ipcr = file_get_contents($this->root('resources/views/ipcr-v1/pdf.blade.php'));
        $this->assertDoesNotMatchRegularExpression('/class="uppercase">\{\{\s*\$(employeeName|supervisorName|ocdUserName)|class="uppercase">\{\{\s*\$session->conducted_by_name/', $ipcr);
    }
}
