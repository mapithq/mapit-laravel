<script>
    import { Link, inertia } from '@inertiajs/svelte'
</script>

<Link href="settings">Settings</Link>
<a href="settings" use:inertia>Plain settings</a>
<button use:inertia={{ href: 'settings' }}>Open settings</button>
