<script setup>
import { Link, router } from '@inertiajs/vue3'
</script>

<template>
    <Link href="/files/terms.pdf">Terms</Link>
    <Link href="/files/price-list.pdf?v=2">Price list</Link>
    <Link href="/storage/reports/latest">Latest report</Link>
    <Link href="/uploads/old.zip" method="delete">Delete archive</Link>
    <button @click="router.visit('/files/terms.pdf')">Open terms</button>
    <Link href="/reports/orders.csv">Export</Link>
    <Link href="/orders">Orders</Link>
    <Link href="/suppliers">Suppliers</Link>
</template>
