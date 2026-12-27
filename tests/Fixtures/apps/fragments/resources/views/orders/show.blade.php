<form method="POST" action="{{ route('orders.cancel', $order) }}">
    @csrf
    <button type="submit">Cancel order</button>
</form>
