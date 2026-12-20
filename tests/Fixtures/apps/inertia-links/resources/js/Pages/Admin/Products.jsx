import { Link, router } from '@inertiajs/react'

export default function Products() {
    return (
        <>
            <Link href="settings">Settings</Link>
            <button onClick={() => router.visit('settings')}>Open settings</button>
        </>
    )
}
