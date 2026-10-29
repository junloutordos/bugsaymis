<?php

namespace App\Services\DocumentTracking;

use App\Models\Document;
use App\Models\DocumentAttachment;
use App\Models\DocumentRoutingSlip;
use App\Models\User;
use App\Services\GoogleDriveService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PSHS-00-F-RMU-01 Routing Slip: printable blank form, recording of the hand-written
 * slip (actions / instructions / due date + scans), and the merged "Routing Packet" PDF
 * (original scan + slip scans) that recipients receive.
 */
class RoutingSlipService
{
    public const ACTIONS = [
        'Action', 'Approval', 'Comment', 'Discuss with me', 'Endorsement', 'File',
        'Give Status', 'Handle', 'Information', 'Initial / Clearance', 'Note & File',
        'Note & Return', 'Prepare Draft / Reply', 'Review',
    ];

    public const MAX_SCANS      = 6;
    public const MAX_SCAN_BYTES = 8 * 1024 * 1024;

    public function __construct(private GoogleDriveService $drive) {}

    private function folder(): ?string
    {
        return $this->drive->ensureDatedFolder(config('services.google_drive.dts_folder_id'));
    }

    public function latestSlip(Document $document): ?DocumentRoutingSlip
    {
        return $document->routingSlips()->reorder('id', 'desc')->first();
    }

    public function latestSlipHasScan(Document $document): bool
    {
        $slip = $this->latestSlip($document);
        return $slip && $slip->attachments()->exists();
    }

    public function latestSlipHasAnnotations(Document $document): bool
    {
        return (bool) $this->latestSlip($document)?->hasAnnotations();
    }

    /**
     * Email subject for a dispatched document, taken from what Records ticked on the routing slip:
     * "FOR ACTION - <document subject>", "FOR REVIEW, COMMENT - <document subject>". Falls back to FOR ACTION.
     */
    public function dispatchSubject(Document $document): string
    {
        $actions = $this->latestSlip($document)?->actions ?? [];
        $label   = $actions ? 'FOR ' . mb_strtoupper(implode(', ', $actions)) : 'FOR ACTION';

        return $label . ' - ' . \Illuminate\Support\Str::limit(trim(preg_replace('/\s+/', ' ', (string) $document->subject)), 120);
    }

    /** Default instruction text for recipients, built from the latest slip. */
    public function instructionText(Document $document): ?string
    {
        $slip = $this->latestSlip($document);
        if (! $slip) {
            return null;
        }
        $parts = [];
        if (! empty($slip->actions)) {
            $parts[] = 'OCD action: ' . implode(', ', $slip->actions) . '.';
        }
        if (filled($slip->instructions)) {
            $parts[] = trim($slip->instructions);
        }
        return $parts ? implode(' ', $parts) : null;
    }

    /**
     * Validate + decode one base64 data-URI scan. Only real PDF/JPEG/PNG bytes are accepted.
     *
     * @return array{0: string, 1: string, 2: string} [bytes, mime, ext]
     */
    public function decodeScan(string $dataUri, string $field = 'scans'): array
    {
        $raw = base64_decode(preg_replace('/^data:[^;]+;base64,/', '', $dataUri), true);
        if ($raw === false || $raw === '') {
            throw ValidationException::withMessages([$field => 'Scan could not be read.']);
        }
        if (strlen($raw) > self::MAX_SCAN_BYTES) {
            throw ValidationException::withMessages([$field => 'Each scan must be 8 MB or smaller.']);
        }
        if (str_starts_with($raw, '%PDF')) {
            return [$raw, 'application/pdf', 'pdf'];
        }
        if (str_starts_with($raw, "\xFF\xD8\xFF")) {
            return [$raw, 'image/jpeg', 'jpg'];
        }
        if (str_starts_with($raw, "\x89PNG\r\n\x1a\n")) {
            return [$raw, 'image/png', 'png'];
        }
        throw ValidationException::withMessages([$field => 'Scans must be PDF, JPG or PNG files.']);
    }

