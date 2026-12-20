<?php

namespace App\View\Components;

use Illuminate\View\Component;

class OrderStamp extends Component
{
    public function __construct(public string $state = 'open') {}

    public function render()
    {
        return view('components.order-stamp');
    }
}
