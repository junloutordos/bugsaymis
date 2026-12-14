<style>
    body { font-family: sans-serif; font-size: 10pt; color: #111; }
    h1 { font-size: 13pt; text-align: center; margin: 4pt 0 8pt; }
    .c { text-align: center; } .small { font-size: 8pt; color: #444; }
    table { width: 100%; border-collapse: collapse; margin-bottom: 8pt; }
    td, th { border: 0.5pt solid #333; padding: 4pt 6pt; text-align: left; }
    th { background: #eee; }
</style>
<div class="c small">Department of Science and Technology<br>PHILIPPINE SCIENCE HIGH SCHOOL, CARAGA REGION CAMPUS</div>
<h1>ORDER OF PAYMENT</h1>
<table>
    <tr><th>Order number</th><td>{{ $order->number }}</td></tr>
    <tr><th>Date</th><td>{{ $order->created_at->copy()->timezone('Asia/Manila')->format('F j, Y') }}</td></tr>
    <tr><th>Payer</th><td>{{ $order->request->requester_name }}</td></tr>
    <tr><th>Request number</th><td>{{ $order->request->number }}</td></tr>
</table>
<table>
    <tr><th>Particulars</th><th>Amount (PHP)</th></tr>
    @foreach ($order->lines as $line)
        <tr><td>{{ $line['name'] }}@if ($line['pages'] > 1) ({{ $line['pages'] }} pages)@endif</td><td>{{ number_format($line['total'], 2) }}</td></tr>
    @endforeach
    <tr><th>Total</th><th>{{ number_format($order->amount, 2) }}</th></tr>
</table>
<p>Please pay at the Campus Cashier and keep the official receipt.</p>
<p>Issued by: {{ $order->issuer?->name }}</p>
<p class="small">This order of payment is not an official receipt.</p>
