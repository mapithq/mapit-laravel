<script setup>
import { Link, Form, router } from '@inertiajs/vue3'
import AppLayout from '../../Layouts/AppLayout.vue'

const props = defineProps(['id', 'base'])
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
    </AppLayout>
</template>
