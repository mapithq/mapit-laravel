@foreach ($orders as $order)
    @component('components.order-total', ['currency' => 'USD'])
        @slot('amount')
            {{ $order->total }}
        @endslot
    @endcomponent
@endforeach

@for ($i = 0; $i < 2; $i++)
    @component('components.order-total', ['currency' => $i])
        @slot('amount', $i)
    @endcomponent
@endfor

@forelse ($orders as $order)
    <p>{{ $order->id }}</p>
@empty
    @component('components.order-empty')
    @endcomponent
@endforelse

@componentFirst(['components.order-banner-custom', 'components.order-banner'], ['tone' => 'info'])
    @slot('title')
        Summary
    @endslot
@endComponentFirst

@component(\App\View\Components\OrderStamp::class, 'order-stamp', ['state' => 'paid'])
@endComponentClass
