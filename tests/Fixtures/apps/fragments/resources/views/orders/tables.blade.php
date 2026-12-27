<table id="orders-table"><caption>Orders</caption></table>
<table id="lines-table" aria-label="Order lines"></table>
<table id="history-table"></table>
<table id="legacy-table"></table>

<script>
    $('#orders-table').DataTable({ serverSide: true, ajax: "{{ route('orders.data') }}" });
    $('#lines-table').DataTable({ ajax: { url: "{{ route('orders.approve', $order) }}", type: 'post' } });
    new DataTable('#history-table', { ajax: '{{ route('orders.rows') }}' });
    $('#legacy-table').dataTable({ bServerSide: true, sAjaxSource: "{{ route('orders.make') }}", sServerMethod: 'GET' });
</script>
