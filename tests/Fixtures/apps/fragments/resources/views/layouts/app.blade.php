<!DOCTYPE html>
<html>
<body>
@yield('content')
<script>
    $(document).on('click', '.approve', function () {
        fetch("{{ route('orders.approve', 1) }}", { method: 'POST' });
    });
</script>
</body>
</html>
