@extends('layouts.action-result')

@section('page-title')Cancellation Approved
@endsection
@section('status', 'success')
@section('eyebrow', 'Gate Pass')
@section('title')Cancellation Approved
@endsection

@section('content')
<p class="lead">The cancellation request was approved and the gate pass has been cancelled.</p>
<dl class="details">
    <div><dt>Gate Pass ID</dt><dd class="mono">{{ $gatepass->id }}</dd></div>
</dl>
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
