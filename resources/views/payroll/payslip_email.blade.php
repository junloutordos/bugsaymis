@extends('emails.layouts.base')

{{--
    Payslip notification. Body is rendered by SendPayslipJob outside a Mailable,
    so the base layout falls back to the public logo URL. Amount logic below is
    unchanged from the original template; only presentation was harmonized.
--}}
@php
      // $notificationItem = per-batch item (drives the banner credit amount for this disbursement)
      // $item             = combined item (drives the inline payslip showing all disbursements)
      $n         = $notificationItem ?? $item; // fallback for safety
      $pass      = $sendType ?? null; // 'first_half', 'second_half', or type string
      $purpose   = $batch->notes ?? null;       // set for cash_advance / reimbursement
      $disbLabel = $batch->disbursementLabel($pass);
      // For release groups, append the period range to the label
      if (!empty($releaseItems) && $releaseItems->count() > 1) {
        $firstMonth = \Carbon\Carbon::createFromDate($releaseItems->first()->year, $releaseItems->first()->month, 1)->format('F Y');
        $lastMonth  = \Carbon\Carbon::createFromDate($releaseItems->last()->year, $releaseItems->last()->month, 1)->format('F Y');
        if ($firstMonth !== $lastMonth) {
          $disbLabel .= " ({$firstMonth}–{$lastMonth})";
        }
      }

      $creditAmt = match($pass) {
        'first_half'  => (float) $n->first_half_amount,
        'second_half' => (float) $n->net_pay - (float) $n->first_half_amount,
        default       => (float) $n->net_pay,
      };

      $creditDate = match($pass) {
        'first_half'  => $batch->first_half_credit_date?->format('F j, Y'),
        'second_half' => $batch->second_half_credit_date?->format('F j, Y'),
        default       => $batch->credit_date?->format('F j, Y'),
      };

      // For release groups, show the full accumulated period range
      if (!empty($releaseItems) && $releaseItems->count() > 1) {
        $firstBatch = $releaseItems->first()->batch;
        $lastBatch  = $releaseItems->last()->batch;
        $period = \Carbon\Carbon::parse($firstBatch->period_start)->format('F j') . ' – ' .
                  \Carbon\Carbon::parse($lastBatch->period_end)->format('F j, Y');
      } else {
        $period = \Carbon\Carbon::parse($batch->period_start)->format('F j') . ' – ' .
                  \Carbon\Carbon::parse($batch->period_end)->format('F j, Y');
      }
