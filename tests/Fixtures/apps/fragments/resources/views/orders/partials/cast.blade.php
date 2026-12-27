<form method="POST" action="{{ route('orders.approve', $order) }}">
    @csrf
    <button type="submit">Approve</button>
</form>
@include('orders.partials.badge')
