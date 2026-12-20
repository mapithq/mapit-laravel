<script setup>
import { Link, Form, router } from '@inertiajs/vue3'
import AppLayout from '../../Layouts/AppLayout.vue'

const props = defineProps(['id', 'base'])

function save() {
    router.post('settings')
}

function track() {
    console.log('opened')
}

// A listener for every visit, not something a person clicks: no element (ADR 0027).
router.on('before', () => router.post('/admin/settings'))
</script>

<template>
    <AppLayout>
        <Link href="settings">Settings</Link>
        <Link href="./settings?tab=team">Team settings</Link>
        <Link href="../settings">Account settings</Link>
        <button @click="router.visit('settings')">Open settings</button>
        <Form action="settings" method="post">
            <button type="submit">Save</button>
        </Form>
        <Link href="missing">Missing</Link>
        <Link :href="`reports/${id}`">Report</Link>
        <Link :href="`${base}/edit`">Edit</Link>
        <a href="settings">Plain settings</a>
        <a href="#" @click.prevent="save">Save settings</a>
        <a href="/admin/settings" @click="track">Tracked settings</a>
        <a href="/admin/settings" @click.prevent>Not followed</a>
        <a href="https://example.com/docs">Docs</a>
    </AppLayout>
</template>
