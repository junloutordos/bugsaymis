{{--
    Shared signature grid.
    $rows = array of rows; each row = array of 1 or 2 cells.
    Each cell = ['action' => 'Prepared by:', 'name' => ?string, 'role' => 'ALP Adviser', 'date' => null|string|true]
    A cell's 'date' as true prints a blank "Date:" line; a string prints that formatted date.
    Three blank lines separate the action label (or the "Respectfully," line when the
    action is empty) from the printed name, leaving room for the wet signature.

    Each row renders as its own <table> (rather than one shared table with all
    rows as <tr>s) — mPDF's table auto-layout infers column widths across
    every row of a single table, and mixing a 1-cell 100%-wide row with
    2-cell 50%-wide rows in the same table made mPDF shrink the whole
    table's font to reconcile the mismatched grid.
--}}
@foreach(($rows ?? []) as $row)
<table class="sig-table" style="margin-top: {{ $loop->first ? 26 : 8 }}px">
    <tr>
        @foreach($row as $cell)
        <td style="width: {{ (int) floor(100 / count($row)) }}%">
            @if(!empty($cell['action']))<div class="sig-action">{{ $cell['action'] }}</div>@endif
            @include('alp.forms._gap', ['lines' => 3])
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
