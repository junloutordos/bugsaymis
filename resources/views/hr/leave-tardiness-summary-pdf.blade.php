<!doctype html>
<html>
<head>
  <meta charset="utf-8">
  <style>
    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
    body { font-family: Arial, Helvetica, sans-serif; font-size: 8pt; color: #0f172a; }

    .header { text-align: center; margin-bottom: 3mm; }
    .header .system { font-size: 10pt; font-weight: bold; text-transform: uppercase; }
    .header .campus { font-size: 8pt; margin-top: 1mm; }
    .title { text-align: center; font-size: 11pt; font-weight: bold; text-transform: uppercase; margin: 3mm 0; letter-spacing: 0.5px; }
    .meta { width: 100%; font-size: 8pt; margin-bottom: 3mm; }
    .meta td { padding: 1mm 0; }
    .meta .label { font-weight: bold; }

    table.roster { width: 100%; border-collapse: collapse; margin-bottom: 2mm; }
    table.roster th, table.roster td { border: 1px solid #64748b; padding: 1.2mm 1.5mm; font-size: 7pt; text-align: center; }
    table.roster th { background: #f1f5f9; font-weight: bold; }
    table.roster td.name { text-align: left; }
    table.roster tr.total td { background: #e2e8f0; font-weight: bold; }

    .footnote { margin-top: 4mm; font-size: 7pt; color: #475569; }
  </style>
</head>
<body>
  <div class="header">
    <div class="system">Philippine Science High School System</div>
    <div class="campus">Campus: CRC in Butuan City</div>
  </div>

  <div class="title">Lates &amp; Undertime Deduction Summary</div>

  <table class="meta">
    <tr>
      <td class="label" width="18%">For the Month of:</td>
      <td width="32%">{{ $monthLabel }}</td>
      <td class="label" width="20%">Employees:</td>
      <td width="30%">{{ $rows->count() }}</td>
    </tr>
  </table>

  <table class="roster">
    <thead>
      <tr>
        <th>Employee</th><th>Category</th><th>Days Late</th><th>Total Min.</th>
        <th>CSC Day Eq.</th><th>VL Charged</th><th>SL Charged</th><th>Without Pay</th>
        <th>Salary Ded.</th><th>Status</th><th>Ledger Ref.</th>
      </tr>
    </thead>
    <tbody>
      @foreach ($rows as $r)
        <tr>
          <td class="name">{{ $r['user']->name }}</td>
          <td>{{ $r['user']->emp_category }}</td>
          <td>{{ $r['days_late'] }}</td>
          <td>{{ number_format($r['total_minutes'], 0) }}</td>
          <td>{{ number_format($r['day_equivalent'], 3) }}</td>
          <td>{{ number_format($r['charged_vl'], 3) }}</td>
          <td>{{ number_format($r['charged_sl'], 3) }}</td>
          <td>{{ number_format($r['lwop_days'], 3) }}</td>
          <td>{{ $r['salary_deduction_amount'] > 0 ? '₱'.number_format($r['salary_deduction_amount'], 2) : '—' }}</td>
          <td>{{ ucfirst($r['status']) }}</td>
          <td>{{ $r['ledger_reference'] ?? '—' }}</td>
        </tr>
      @endforeach
      <tr class="total">
        <td colspan="8">Total</td>
        <td>₱{{ number_format($rows->sum('salary_deduction_amount'), 2) }}</td>
        <td colspan="2"></td>
      </tr>
    </tbody>
  </table>

  <p class="footnote">
    Charged to Vacation Leave per CSC MC No. 41 s.1998, Sec. 34 (tardiness/undertime deducted from VL, not SL, except health-related
    undertime with an approved SL application). Minutes converted using CSC Table IV. HR reference only — not a payroll system input.
  </p>
</body>
</html>
