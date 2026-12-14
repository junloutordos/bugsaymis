<div style="font-family: sans-serif; text-align: center; color: #111">
    <div style="font-size: 9pt">PSHS Caraga Region Campus</div>
    <div style="font-size: 40pt; font-weight: bold; margin: 8pt 0">{{ $ticket->code }}</div>
    <div style="font-size: 12pt">{{ $ticket->window->name }}</div>
    @if ($ticket->priority)<div style="font-size: 10pt; font-weight: bold">PRIORITY</div>@endif
    <div style="font-size: 8pt; margin-top: 8pt">{{ $ticket->created_at->copy()->timezone('Asia/Manila')->format('M j, Y g:i A') }}<br>Please wait until your number is shown.</div>
</div>
