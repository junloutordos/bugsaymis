@extends('layouts.action-result')
@php $already = $already ?? false; @endphp

@section('page-title'){{ $already ? 'Request Already Approved' : 'Purchase Request Approved' }}@endsection
@section('status', 'success')
@section('eyebrow', 'Procurement')
@section('title'){{ $already ? 'Request Already Approved' : 'Purchase Request Approved' }}@endsection

@section('content')
<p class="lead">{{ $already ? 'This request was already approved.' : 'Thank you — the purchase request has been approved successfully.' }}</p>
<dl class="details">
    <div><dt>Request ID</dt><dd class="mono">{{ $procurement->id }}</dd></div>
</dl>
@endsection

@section('actions')
<a class="btn btn-primary" id="returnBtn" href="{{ url('/') }}">Return to Atlas</a>
@endsection

@section('note', 'This window will close automatically. If it stays open, you can close it or return to Atlas.')

@push('scripts')
  <script>
    (function(){
      const id = {{ $procurement->id }};
      try {
        if (window.opener && !window.opener.closed) {
          window.opener.postMessage({ type: 'procurementApproved', id: id, already: {{ $already ? 'true' : 'false' }} }, '*');
        }
      } catch (e){ }
      setTimeout(() => {
        try { window.close(); } catch (e) {}
        setTimeout(() => { window.location.href = '{{ url('/') }}'; }, 1200);
      }, 2200);
      document.getElementById('returnBtn')?.addEventListener('click', function(){ try { if (window.opener && !window.opener.closed) window.opener.postMessage({ type: 'procurementApproved', id: id }, '*'); } catch(e){} setTimeout(() => { try { window.close(); } catch(e){} }, 200); });
    })();
  </script>
@endpush
