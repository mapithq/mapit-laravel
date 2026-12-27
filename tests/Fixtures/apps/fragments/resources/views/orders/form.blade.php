<form id="approve-form" method="POST" action="{{ route('orders.approve', $order) }}">
    @csrf
    <button type="submit">Approve</button>
</form>

<script>
    $('#approve-form').on('submit', function (e) {
        e.preventDefault();
        $.ajax({ url: $(this).attr('action'), method: 'POST' });
    });
</script>
