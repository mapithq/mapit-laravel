<button type="button" id="approve-one">Approve one</button>
<button type="button" class="cancel">Cancel each</button>
<button type="button" id="approve-two">Approve two</button>
<button type="button" id="cancel-one">Cancel one</button>
<input type="checkbox" id="only-approved" aria-label="Only approved">

<script>
    $(function () {
        document.getElementById('approve-one').addEventListener('click', async () => {
            await fetch("{{ route('orders.approve', $order) }}", { method: 'POST' });
        });

        document.querySelectorAll('.cancel').forEach(b => b.addEventListener('click', () => {
            axios.post("{{ route('orders.cancel', $order) }}");
        }));

        $('#approve-two').click(function () {
            $.post("{{ route('orders.approve', $order) }}");
        });

        document.querySelector('#cancel-one').onclick = () => $.post("{{ route('orders.cancel', $order) }}");

        $('#only-approved').on('change', function () {
            $.get("{{ route('orders.data') }}");
        });
    });
</script>
