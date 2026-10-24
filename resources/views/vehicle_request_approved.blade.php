@extends('layouts.action-result')
@php $already = $already ?? false; @endphp

@section('page-title'){{ $already ? 'Request Already Approved' : 'Vehicle Request Approved' }}@endsection
@section('status', 'success')
@section('eyebrow', 'Vehicle Request')
@section('title'){{ $already ? 'Request Already Approved' : 'Vehicle Request Approved' }}@endsection

@section('content')
<p class="lead">{{ $already ? 'This request was already approved.' : 'Thank you — the request has been approved successfully.' }}</p>
<dl class="details">
    <div><dt>Request ID</dt><dd class="mono">{{ $vehicleRequest->id }}</dd></div>
</dl>
@endsection

@section('actions')
<a class="btn btn-primary" id="returnBtn" href="{{ url('/') }}">Return to Atlas</a>
@endsection

@section('note', 'This window will close automatically. If it stays open, you can close it or return to Atlas.')

@push('scripts')
  <script>
    (function(){
      const id = {{ $vehicleRequest->id }};
      // Notify opener (if any) so it can refresh its state
      try {
        if (window.opener && !window.opener.closed) {
          window.opener.postMessage({ type: 'vehicleRequestApproved', id: id, already: {{ $already ? 'true' : 'false' }} }, '*');
        }
      } catch (e){ /* ignore */ }

      // If the request was already approved, show a popup alert for clarity
      @if(!empty($already))
        try { alert('This request has already been approved.'); } catch(e){}
      @endif

      // Attempt to close the window after a short delay
      const tryClose = () => {
        try {
          window.close();
        } catch (e) { /* ignore */ }
      }

      // Some browsers disallow closing a tab not opened by script.
      // If close fails, redirect to app after 4s.
      setTimeout(() => {
        tryClose();
        setTimeout(() => { window.location.href = '{{ url('/') }}'; }, 1200);
      }, 2200);

      // Also handle manual return button: notify opener then close
      document.getElementById('returnBtn')?.addEventListener('click', function(){
        try { if (window.opener && !window.opener.closed) window.opener.postMessage({ type: 'vehicleRequestApproved', id: id }, '*'); } catch(e){}
        setTimeout(tryClose, 200);
      });
    })();
  </script>
@endpush
