<a href="#" onclick="approveOrder({{ $order->id }})">Approve</a>
<i class="cancel" title="Cancel order" onclick="cancelOrder(1)">x</i>
@include('orders.partials.inline-row')

<script>
    function approveOrder(id) {
        $.post("{{ route('orders.approve', $order) }}");
    }

    function cancelOrder(id) {
        $.post("{{ route('orders.cancel', $order) }}");
    }
</script>
