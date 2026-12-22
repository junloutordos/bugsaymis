<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        // Excel exports with their own value binder install it for the whole process and leave it there,
        // so a later test would write its formulas as plain text.
        Cell::setValueBinder(new DefaultValueBinder());
    }
}
