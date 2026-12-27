<button type="button" id="held">Held</button>
<button type="button" class="row">Row</button>
<span class="many">1</span> <span class="many">2</span> <span class="many">3</span>
<span class="many">4</span> <span class="many">5</span> <span class="many">6</span>
<button type="button" id="deep">Deep</button>
<button type="button" id="twice">Twice</button>
<button type="button" id="fire">Fire</button>
<button type="button" onclick="return confirm('Sure?')">Archive</button>
<button type="button" id="outer">Outer</button>
<button type="button" id="inner">Inner</button>
<button type="button" id="hover">Hover</button>
<button type="button" id="templated">Templated</button>
<button type="button" id="mini">Mini</button>
<table id="function-table"></table>
<table id="variable-table"></table>
<table id="client-table"></table>

<script>
    $('#missing').on('click', function () { $.post("{{ route('orders.approve', $order) }}"); });
    var selector = '#held';
    $(selector).on('click', function () { $.post("{{ route('orders.approve', $order) }}"); });
    const held = $('#held');
    held.on('click', function () { $.post("{{ route('orders.approve', $order) }}"); });
    $('.row:not(.done)').on('click', function () { $.post("{{ route('orders.approve', $order) }}"); });
    $('.many').on('click', function () { $.post("{{ route('orders.approve', $order) }}"); });

    function first() { second(); }
    function second() { $.post("{{ route('orders.approve', $order) }}"); }
    $('#deep').on('click', function () { first(); });

    function again() { $.post("{{ route('orders.approve', $order) }}"); }
    function again() { $.post("{{ route('orders.cancel', $order) }}"); }
    $('#twice').on('click', function () { again(); });

    $('#fire').click();

    $('#outer').on('click', function () {
        $('#inner').on('click', function () {
            $.post("{{ route('orders.cancel', $order) }}");
        });
    });

    $('#hover').on('mouseover', function () { $.get("{{ route('orders.data') }}"); });

    $('#function-table').DataTable({ ajax: function (data, callback) { callback([]); } });
    $('#variable-table').DataTable(options);
    $('#client-table').DataTable({ paging: false });
</script>

<script type="text/template">
    $('#templated').on('click', function () { $.post('/orders/1/approve'); });
</script>

<script>$('#mini').on('click',function(){$.post("{{ route('orders.cancel', $order) }}");});</script>