@endphp
@php
      $fmt2 = fn($v) => '&#8369;&nbsp;' . number_format((float)$v, 2);

      // Release group: define columns for the per-month breakdown table
      $releaseColumns = ($releaseItems && $releaseItems->count() > 0) ? match(true) {
        str_contains($pass, 'hazard_pay') => [
          ['label' => 'Hazard Pay',      'field' => 'hazard_pay'],
          ['label' => 'WHT',             'field' => 'wht_hazard'],
          ['label' => 'Net Amount',      'field' => 'net_pay', 'bold' => true],
        ],
        str_contains($pass, 'sala') => [
          ['label' => 'Subsistence',     'field' => 'subsistence_allowance'],
          ['label' => 'Laundry',         'field' => 'laundry_allowance'],
          ['label' => 'Net SALA',        'field' => 'net_pay', 'bold' => true],
        ],
        str_contains($pass, 'longevity_pay') => [
          ['label' => 'Longevity Pay',   'field' => 'longevity_pay'],
          ['label' => 'Tax',             'field' => 'longevity_tax'],
          ['label' => 'Net Amount',      'field' => 'net_pay', 'bold' => true],
        ],
        str_contains($pass, 'year_end_bonus') => [
          ['label' => 'Year-End Bonus',  'field' => 'year_end_bonus'],
          ['label' => 'Cash Gift',       'field' => 'cash_gift'],
          ['label' => 'BIR Tax',         'field' => 'bir_tax'],
          ['label' => 'Net Amount',      'field' => 'net_pay', 'bold' => true],
        ],
        str_contains($pass, 'clothing_allowance') => [
          ['label' => 'Clothing Allow.', 'field' => 'clothing_allowance'],
          ['label' => 'Deductions',      'field' => 'total_deductions'],
          ['label' => 'Net Amount',      'field' => 'net_pay', 'bold' => true],
        ],
        str_contains($pass, 'midyear_bonus') => [
          ['label' => 'Midyear Bonus',   'field' => 'midyear_bonus'],
          ['label' => 'Deductions',      'field' => 'total_deductions'],
          ['label' => 'Net Amount',      'field' => 'net_pay', 'bold' => true],
        ],
        str_contains($pass, 'cna') => [
          ['label' => 'CNA Incentive',   'field' => 'cna_incentive'],
          ['label' => 'Deductions',      'field' => 'total_deductions'],
          ['label' => 'Net Amount',      'field' => 'net_pay', 'bold' => true],
        ],
        default => [
          ['label' => 'Net Amount',      'field' => 'net_pay', 'bold' => true],
        ],
      } : null;

      // Single-month breakdown rows (non-release or monthly salary)
      $rows = (!$releaseColumns) ? match(true) {
        in_array($pass, ['first_half', 'second_half']) => array_filter([
          'Gross Earnings'       => $fmt2($n->gross_earnings),
          'Total Deductions'     => $fmt2($n->total_deductions),
          'Net Pay'              => '<strong>' . $fmt2($n->net_pay) . '</strong>',
          ($pass === 'first_half' ? 'Amount Due (1st Half)' : 'Amount Due (2nd Half)') =>
            '<strong>' . $fmt2($pass === 'first_half' ? $n->first_half_amount : ((float)$n->net_pay - (float)$n->first_half_amount)) . '</strong>',
        ]),
        str_contains($pass, 'hazard_pay') => [
          'Hazard Pay'              => $fmt2($n->hazard_pay),
          'WHT on Hazard Pay'       => $fmt2($n->wht_hazard),
          'Net Amount'              => '<strong>' . $fmt2($n->net_pay) . '</strong>',
        ],
        str_contains($pass, 'sala') => array_filter([
          'Subsistence Allowance'       => $fmt2($n->subsistence_allowance),
          'Laundry Allowance'           => $fmt2($n->laundry_allowance),
          'LAWOP Deduction'             => $fmt2($n->lawop),
          'OB/Travel/Seminar Deduction' => $fmt2($n->ob_travel_seminar),
          'Net SALA'                    => '<strong>' . $fmt2($n->net_pay) . '</strong>',
        ]),
        str_contains($pass, 'year_end_bonus') => [
          'Year-End Bonus'    => $fmt2($n->year_end_bonus),
          'Cash Gift'         => $fmt2($n->cash_gift),
          'BIR Tax Withheld'  => $fmt2($n->bir_tax),
          'Net Amount'        => '<strong>' . $fmt2($n->net_pay) . '</strong>',
        ],
        str_contains($pass, 'clothing_allowance') => [
          'Clothing Allowance' => $fmt2($n->clothing_allowance),
          'Deductions'         => $fmt2($n->total_deductions),
          'Net Amount'         => '<strong>' . $fmt2($n->net_pay) . '</strong>',
        ],
        str_contains($pass, 'midyear_bonus') => [
          'Midyear Bonus' => $fmt2($n->midyear_bonus),
          'Deductions'    => $fmt2($n->total_deductions),
          'Net Amount'    => '<strong>' . $fmt2($n->net_pay) . '</strong>',
        ],
        str_contains($pass, 'cna') => [
          'CNA Incentive' => $fmt2($n->cna_incentive),
          'Deductions'    => $fmt2($n->total_deductions),
          'Net Amount'    => '<strong>' . $fmt2($n->net_pay) . '</strong>',
        ],
        str_contains($pass, 'longevity_pay') => [
          'Longevity Pay'     => $fmt2($n->longevity_pay),
          'Longevity Pay Tax' => $fmt2($n->longevity_tax ?? 0),
          'Net Amount'        => '<strong>' . $fmt2($n->net_pay) . '</strong>',
        ],
        str_contains($pass, 'cash_advance') => array_filter([
          'Purpose'         => $purpose ? e($purpose) : null,
          'Amount Released' => $fmt2($n->gross_earnings),
          'Net Amount'      => '<strong>' . $fmt2($n->net_pay) . '</strong>',
        ]),
        str_contains($pass, 'reimbursement') => array_filter([
          'Purpose'               => $purpose ? e($purpose) : null,
          'Reimbursement Amount'  => $fmt2($n->gross_earnings),
          'Net Amount'            => '<strong>' . $fmt2($n->net_pay) . '</strong>',
        ]),
        default => [
          'Net Amount' => '<strong>' . $fmt2($n->net_pay) . '</strong>',
        ],
      } : [];
