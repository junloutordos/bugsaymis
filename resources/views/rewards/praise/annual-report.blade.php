<!DOCTYPE html>
<html>
<head>
<style>
    body { font-family: helvetica, sans-serif; font-size: 10pt; color: #1a1a1a; }
    .header-block { text-align: center; margin-bottom: 16px; }
    .header-block h1 { font-size: 12pt; margin: 0; }
    .header-block h2 { font-size: 11pt; margin: 4px 0 0; }
    h3 { font-size: 10pt; margin: 16px 0 4px; border-bottom: 1px solid #333; padding-bottom: 2px; }
    table { width: 100%; border-collapse: collapse; margin-top: 4px; }
    th, td { border: 1px solid #333; padding: 5px; font-size: 9pt; text-align: left; }
    th { background: #f0f0f0; }
    .signatures { margin-top: 30px; width: 100%; }
    .signatures td { width: 50%; text-align: center; padding-top: 30px; border-top: 1px solid #333; border-left: none; border-right: none; border-bottom: none; font-size: 9pt; }
</style>
</head>
<body>
    <div class="header-block">
        <h1>PHILIPPINE SCIENCE HIGH SCHOOL — CARAGA REGION CAMPUS</h1>
        <h2>Program on Awards and Incentives for Service Excellence (PRAISE)</h2>
        <h2>Annual Report — CY {{ $report['year'] }}</h2>
    </div>

    <h3>1. Executive Summary</h3>
    <table>
        <tr><th>Total Nominations</th><td>{{ $report['summary']['total_nominations'] }}</td></tr>
        <tr><th>Total Awarded</th><td>{{ $report['summary']['total_awarded'] }}</td></tr>
    </table>

    <h3>2. Awards by Type</h3>
    <table>
        <thead><tr><th>Award Type</th><th>Number Awarded</th></tr></thead>
        <tbody>
            @forelse($report['by_type'] as $row)
                <tr><td>{{ $row->awardType->name }}</td><td>{{ $row->total }}</td></tr>
            @empty
                <tr><td colspan="2">No awards recorded for this year.</td></tr>
            @endforelse
        </tbody>
    </table>

    <h3>3. System-Level Forwards</h3>
    <table>
        <tr><th>Total Forwarded</th><td>{{ $report['system_forwards']['total'] }}</td></tr>
        <tr><th>Approved</th><td>{{ $report['system_forwards']['by_status']['approved'] }}</td></tr>
        <tr><th>Rejected</th><td>{{ $report['system_forwards']['by_status']['rejected'] }}</td></tr>
        <tr><th>Deferred</th><td>{{ $report['system_forwards']['by_status']['deferred'] }}</td></tr>
        <tr><th>Pending</th><td>{{ $report['system_forwards']['by_status']['submitted'] }}</td></tr>
    </table>

    <h3>4. Appeals Filed</h3>
    <table>
        <tr><th>Total Filed</th><td>{{ $report['appeals']['total'] }}</td></tr>
        <tr><th>Denied (original decision upheld)</th><td>{{ $report['appeals']['by_status']['denied'] }}</td></tr>
        <tr><th>Granted (reopened)</th><td>{{ $report['appeals']['by_status']['granted'] }}</td></tr>
        <tr><th>Pending</th><td>{{ $report['appeals']['by_status']['pending'] }}</td></tr>
    </table>

    <h3>5. Incentives Disbursed</h3>
    <table>
        <tr><th>Number of Incentives</th><td>{{ $report['incentives']['count'] }}</td></tr>
        <tr><th>Total Cash Value</th><td>&#8369;{{ number_format($report['incentives']['total_value'], 2) }}</td></tr>
    </table>

    <table class="signatures">
        <tr>
            <td>PRAISE Committee Chairperson</td>
            <td>Executive Director</td>
        </tr>
    </table>

    <p style="margin-top:16px;font-size:7pt;color:#888;">Generated via Atlas (BugSayMis) — PSHS-CRC Campus Management Information System · {{ now()->format('Y-m-d H:i') }}</p>
</body>
</html>
