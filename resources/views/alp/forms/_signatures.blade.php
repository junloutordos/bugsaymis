{{--
    Shared signature grid.
    $rows = array of rows; each row = array of 1 or 2 cells.
    Each cell = ['action' => 'Prepared by:', 'name' => ?string, 'role' => 'ALP Adviser', 'date' => null|string|true, 'signature' => ?string, 'signed_at' => ?Carbon]
    'signed_at', when given alongside 'signature', prints the uniform "Digitally signed · date" stamp under the role.
    A cell's 'date' as true prints a blank "Date:" line; a string prints that formatted date.
    'signature', when given, is a data-URI image (from AlpPdfService::resolveSignatureImages())
    rendered in place of the blank gap — proof that this specific role holder
    actually signed for this cycle, not just a decorative image. Omit the key
    (or pass null) for a role with no digital signature on file (e.g. the
    ALP President/Treasurer, who are students without signing accounts) and
    the original three blank lines print instead, unchanged.

    $rowGap (int px, optional) — overrides the space above every row (default 26 for the first row, 8 after).
    $gapLines (int, optional, default 3) — blank lines left for a wet signature when no image is on file.

    Each row renders as its own <table> (rather than one shared table with all
    rows as <tr>s) — mPDF's table auto-layout infers column widths across
    every row of a single table, and mixing a 1-cell 100%-wide row with
    2-cell 50%-wide rows in the same table made mPDF shrink the whole
    table's font to reconcile the mismatched grid.
--}}
@foreach(($rows ?? []) as $row)
<table class="sig-table" style="margin-top: {{ $loop->first ? ($rowGap ?? 26) : ($rowGap ?? 8) }}px">
    <tr>
        @foreach($row as $cell)
        <td style="width: {{ (int) floor(100 / count($row)) }}%">
            @if(!empty($cell['action']))<div class="sig-action">{{ $cell['action'] }}</div>@endif
            @if(!empty($cell['signature']))
                <div class="sig-image-wrap">
                    @include('partials.signature.signed-image', [
                        'image'    => $cell['signature'],
                        'signedAt' => $cell['signed_at'] ?? null,
                        'imgClass' => 'sig-img',
                        'center'   => true,
                    ])
                </div>
            @else
                @include('alp.forms._gap', ['lines' => $gapLines ?? 3])
            @endif
            @if(!empty($cell['name']))<div class="sig-name">{{ $cell['name'] }}</div>@endif
            <div class="sig-role">{{ $cell['role'] }}</div>
            @if(!empty($cell['date']))
                <div class="sig-date">Date: {{ $cell['date'] === true ? '' : $cell['date'] }}</div>
            @endif
        </td>
        @endforeach
    </tr>
</table>
@endforeach