@endphp

@section('email-title', 'Payslip')
@section('header-subtitle', 'Payroll · Cashier\'s Office')
@section('header-title'){{ $disbLabel }}@endsection
@section('preheader')₱ {{ number_format((float) $creditAmt, 2) }} {{ $purpose ? 'released' : 'credited to your ATM account' }}{{ $creditDate ? ' on ' . $creditDate : '' }}.@endsection

@section('content')
<p class="greeting">Dear <strong>{{ $firstName }}</strong>,</p>

<div class="amount-box">
    <p class="amount-label">{{ $purpose ? 'Amount released' : 'Amount credited' }}</p>
    <p class="amount-value">&#8369;&nbsp;{{ number_format((float) $creditAmt, 2) }}</p>
    <p class="amount-note">
    @if ($purpose)
        Your <strong>{{ $disbLabel }}</strong> for <strong>{{ $purpose }}</strong>
        has been released{!! $creditDate ? ' on <strong>' . $creditDate . '</strong>' : '' !!}.
    @else
        Your <strong>{{ $disbLabel }}</strong> for the period <strong>{{ $period }}</strong>
        has been credited to your ATM account{!! $creditDate ? ' on <strong>' . $creditDate . '</strong>' : '' !!}.
    @endif
    </p>
</div>

@if ($releaseColumns)
    {{-- Release group: per-month breakdown table --}}
    <p class="section-label">Monthly breakdown</p>
    <table class="data-table" role="presentation" cellpadding="0" cellspacing="0" border="0">
        <thead>
            <tr>
                <th>Period</th>
                @foreach($releaseColumns as $col)
                <th style="text-align:right;">{{ $col['label'] }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @foreach($releaseItems as $ri)
            @php $rowPeriod = \Carbon\Carbon::createFromDate($ri->year, $ri->month, 1)->format('F Y'); @endphp
            <tr>
                <td>{{ $rowPeriod }}</td>
                @foreach($releaseColumns as $col)
                <td class="num">
                    {!! ($col['bold'] ?? false) ? '<strong>' . $fmt2($ri->{$col['field']}) . '</strong>' : $fmt2($ri->{$col['field']}) !!}
                </td>
                @endforeach
            </tr>
            @endforeach
            <tr class="total-row">
                <td>Total</td>
                @foreach($releaseColumns as $col)
                <td class="num">{!! '<strong>' . $fmt2($n->{$col['field']}) . '</strong>' !!}</td>
                @endforeach
            </tr>
        </tbody>
    </table>
@else
    {{-- Single month: breakdown rows --}}
    <p class="section-label">Breakdown</p>
    <table class="data-table" role="presentation" cellpadding="0" cellspacing="0" border="0">
        @foreach($rows as $rowLabel => $val)
        <tr>
            <td>{{ $rowLabel }}</td>
            <td class="num">{!! $val !!}</td>
        </tr>
        @endforeach
    </table>
@endif

@if ($hasPdf ?? true)
<p class="muted">The attached payslip has the complete breakdown of your earnings and deductions.</p>
@endif
@endsection

@section('footer-note')If you spot a discrepancy, please contact the Cashier's Office.<br>Republic of the Philippines · Department of Science and Technology
@endsection
