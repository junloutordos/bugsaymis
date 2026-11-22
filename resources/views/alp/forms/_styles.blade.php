body { font-family: DejaVu Sans, sans-serif; font-size: 9.5pt; color: #000000; }
h1 { font-size: 12.5pt; margin: 8px 0 2px; text-align: center; letter-spacing: 0.3px; }
h2 { font-size: 10.5pt; margin: 12px 0 5px; color: #000000; }
h3 { font-size: 10pt; margin: 8px 0 3px; }
p { margin: 4px 0; line-height: 1.45; }
table { width: 100%; border-collapse: collapse; margin: 6px 0; }
table.bordered { box-shadow: none; }
table.bordered th, table.bordered td { border: 0.6px solid #000000; padding: 5px 6px; vertical-align: top; }
table.bordered th { color: #000000; font-weight: bold; text-align: left; }
table.bordered.compact th, table.bordered.compact td { padding: 3px 6px; }
table.plain td, table.plain th { border: none; padding: 2px 0; vertical-align: top; }

.form-header { text-align: center; margin-bottom: 12px; padding-bottom: 8px; }
.form-header .system { font-weight: bold; font-size: 10.5pt; letter-spacing: 0.3px; }
.form-header .campus { font-weight: bold; }
.form-header .program-line { margin-top: 1px; color: #000000; }
.form-header .period-line { margin-top: 3px; font-size: 9pt; color: #000000; font-weight: bold; }
.form-header .extra-line { margin-top: 1px; font-size: 9pt; }

.form-header.grid { margin-bottom: 0; padding-bottom: 0; line-height: 1.25; }
.form-header.grid .system, .form-header.grid .campus { font-size: 9.5pt; letter-spacing: 0; }
.form-header.grid .program-line, .form-header.grid .title-line, .form-header.grid .period-line { margin: 0; font-size: 9.5pt; font-weight: normal; }
/* Formatted text (AlpRichText): one paragraph rhythm for every controlled form. */
.rich { margin: 0; }
.rich p { margin: 0 0 5px; line-height: 1.4; }
.rich p:last-child, .rich li:last-child { margin-bottom: 0; }
.rich ul, .rich ol { margin: 0 0 5px 16px; padding: 0; }
.rich li { margin: 0 0 2px; line-height: 1.4; }
.rich.body-justify p, .rich.body-justify li { text-align: justify; }
/* Letters sit on a single-spaced line grid: paragraphs inside a section stay tight. */
.letter .rich p, .letter .rich li { margin: 0 0 2px; line-height: 1.25; }
.boxed .rich { min-height: 0; }

/* Single-spaced like the annotated official forms: 1 blank line = 1 text line. */
p.grid-line { margin: 0; line-height: 1.25; }
p.body-justify { margin: 0; line-height: 1.25; text-align: justify; }
.letter .blank-line { line-height: 1.25; }
.letter .sig-image-wrap { height: 32px; }
.letter .sig-img { max-height: 30px; }

.field-line { margin: 3px 0; }
.field-line .fill { border-bottom: 0.6px solid #000000; display: inline-block; min-width: 160px; padding: 0 4px; }
.section-label { font-style: italic; margin: 8px 0 2px; color: #000000; }
.article-heading { font-weight: bold; margin: 10px 0 2px; }
.article-heading-centered { text-align: center; border: 0.6px solid #000000; padding: 5px 8px; color: #000000; border-radius: 2px; }
.article-section { margin: 6px 0 8px 4px; }
.article-section .section-label { display: block; margin: 0 0 3px; }
.article-heading-centered { margin-top: 12px; margin-bottom: 4px; }
.boxed { border: 0.6px solid #000000; padding: 6px 8px; margin: 5px 0; min-height: 20px; }

.checklist { width: 100%; margin: 6px 0; }
.checklist td { border: none; padding: 2px 4px; vertical-align: top; font-size: 9pt; }
.chk { font-family: DejaVu Sans, sans-serif; margin-right: 4px; }

.note-block { margin: 8px 0; font-size: 8.5pt; color: #000000; }
.note-block .note-title { font-style: italic; margin-bottom: 3px; }

.sig-table td { border: none; padding: 8px 10px 4px; vertical-align: top; font-size: 9.5pt; }
.sig-action { font-weight: bold; }
.sig-name { font-weight: bold; letter-spacing: 0.2px; }
.blank-line { margin: 0; line-height: 1.45; }
.sig-role { font-size: 9.5pt; color: #000000; }
.sig-date { font-size: 9.5pt; margin-top: 3px; }
.sig-image-wrap { height: 46px; text-align: center; }
.sig-img { max-height: 42px; max-width: 150px; }

.form-footer { position: fixed; bottom: 0; width: 100%; padding-top: 3px; font-size: 7pt; color: #000000; text-align: left; display: flex; align-items: center; justify-content: space-between; }
.form-footer-inline { padding-top: 3px; font-size: 7pt; color: #000000; text-align: left; }
.page-break { page-break-before: always; }
ul { margin: 3px 0 3px 16px; }
strong.inline-label { font-weight: bold; }

/* Cover page: centered ALP lockup, program name mid-page, SY at the foot. Positions are from the page edge (A4). */
.cover-logo { position: absolute; top: 22mm; left: 0; width: 210mm; text-align: center; }
.cover-title { position: absolute; top: 160mm; left: 0; width: 210mm; text-align: center; color: #000000; }
.cover-title p { margin: 0; }
.cover-house { font-family: montserrat, sans-serif; font-size: 27pt; letter-spacing: 1px; line-height: 1.2; }
.cover-sub { font-family: Arial, Helvetica, sans-serif; font-size: 12.5pt; margin-top: 4mm !important; }
.cover-verify { position: absolute; top: 232mm; left: 45mm; width: 120mm; }
.cover-sy { position: absolute; top: 262mm; left: 0; width: 210mm; text-align: center; font-family: montserrat, sans-serif; font-size: 8.5pt; letter-spacing: 1px; color: #000000; }
.cover-footer { border-top: 0.6px solid #000000; padding-top: 3px; font-size: 7pt; color: #000000; text-align: left; }

/* Pagination hygiene: never strand a heading, split a table row, or break a signature block across sheets. */
h1, h2, h3, .article-heading, .section-label { page-break-after: avoid; }
table.bordered tr, .sig-table, .article-section { page-break-inside: avoid; }
table.bordered thead { display: table-header-group; }

/* Constitution (DSA-25): articles run on continuously; a long section may split across sheets. Article VI is kept with
   the signature block, which never splits. */
.constitution .article-section { page-break-inside: auto; }
.sig-keep { page-break-inside: avoid; }
