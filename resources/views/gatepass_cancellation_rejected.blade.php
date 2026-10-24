@extends('layouts.action-result')

@section('page-title', 'Cancellation Request Declined')
@section('status', 'danger')
@section('eyebrow', 'Gate Pass')
@section('title', 'Cancellation Request Declined')

@section('content')
<p class="lead">The cancellation request was declined. The gate pass remains in effect.</p>
<dl class="details">
    <div><dt>Gate Pass ID</dt><dd class="mono">{{ $gatepass->id }}</dd></div>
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
      const tryClose = () => { try { window.close(); } catch (e) { } }
      setTimeout(() => { tryClose(); setTimeout(() => { window.location.href = '{{ url('/') }}'; }, 1200); }, 2200);
    })();
  </script>
@endpush
