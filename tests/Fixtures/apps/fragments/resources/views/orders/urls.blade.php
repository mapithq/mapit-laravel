<script>
    $.get("{{ route('orders.data') }}");
    $.post('{{ route('orders.approve', $order) }}');
    $.post('{{ route('orders.cancel', ':id') }}'.replace(':id', id));
    $.get("{{ shopRoute('rows') }}");
    $.get("{{ url('/orders') }}");
    fetch('/orders/data');
    axios.post(`/orders/${id}/approve`);
    $.post("{{ url('orders') }}/" + id + '/cancel');
    $.get('/orders/' + id);
    $.get("{{ route('orders.show', '') }}/" + id);
    $.get(endpoint);
    $.get($(this).data('url'));
    $.get($(el).attr('href'));
    fetch("{{ route('orders.make') }}", { method: verb });
    $.get('rows');
    fetch('/reports/daily');
    fetch('/files/orders.json');
    // fetch('/orders/commented');
    const help = "fetch('/orders/quoted')";
</script>
