# `class-actions` fixture: routes whose action is only a class (ground truth)

Hand-written. A Livewire component (directly, through an app base class, in an `Http`
namespace, or a Filament page) is rendered by its route; an invokable controller is
still a `controller_action`.

## Nodes

### `page`

| id | defined at |
|---|---|
| `page:livewire::App\Filament\Pages\Reports` | `app/Filament/Pages/Reports.php:7` |
| `page:livewire::App\Http\Livewire\Settings` | `app/Http/Livewire/Settings.php:7` |
| `page:livewire.dashboard` | `resources/views/livewire/dashboard.blade.php:1` |
| `page:livewire::App\Livewire\Dashboard` | `app/Livewire/Dashboard.php:5` |

### `controller_action`

| id | defined at |
|---|---|
| `controller_action:App\Http\Controllers\PingController@__invoke` | `app/Http/Controllers/PingController.php:7` |

## Edges

### `renders`

| from | to |
|---|---|
| `route:GET:/dashboard` | `page:livewire::App\Livewire\Dashboard` |
| `route:GET:/reports` | `page:livewire::App\Filament\Pages\Reports` |
| `route:GET:/settings` | `page:livewire::App\Http\Livewire\Settings` |

### `handled_by`

| from | to |
|---|---|
| `route:GET:/ping` | `controller_action:App\Http\Controllers\PingController@__invoke` |
