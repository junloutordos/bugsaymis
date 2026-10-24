@extends('layouts.action-result')

@section('page-title', 'Vehicle Request Declined')
@section('status', 'danger')
@section('eyebrow', 'Vehicle Request')
@section('title', 'Vehicle Request Declined')

@section('content')
<p class="lead">The request has been declined and the reason was recorded.</p>
<dl class="details">
    <div><dt>Request ID</dt><dd class="mono">{{ $vehicleRequest->id }}</dd></div>
</dl>
@if(!empty($reason))
<div class="reason"><span class="reason-label">Reason</span>{{ $reason }}</div>
@endif
@endsection

@section('actions')
<a class="btn btn-primary" href="{{ url('/') }}">Return to Atlas</a>
@endsection

@section('note', 'This window will close automatically. If it stays open, you can close it or return to Atlas.')

@push('scripts')
  <script>
    (function(){
      const id = {{ $vehicleRequest->id }};
      const reason = @json($reason);
      // Notify opener (if present) so it can refresh
      try {
        if (window.opener && !window.opener.closed) {
          window.opener.postMessage({ type: 'vehicleRequestDeclined', id: id, reason: reason }, '*');
        }
      } catch (e) { /* ignore */ }

      const tryClose = () => {
        try { window.close(); } catch (e) { /* ignore */ }
      }

      // Attempt to close after a short delay; fallback to redirect if close is blocked
      setTimeout(() => {
        tryClose();
        setTimeout(() => { window.location.href = '{{ url('/') }}'; }, 1200);
      }, 2200);
    })();
  </script>
@endpush
