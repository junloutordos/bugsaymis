@php
    $active = $record->items->whereNull('disapproved_at');
    $total = $active->sum(fn ($i) => $i->total());
    $due = $active->max('due_date');
    $classes = ['simple' => 'Simple', 'complex' => 'Complex', 'highly_technical' => 'Highly technical'];
    $date = fn ($d) => $d ? $d->copy()->timezone('Asia/Manila')->format('F j, Y') : '';
    $kind = ['self' => 'Scholar / alumnus', 'parent_guardian' => 'Parent or guardian', 'representative' => 'Authorized representative'];
@endphp
<style>
    body { font-family: sans-serif; font-size: 10pt; color: #111; }
    h1 { font-size: 13pt; margin: 2pt 0 8pt; text-align: center; }
    .c { text-align: center; }
    .small { font-size: 8pt; color: #444; }
    table { width: 100%; border-collapse: collapse; margin-bottom: 8pt; }
    td, th { border: 0.5pt solid #333; padding: 4pt 6pt; text-align: left; vertical-align: top; }
    th { background: #eee; font-weight: bold; }
    .k { width: 32%; background: #f6f6f6; }
    .line { border-bottom: 0.5pt solid #333; }
</style>

<div class="c small">Republic of the Philippines<br>Department of Science and Technology<br>PHILIPPINE SCIENCE HIGH SCHOOL, CARAGA REGION CAMPUS</div>
<h1>REQUEST FORM FOR SCHOOL RECORDS</h1>

<table>
    <tr><td class="k">Request number</td><td><strong>{{ $record->number }}</strong></td></tr>
    <tr><td class="k">Date filed</td><td>{{ $date($record->submitted_at) }}</td></tr>
    <tr><td class="k">Scholar</td><td>{{ $record->scholar_name }}</td></tr>
    <tr><td class="k">Batch</td><td>{{ $record->batch_year }}</td></tr>
    <tr><td class="k">Requester</td><td>{{ $record->requester_name }} ({{ $kind[$record->requester_kind] ?? $record->requester_kind }})</td></tr>
    <tr><td class="k">Contact / email</td><td>{{ collect([$record->contact, $record->email])->filter()->join(' / ') }}</td></tr>
    <tr><td class="k">Purpose</td><td>{{ $record->purpose }}</td></tr>
</table>

<table>
    <tr><th>Document</th><th>Class</th><th>Processing days</th><th>Fee (PHP)</th></tr>
    @foreach ($record->items as $item)
        <tr>
            <td>{{ $item->name }}@if ($item->disapproved_at) (disapproved)@endif</td>
            <td>{{ $classes[$item->arta_class] ?? $item->arta_class }}</td>
            <td>{{ $item->processing_days }} working days</td>
            <td>{{ number_format($item->total(), 2) }}</td>
        </tr>
    @endforeach
    <tr><th colspan="3">Total</th><th>{{ number_format($total, 2) }}</th></tr>
</table>

<table>
    <tr><td class="k">Official receipt no. / amount</td><td>{{ $record->or_number }}@if ($record->amount_paid) / PHP {{ number_format($record->amount_paid, 2) }}@endif</td></tr>
    <tr><td class="k">Expected date</td><td>{{ $date($due) ?: 'Set once the office receives the request' }}</td></tr>
    <tr><td class="k">Release date</td><td>{{ $date($record->released_at) }}</td></tr>
</table>

<table>
    <tr><td class="k" style="height:34pt">Approved by</td><td></td></tr>
    <tr><td class="k" style="height:34pt">Claimed by (name and signature)</td><td>{{ $record->claimed_by_name }}</td></tr>
    <tr><td class="k">Date claimed / ID presented</td><td>{{ $date($record->released_at) }} {{ $record->id_presented }}</td></tr>
</table>

<div class="small c" style="border-top: 1pt dashed #333; padding-top: 8pt; margin-top: 6pt">Cut here</div>
<h1>CLAIM SLIP</h1>
<table>
    <tr><td class="k">Request number</td><td><strong>{{ $record->number }}</strong></td></tr>
    <tr><td class="k">Scholar</td><td>{{ $record->scholar_name }}</td></tr>
    <tr><td class="k">Documents</td><td>{{ $active->pluck('name')->join(', ') }}</td></tr>
    <tr><td class="k">Expected date</td><td>{{ $date($due) }}</td></tr>
</table>
<p class="small">Present this slip and a valid ID when you claim. A representative also brings a signed authorization letter.</p>
<p class="small">PSHS-00-F-REG-12-Ver02-Rev3</p>