    /**
     * Upload the signed, hand-annotated slip (OCD at review, or Records re-scanning at dispatch).
     * Scans only: the actions / instructions are typed in later by Records (see encode()). Scans are
     * appended to the document's current slip so they stay in the Routing Packet.
     *
     * With 'replace' the earlier scans are swapped for the new ones (to correct a wrong or unreadable upload).
     *
     * @param array{scans: array, replace?: bool} $data
     */
    public function record(Document $document, User $user, array $data): DocumentRoutingSlip
    {
        $scans    = $data['scans'] ?? [];
        $replace  = ! empty($data['replace']);
        $slip     = $this->latestSlip($document);
        $existing = ($slip && ! $replace) ? $slip->attachments()->count() : 0;
        if (count($scans) < 1 || $existing + count($scans) > self::MAX_SCANS) {
            throw ValidationException::withMessages(['scans' => 'Upload 1 to ' . self::MAX_SCANS . ' scans of the signed routing slip in total.']);
        }

        // Decode everything before touching Drive or the DB.
        $decoded = [];
        foreach ($scans as $i => $scan) {
            [$bytes, $mime, $ext] = $this->decodeScan($scan['base64'] ?? '', "scans.$i");
            $name = trim(preg_replace('/[^\w.\- ]+/u', '_', $scan['filename'] ?? '')) ?: "routing-slip-" . ($existing + $i + 1) . ".$ext";
            $decoded[] = [$bytes, $mime, $name];
        }

        $uploaded = [];
        foreach ($decoded as [$bytes, $mime, $name]) {
            $res        = $this->drive->uploadRaw($bytes, $document->tracking_no . '_slip_' . $name, $mime, $this->folder(), public: false);
            $uploaded[] = [$res, $bytes, $mime, $name];
        }

        $replaced = collect();
        $slip = DB::transaction(function () use ($document, $user, $slip, $uploaded, $replace, &$replaced) {
            if ($slip && $replace) {
                $replaced = $slip->attachments()->get();
                $slip->attachments()->delete();
                $slip->update(['recorded_by' => $user->id]);
            }
            $slip ??= DocumentRoutingSlip::create([
                'document_id' => $document->id,
                'recorded_by' => $user->id,
            ]);
            foreach ($uploaded as [$res, $bytes, $mime, $name]) {
                DocumentAttachment::create([
                    'document_id'     => $document->id,
                    'file_name'       => $name,
                    'mime_type'       => $mime,
                    'kind'            => 'routing_slip',
                    'routing_slip_id' => $slip->id,
                    'file_size'       => strlen($bytes),
                    'gdrive_file_id'  => $res['file_id'],
                    'gdrive_link'     => $res['link'],
                    'uploaded_by'     => $user->id,
                ]);
            }
            return $slip;
        });

        // The replaced scans are gone from the record; tidy the Drive copies afterwards (best effort).
        foreach ($replaced as $old) {
            try { $old->gdrive_file_id && $this->drive->delete($old->gdrive_file_id); } catch (\Throwable) {}
        }

        return $slip;
    }

    /**
     * Records types what the OCD wrote on the scanned slip. Updates the current slip in place
     * (its scans stay attached); it is locked once Records dispatches.
     *
     * @param array{actions?: array, instructions?: ?string, due_date?: ?string} $data
     */
    public function encode(Document $document, User $user, array $data): DocumentRoutingSlip
    {
        $slip = $this->latestSlip($document);
        if (! $slip || ! $slip->attachments()->exists()) {
            throw ValidationException::withMessages(['scans' => 'The OCD must upload the signed routing slip scan first.']);
        }

        $actions = array_values(array_intersect(self::ACTIONS, $data['actions'] ?? []));
        if (! $actions && ! filled($data['instructions'] ?? null)) {
            throw ValidationException::withMessages(['actions' => 'Tick at least one action or write instructions.']);
        }

        $slip->update([
            'actions'      => $actions,
            'instructions' => $data['instructions'] ?? null,
            'due_date'     => $data['due_date'] ?? null,
            'encoded_by'   => $user->id,
            'encoded_at'   => now(),
        ]);

        return $slip;
    }

    // ── Routing Packet (original scan + slip scans → one PDF) ─────────────────

