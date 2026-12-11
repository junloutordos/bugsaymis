<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<style>
    body { font-family: sans-serif; font-size: 9.5pt; color: #111; }
    h1 { font-size: 14pt; margin: 0; }
    .sub { color: #444; margin: 2px 0 10px; }
    table { width: 100%; border-collapse: collapse; }
    th, td { border: 0.5pt solid #777; padding: 4px 6px; text-align: left; vertical-align: top; }
    th { background: #e8e8e8; font-size: 8.5pt; }
    thead { display: table-header-group; }
</style>
</head>
<body>
    <h1>Unreturned Gate Passes</h1>
    <p class="sub">
        Philippine Science High School – Caraga Region Campus<br>
        {{ \Carbon\Carbon::parse($filters['from'])->format('F j, Y') }} to {{ \Carbon\Carbon::parse($filters['to'])->format('F j, Y') }}
        &nbsp;·&nbsp; {{ $report['stats']['passes'] }} pass(es), {{ $report['stats']['employees'] }} employee(s)
    </p>
    <table>
        <thead>
            <tr><th>Employee</th><th>Category</th><th>Control No.</th><th>Pass date</th><th>Type</th><th>Destination</th><th>Working days</th><th>Signature on return</th></tr>
        </thead>
        <tbody>
            @forelse($report['employees'] as $e)
                @foreach($e['passes'] as $p)
                    <tr>
                        <td>{{ $e['name'] }}</td>
                        <td>{{ $e['category'] }}</td>
                        <td>{{ $p['controlno'] }}</td>
                        <td>{{ \Carbon\Carbon::parse($p['date'])->format('M j, Y') }}</td>
                        <td>{{ $p['type'] }}</td>
                        <td>{{ $p['destination'] }}</td>
                        <td>{{ $p['working_days'] }}</td>
                        <td style="width:110px"></td>
                    </tr>
                @endforeach
            @empty
                <tr><td colspan="8">Every gate pass in this period has been returned.</td></tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
