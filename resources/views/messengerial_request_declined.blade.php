@extends('layouts.action-result')

@section('page-title', 'Messengerial Request Declined')
@section('status', 'danger')
@section('eyebrow', 'Messengerial Request')
@section('title', 'Messengerial Request Declined')

@section('content')
<p class="lead">The request has been declined and the reason was recorded.</p>
<dl class="details">
    <div><dt>Request ID</dt><dd class="mono">{{ $messengerialRequest->id }}</dd></div>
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
      const id = {{ $messengerialRequest->id }};
      const reason = @json($reason);
      try {
        if (window.opener && !window.opener.closed) {
          window.opener.postMessage({ type: 'messengerialRequestDeclined', id: id, reason: reason }, '*');
        }
      } catch (e) { }

      const tryClose = () => { try { window.close(); } catch (e) { } }
      setTimeout(() => { tryClose(); setTimeout(() => { window.location.href = '{{ url('/') }}'; }, 1200); }, 2200);
    })();
  </script>
@endpush
