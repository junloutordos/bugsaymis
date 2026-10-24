@extends('layouts.action-result')
@php $already = $already ?? false; $blocked = $blocked ?? false; @endphp

@section('page-title'){{ $blocked ? 'Approval Not Yet Available' : ($already ? 'Request Already Approved' : 'Work Request Approved') }}@endsection
@section('status', $blocked ? 'warning' : 'success')
@section('eyebrow', 'Work Request')
@section('title'){{ $blocked ? 'Approval Not Yet Available' : ($already ? 'Request Already Approved' : 'Work Request Approved') }}@endsection

@section('content')
@if($blocked)
<p class="lead">{{ $blockedReason ?? 'This request is awaiting an earlier approval step.' }}</p>
@else
<p class="lead">{{ $already ? 'This request was already approved.' : 'Thank you — the request has been approved successfully.' }}</p>
@endif
<dl class="details">
    <div><dt>Request ID</dt><dd class="mono">{{ $facilityRequest->id }}</dd></div>
</dl>
@endsection

@section('actions')
<a class="btn btn-primary" id="returnBtn" href="{{ url('/') }}">Return to Atlas</a>
@endsection

@section('note', 'This window will close automatically. If it stays open, you can close it or return to Atlas.')

@push('scripts')
  <script>
    (function(){
      const id = {{ $facilityRequest->id }};
      try {
        if (window.opener && !window.opener.closed) {
          window.opener.postMessage({ type: 'workRequestApproved', id: id, already: {{ $already ? 'true' : 'false' }} }, '*');
        }
      } catch (e){ }

      @if(!empty($already))
        try { alert('This request has already been approved.'); } catch(e){}
      @endif

      const tryClose = () => { try { window.close(); } catch (e) {} }
      setTimeout(() => { tryClose(); setTimeout(() => { window.location.href = '{{ url('/') }}'; }, 1200); }, 2200);

      document.getElementById('returnBtn')?.addEventListener('click', function(){ try { if (window.opener && !window.opener.closed) window.opener.postMessage({ type: 'workRequestApproved', id: id }, '*'); } catch(e){} setTimeout(tryClose, 200); });
    })();
  </script>
@endpush
