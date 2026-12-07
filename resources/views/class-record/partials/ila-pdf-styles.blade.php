*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

body {
  font-family: Arial, Helvetica, sans-serif;
  font-size: 8.5pt;
  color: #0f172a;
  background: #fff;
}

/* mPDF margins are 0 (header/footer images are full-bleed); this pads
   the actual content in from the left/right paper edge. */
.page-body { padding: 1mm 10mm 0; }

.ila-heading    { text-align: center; margin-bottom: 3mm; }
/* font-weight: bold (not a numeric weight) — mPDF's font substitution only
   reliably maps normal/bold, see wat-pdf-styles.blade.php. */
.ila-heading h1 { font-size: 13pt; font-weight: bold; letter-spacing: 1px; text-transform: uppercase; margin: 0 0 2mm; }
.ila-meta       { font-size: 8pt; }
.ila-meta td    { padding-right: 12mm; white-space: nowrap; }
.ila-meta td:last-child { padding-right: 0; }

.ila-legend { font-size: 7.5pt; color: #475569; margin: 2mm 0 4mm; }
.ila-legend .ila-mark { display: inline-block; min-width: 12px; padding: 1px 4px; border-radius: 3px; font-weight: bold; font-size: 7pt; margin-right: 2px; }

/* Widths set via width="%" on <th> — most reliable in mPDF (see
   wat-pdf-styles.blade.php). */
.ila-table {
  width: 100%;
  border-collapse: collapse;
  margin-bottom: 5mm;
}
.ila-table th {
  background: #f1f5f9;
  border: 1px solid #94a3b8;
  padding: 3px 2px;
  font-size: 7pt;
  text-align: center;
  white-space: nowrap;
}
.ila-table th.ila-th-name { text-align: left; padding-left: 6px; }
.ila-table td {
  border: 1px solid #94a3b8;
  padding: 3px 2px;
  font-size: 8pt;
  text-align: center;
}
.ila-table td.ila-td-num  { text-align: center; color: #94a3b8; }
.ila-table td.ila-td-name { text-align: left; padding-left: 6px; white-space: nowrap; font-weight: 600; }
.ila-table tr:nth-child(even) td { background: #f8fafc; }

.ila-mark-c  { color: #047857; font-weight: bold; }
.ila-mark-nc { color: #b91c1c; font-weight: bold; }
.ila-mark-none { color: #cbd5e1; }

.ila-th-total-c  { color: #047857; }
.ila-th-total-nc { color: #b91c1c; }
.ila-td-total-c  { color: #047857; font-weight: bold; }
.ila-td-total-nc { color: #b91c1c; font-weight: bold; }

.ila-block-title { font-size: 7.5pt; font-weight: bold; color: #334155; margin: 0 0 1.5mm; text-transform: uppercase; letter-spacing: 0.3px; }
/* Applied directly per-block (chunkIdx > 0) rather than via an adjacent-
   sibling selector (`.ila-block + .ila-block`) — mPDF's CSS engine doesn't
   reliably apply page-break-before through sibling combinators; verified
   empirically both chunks rendered on the same page with that selector. */
.ila-block-break { page-break-before: always; }

/* Activity Details — date/title list under the matrix (SWR-2026-0020), two
   side-by-side columns like the class record footer's activity legend. */
.ila-activities { width: 100%; margin-bottom: 2mm; }
.ila-activities-col { width: 50%; vertical-align: top; padding-right: 6mm; }
.ila-activities-table { width: 100%; border-collapse: collapse; font-size: 7.5pt; }
.ila-activities-table th { text-align: left; font-weight: bold; border-bottom: 1px solid #94a3b8; padding: 1px 4px 1px 0; }
.ila-activities-table td { padding: 1px 4px 1px 0; }

/* Signatories — 4-column layout (Prepared/Monitored/Reviewed/Approved),
   adapted from the WAT PDF export's 3-column signatories
   (wat-pdf-styles.blade.php) with an added "Monitored by" (HR Coordinator)
   column ahead of "Reviewed by". */
.ila-signatories { width: 100%; margin-top: 10mm; }
.ila-signatory   { width: 25%; text-align: left; vertical-align: top; padding: 0 6mm; }
.ila-signatory-caption { font-size: 7.5pt; color: #334155; margin-bottom: 3mm; }
.ila-signature-line { height: 11mm; border-bottom: 1px solid #0f172a; }
.ila-signatory-name {
  font-size: 8.5pt; font-weight: bold; letter-spacing: 0.3px;
  margin-top: 2px;
}
.ila-signatory-position { font-size: 7pt; color: #475569; margin-top: 3px; }
.ila-signatory-signed { font-size: 7pt; color: #475569; margin-top: 2px; }
