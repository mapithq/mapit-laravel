<script setup>
import { Link } from '@inertiajs/vue3'
import AppLayout from '../Layouts/AppLayout.vue'
import Panel1 from '../Components/Panel1.vue'
</script>

<template>
    <AppLayout>
        <Link href="settings">Settings</Link>
        <Panel1 />
    </AppLayout>
</template>
