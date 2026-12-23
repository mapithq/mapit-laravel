<h1>Order {{ $order->id }}</h1>

<form method="POST" action="{{ route('orders.notes.update', $order) }}">
    @csrf
    <textarea name="body"></textarea>
    <button type="submit">Save note</button>
</form>

<form method="POST" action="{{ route('orders.notes.destroy', $order) }}">
    @csrf
    @method('DELETE')
    <button type="submit">Delete notes</button>
</form>
