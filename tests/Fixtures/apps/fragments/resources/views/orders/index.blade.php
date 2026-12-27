@extends('layouts.app')

@section('content')
<a href="{{ route('orders.show', $order) }}">Open order</a>
<button type="button" id="approve-btn">Approve</button>
<div id="rows"></div>
@fragment('table')
<table></table>
@endfragment

<script>
    function loadRows() {
        $.get("{{ route('orders.rows') }}", function (html) { $('#rows').html(html); });
    }

    fetch('/orders/row');
    axios.post('{{ route('orders.approve', $order) }}');
    $.ajax({ url: `/orders/${id}/modal` });
    $('#rows').load(url);

    $('#approve-btn').on('click', function () {
        $.ajax({ url: "{{ route('orders.approve', $order) }}", type: 'POST' });
    });
</script>

<script type="text/template">
    fetch('/orders/template');
</script>

@verbatim
<a href="{{ route('orders.verbatim') }}">{{ label }}</a>
<script>
    fetch('/orders/verbatim');
</script>
@endverbatim

<script src="/js/orders.js">fetch('/orders/external');</script>
@endsection
