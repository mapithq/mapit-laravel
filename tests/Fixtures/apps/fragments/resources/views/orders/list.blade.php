@extends('layouts.app')

@section('content')
@foreach ($orders as $order)
<button type="button" class="approve" data-id="{{ $order->id }}">Approve</button>
@endforeach
@include('orders.partials.list-row')

<script>
    $(document).on('click', '.approve', function () {
        approveOrder($(this).data('id'));
    });

    function approveOrder(id) {
        $.post('{{ route('orders.approve', ':id') }}'.replace(':id', id));
    }
</script>
@endsection
