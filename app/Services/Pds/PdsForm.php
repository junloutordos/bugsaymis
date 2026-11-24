<?php

namespace App\Services\Pds;

/**
 * A PDS laid out for CS Form 212 (Revised 2026). One structure feeds every output:
 *  - cells: sheet => cell => text, for the Excel template
 *  - fields / tables / questions / declaration: formatted values for the HTML print + PDF
 */
final class PdsForm
{
    /**
     * @param  array<string,string>  $fields  formatted single values keyed like PdsTemplateMap::C1_FIELDS
     * @param  array<string,array{main:array,overflow:array}>  $tables  keys: children, education, eligibility, work, training, voluntary, other, references
     * @param  array<string,array{answer:?bool,details:?string,date:?string,status:?string}>  $questions
     * @param  array{government_id:string,id_no:string,date_place_issuance:string,photo_key:?string}  $declaration
     * @param  array<string,array<string,string>>  $cells
     * @param  list<string>  $usedSheets
     * @param  array|null  $signature  see PdsSigningService::signaturePayload()
     * @param  array<string,array>  $overflow  table key => rows beyond the main sheet's capacity
     * @param  array<string,array<string,bool>>  $checks  sheet => linked cell => ticked (the template's native checkboxes)
     */
    public function __construct(
        public readonly array $fields,
        public readonly array $tables,
        public readonly array $questions,
        public readonly array $declaration,
        public readonly array $cells,
        public readonly array $usedSheets,
        public readonly ?array $signature = null,
        public readonly array $overflow = [],
        public readonly array $checks = [],
    ) {}
}
