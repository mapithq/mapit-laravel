<h1>{{ $order->id }}</h1>

@foreach ($order->rows as $row)
    @component('components.order-row', ['id' => $row->id])
        @slot('name')
            {{ $row->name }}
        @endslot
        @slot('actions')
            <span class="row-actions">{{ $row->state }}</span> <a href="{{ route('orders.show', $row) }}">Details</a>
        @endslot
    @endcomponent
@endforeach

@component('components.order-row')
    @slot('name')
        Total
    @endslot
@endcomponent

<form id="approve-form" method="POST" action="{{ route('orders.approve', $order) }}">
    @csrf
    <button type="submit" data-loading-text="<span class='spinner-border'></span> Processing...">Approve now</button>
    <button type="submit">{{__('orders.approve')
        }}</button>
    <button type="submit">@lang('orders.reject')</button>
    <button type="submit">{{ trans('orders.cancel') }}</button>
    <button type="submit">{{ __("orders.export") }}</button>
    <button type="submit">{{ Lang::get('orders.print') }}</button>
    <button type="submit">{{ __('orders.actions.cancel') }}</button>
    <button type="submit"><i class="icon-check"></i> Confirm order</button>
    <button type="submit" title="{{ __('orders.delete') }}"><i class="icon-trash"></i></button>
    <button type="submit">{{ __('orders.greet', ['name' => $order->id]) }}</button>
    <button type="submit">{{ __('Save') }}</button>
    <button type="submit">{{ trans_choice('orders.items', 3) }}</button>
    <button type="submit">{{ __('It\'s done') }}</button>
    <button type="submit">{!! __('orders.ship') !!}</button>
    <button type="submit" name="btn-assign">@lang('orders.assign', ['name' => $order->id])</button>
    <button type="submit">{{ $order->id ? __('orders.approve') : __('orders.add_note') }}</button>
    <button type="submit">{{ __('orders.missing') }}</button>
</form>

<button type="button" data-bs-toggle="modal" data-bs-target="#notesModal">Notes</button>
<button class="btn" data-order-id="{{ $order->id }}">Refresh totals</button>

<div id="notesModal" class="modal">
    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
    @livewire('order-notes', ['order' => $order])
</div>

<livewire:order-search />
<livewire:order-badge />
<livewire:order-history />
<livewire:legacy-widget />
<livewire:dynamic-component :is="$widget" />
@livewire($widget)
@livewire(\App\Livewire\OrderNotes::class)

@include('orders.actions')