    /**
     * Rebuild the merged packet. Never throws: returns ['ok' => bool, 'error' => ?string].
     */
    public function buildPacket(Document $document, User $user): array
    {
        try {
            $slip    = $this->latestSlip($document);
            $sources = $document->attachments()->where('kind', 'scan')->orderBy('id')->get();
            if ($slip) {
                $sources = $sources->concat($slip->attachments()->orderBy('id')->get());
            }
            $sources = $sources->filter(fn($a) => $a->gdrive_file_id)->values();
            if ($sources->isEmpty()) {
                return ['ok' => false, 'error' => 'No scans to merge.'];
            }

            $files = [];
            foreach ($sources as $att) {
                $files[] = ['bytes' => $this->drive->download($att->gdrive_file_id)['content'], 'name' => $att->file_name];
            }

            $merged = $this->mergeToPdf($files, $document->tracking_no);

            $res = $this->drive->uploadRaw($merged, $document->tracking_no . '_routing_packet.pdf', 'application/pdf', $this->folder(), public: false);

            $old = $document->attachments()->where('kind', 'packet')->get();
            DocumentAttachment::create([
                'document_id'    => $document->id,
                'file_name'      => $document->tracking_no . ' Routing Packet.pdf',
                'mime_type'      => 'application/pdf',
                'kind'           => 'packet',
                'file_size'      => strlen($merged),
                'gdrive_file_id' => $res['file_id'],
                'gdrive_link'    => $res['link'],
                'uploaded_by'    => $user->id,
            ]);
            foreach ($old as $o) {
                try { $o->gdrive_file_id && $this->drive->delete($o->gdrive_file_id); } catch (\Throwable) {}
                $o->delete();
            }

            return ['ok' => true, 'error' => null];
        } catch (\Throwable $e) {
            logger()->warning('DTS routing packet merge failed', ['document' => $document->id, 'error' => $e->getMessage()]);
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * @param array<int, array{bytes: string, name: string}> $files PDF / JPG / PNG bytes, in order
     */
    public function mergeToPdf(array $files, string $title = 'Routing Packet'): string
    {
        $pdf = new \setasign\Fpdi\Tcpdf\Fpdi('P', 'mm', 'A4', true, 'UTF-8', false);
        $pdf->SetTitle($title);
        $pdf->SetPrintHeader(false);
        $pdf->SetPrintFooter(false);
        $pdf->SetAutoPageBreak(false);
        $pdf->SetMargins(0, 0, 0);

        $tmps = [];
        try {
            foreach ($files as $f) {
                $bytes = $f['bytes'];
                if (str_starts_with($bytes, '%PDF')) {
                    $tmp = tempnam(sys_get_temp_dir(), 'dts_pk_');
                    $tmps[] = $tmp;
                    file_put_contents($tmp, $bytes);
                    $pages = $pdf->setSourceFile($tmp);
                    for ($p = 1; $p <= $pages; $p++) {
                        $tpl  = $pdf->importPage($p);
                        $size = $pdf->getTemplateSize($tpl);
                        $pdf->AddPage($size['width'] > $size['height'] ? 'L' : 'P', [$size['width'], $size['height']]);
                        $pdf->useTemplate($tpl);
                    }
                    continue;
                }

                $info = @getimagesizefromstring($bytes);
                if (! $info) {
                    throw new \RuntimeException("Unreadable scan: {$f['name']}");
                }
                [$w, $h] = $info;
                $landscape = $w > $h;
                $pageW     = $landscape ? 297 : 210;
                $pageH     = $landscape ? 210 : 297;
                $scale     = min($pageW / $w, $pageH / $h);
                $drawW     = $w * $scale;
                $drawH     = $h * $scale;
                $pdf->AddPage($landscape ? 'L' : 'P', [$pageW, $pageH]);
                $pdf->Image('@' . $bytes, ($pageW - $drawW) / 2, ($pageH - $drawH) / 2, $drawW, $drawH);
            }

            return $pdf->Output('', 'S');
        } finally {
            foreach ($tmps as $t) {
                @unlink($t);
            }
        }
    }

    // ── Printable form (PSHS-00-F-RMU-01 Ver02 Rev1) ─────────────────────────
    //
    // One slip with the official form's wording and row order, drawn with TCPDF in a roomier
    // layout: generous padding, bold header/footer, hairline inner rules, dotted leaders on the
    // write-in rows and faint guide lines in the instructions column. Date, Campus and Subject
    // are pre-filled; everything the OCD decides (For/To, actions, instructions, due date, From)
    // is left blank.

    private const PAD    = 12.0;                                // inner padding from the border, pt
    private const MARGIN = 12.0;                                // blank page margin around the slip, pt
    private const W      = 300.0;                               // slip width, pt
    private const SPLIT  = 168.0;                               // x of the Subject | Other-instructions divider
    // Horizontal rules, relative to the slip's top edge (pt)
    private const R_HEAD = 66.0;   // header block bottom
    private const R_DATE = 92.0;   // Date row bottom
    private const R_FOR  = 118.0;  // For/To row bottom
    private const R_BODY = 460.0;  // Subject / actions / instructions block bottom
    private const R_DUE  = 490.0;  // Due Date row bottom
    private const R_FROM = 520.0;  // From row bottom
    private const H      = 544.0;  // slip height (footer bottom)
    private const INK    = [24, 28, 38];
    private const MUTED  = [96, 104, 118];
    private const GUIDE  = [214, 218, 224];

    public function renderFormPdf(Document $document): string
    {
        $pw = self::W + 2 * self::MARGIN;
        $ph = self::H + 2 * self::MARGIN;

        $pdf = new \TCPDF('P', 'pt', [$pw, $ph], true, 'UTF-8', false);
        $pdf->SetCreator('Atlas');
        $pdf->SetTitle('Routing Slip — ' . $document->tracking_no);
        $pdf->SetPrintHeader(false);
        $pdf->SetPrintFooter(false);
        $pdf->SetAutoPageBreak(false);
        $pdf->SetMargins(0, 0, 0);
        $pdf->SetCellPadding(0);
        $pdf->AddPage();

        $x0  = self::MARGIN;
        $y0  = self::MARGIN;
        $x1  = $x0 + self::W;
        $pad = self::PAD;
        $ink = self::INK;

        // ── Rules: firm outer border, lighter inner rules ──
        $pdf->SetDrawColor(...$ink);
        $pdf->SetLineWidth(1.1);
        $pdf->Rect($x0, $y0, self::W, self::H);
        $pdf->SetLineWidth(0.6);
        foreach ([self::R_HEAD, self::R_DATE, self::R_FOR, self::R_BODY, self::R_DUE, self::R_FROM] as $r) {
            $pdf->Line($x0, $y0 + $r, $x1, $y0 + $r);
        }
        $pdf->Line($x0 + self::SPLIT, $y0 + self::R_FOR, $x0 + self::SPLIT, $y0 + self::R_BODY);

        $pdf->SetTextColor(...$ink);

        // ── Header (bold) ──
        $pdf->SetFont('freesans', 'B', 10);
        $this->centered($pdf, $x0, $y0 + 11, self::W, 'PHILIPPINE SCIENCE HIGH SCHOOL');
        $this->centered($pdf, $x0, $y0 + 25, self::W, 'CAMPUS: Caraga Region');
        $pdf->SetFont('freesans', 'B', 11);
        $pdf->setFontSpacing(1.4);
        $this->centered($pdf, $x0, $y0 + 44, self::W, 'ROUTING SLIP');
        $pdf->setFontSpacing(0);

        // ── Date / For-To rows ──
        $pdf->SetFont('freesans', '', 9.5);
        $this->row($pdf, $x0 + $pad, $y0 + self::R_HEAD, self::R_DATE - self::R_HEAD, 'Date:', now()->timezone('Asia/Manila')->format('F j, Y'));
        $this->row($pdf, $x0 + $pad, $y0 + self::R_DATE, self::R_FOR - self::R_DATE, 'For/ To:');
        $this->leader($pdf, $x0 + $pad + $pdf->GetStringWidth('For/ To: ') + 4, $y0 + self::R_FOR - 8, $x1 - $pad);

        // ── Subject block: pre-filled subject, then the 14 actions ──
        $top    = $y0 + self::R_FOR;
        $innerW = self::SPLIT - 2 * $pad;
        $pdf->SetFont('freesans', '', 9.5);
        $this->put($pdf, $x0 + $pad, $top + $pad, 'Subject:');
        $labelW = $pdf->GetStringWidth('Subject: ');
        $pdf->SetFont('freesans', 'B', 8);
        $this->put($pdf, $x0 + $pad + $labelW + 2, $top + $pad + 1.2, $document->tracking_no);

        $pdf->SetFont('freesans', 'B', 8.5);
        $subject = trim(preg_replace('/\s+/', ' ', (string) $document->subject));
        foreach ($this->wrapLines($pdf, $subject, $innerW, 3) as $i => $line) {
            $this->put($pdf, $x0 + $pad, $top + $pad + 14 + $i * 12, $line);
        }

        $pdf->SetFont('freesans', '', 9.5);
        $pdf->SetLineWidth(0.6);
        $listTop = $top + $pad + 58;
        foreach (self::ACTIONS as $i => $action) {
            $ty = $listTop + $i * 19;
            $pdf->Line($x0 + $pad, $ty + 9.4, $x0 + $pad + 13, $ty + 9.4);   // tick line
            $this->put($pdf, $x0 + $pad + 20, $ty, $action);
        }

        // ── Other instructions: caption + faint guide lines to write on ──
        $ix = $x0 + self::SPLIT + $pad;
        $pdf->SetFont('freesans', '', 8.5);
        $pdf->SetTextColor(...self::MUTED);
        $pdf->SetXY($ix, $top + $pad);
        $pdf->MultiCell(self::W - self::SPLIT - 2 * $pad, 11, 'Other instructions (please specify)', 0, 'L');
        $pdf->SetTextColor(...$ink);
        $pdf->SetDrawColor(...self::GUIDE);
        $pdf->SetLineWidth(0.4);
        for ($gy = $top + $pad + 56; $gy < $y0 + self::R_BODY - 10; $gy += 22) {
            $pdf->Line($ix, $gy, $x1 - $pad, $gy);
        }
        $pdf->SetDrawColor(...$ink);

        // ── Due Date / From ──
        $pdf->SetFont('freesans', '', 9.5);
        $this->row($pdf, $x0 + $pad, $y0 + self::R_BODY, self::R_DUE - self::R_BODY, 'Due Date:');
        $this->leader($pdf, $x0 + $pad + $pdf->GetStringWidth('Due Date: ') + 4, $y0 + self::R_DUE - 9, $x1 - $pad);
        $this->row($pdf, $x0 + $pad, $y0 + self::R_DUE, self::R_FROM - self::R_DUE, 'From:');
        $this->leader($pdf, $x0 + $pad + $pdf->GetStringWidth('From: ') + 4, $y0 + self::R_FROM - 9, $x1 - $pad);

        // ── Footer (bold) ──
        $pdf->SetFont('freesans', 'B', 8);
        $this->row($pdf, $x0 + $pad, $y0 + self::R_FROM, self::H - self::R_FROM, 'PSHS-00-F-RMU-01-Ver02-Rev1-10/18/20');

        return $pdf->Output('', 'S');
    }

    /** Dotted writing leader. */
    private function leader(\TCPDF $pdf, float $x1, float $y, float $x2): void
    {
        $pdf->SetDrawColor(...self::GUIDE);
        $pdf->SetLineStyle(['width' => 0.5, 'dash' => '1,2', 'color' => self::GUIDE]);
        $pdf->Line($x1, $y, $x2, $y);
        $pdf->SetLineStyle(['width' => 0.6, 'dash' => 0, 'color' => self::INK]);
        $pdf->SetDrawColor(...self::INK);
    }

    /** Word-wrap text into at most $max lines of the given width; the last line is ellipsised if text remains. */
    private function wrapLines(\TCPDF $pdf, string $text, float $width, int $max): array
    {
        $words = $text === '' ? [] : explode(' ', $text);
        $lines = [];
        while ($words && count($lines) < $max) {
            if (count($lines) === $max - 1) {
                $lines[] = $this->fit($pdf, implode(' ', $words), $width);
                break;
            }
            $line = '';
            while ($words && $pdf->GetStringWidth(trim($line . ' ' . $words[0])) <= $width) {
                $line .= ' ' . array_shift($words);
            }
            if (trim($line) === '') {            // a single word wider than the cell
                $line = array_shift($words);
            }
            $lines[] = trim($line);
        }
        return $lines;
    }

    /** A label (and optional value) vertically centred in a row of the given height. */
    private function row(\TCPDF $pdf, float $x, float $y, float $h, string $label, ?string $value = null): void
    {
        $pdf->SetXY($x, $y);
        $pdf->Cell(0, $h, $label, 0, 0, 'L', false, '', 0, false, 'T', 'M');
        if ($value !== null) {
            $pdf->SetXY($x + $pdf->GetStringWidth($label . ' '), $y);
            $pdf->Cell(0, $h, $value, 0, 0, 'L', false, '', 0, false, 'T', 'M');
        }
    }

    private function centered(\TCPDF $pdf, float $x, float $y, float $w, string $text): void
    {
        $pdf->SetXY($x, $y);
        $pdf->Cell($w, 11, $text, 0, 0, 'C', false, '', 0, false, 'T', 'T');
    }

    private function put(\TCPDF $pdf, float $x, float $y, string $text): void
    {
        $pdf->SetXY($x, $y);
        $pdf->Cell(0, 8.1, $text, 0, 0, 'L', false, '', 0, false, 'T', 'T');
    }

    /** Truncate with an ellipsis so the text stays inside the Subject cell. */
    private function fit(\TCPDF $pdf, string $text, float $width): string
    {
        if ($pdf->GetStringWidth($text) <= $width) {
            return $text;
        }
        while ($text !== '' && $pdf->GetStringWidth($text . '…') > $width) {
            $text = mb_substr($text, 0, -1);
        }
        return rtrim($text) . '…';
    }
}
