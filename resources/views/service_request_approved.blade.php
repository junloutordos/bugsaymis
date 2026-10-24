@extends('layouts.action-result')

@section('page-title')Service Request Approved
@endsection
@section('status', 'success')
@section('eyebrow', 'Service Request')
@section('title')Service Request Approved
@endsection

@section('content')
<p class="lead">The request has been approved.</p>
<dl class="details">
    <div><dt>Request ID</dt><dd class="mono">{{ $serviceRequest->id }}</dd></div>
</dl>
@endsection

@section('actions')
<a class="btn btn-primary" href="{{ url('/') }}">Return to Atlas</a>
@endsection

@section('note', 'This window will close automatically. If it stays open, you can close it or return to Atlas.')

@push('scripts')
  <script>
    (function(){
      const id = {{ $serviceRequest->id }};
      try {
        if (window.opener && !window.opener.closed) {
          window.opener.postMessage({ type: 'serviceRequestApproved', id: id }, '*');
        }
      } catch (e) { }
      const tryClose = () => { try { window.close(); } catch (e) { } }
      setTimeout(() => { tryClose(); setTimeout(() => { window.location.href = '{{ url('/') }}'; }, 1200); }, 2200);
    })();
  </script>
@endpush
