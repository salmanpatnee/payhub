<script setup lang="ts">
import type { GuestPayment } from '@/types/guest'

defineProps<{ status: NonNullable<GuestPayment['status']> }>()

const LOOK = {
    pending: { label: 'Pending', class: 'bg-amber-100 text-amber-900' },
    completed: { label: 'Paid', class: 'bg-green-100 text-green-900' },
    failed: { label: 'Failed', class: 'bg-red-100 text-red-900' },
}
</script>

<template>
    <span class="inline-flex shrink-0 items-center gap-1.5 rounded-full px-2.5 py-1 text-xs leading-none font-semibold whitespace-nowrap" :class="LOOK[status].class">
        <span class="size-1.5 rounded-full bg-current" aria-hidden="true"></span>
        {{ LOOK[status].label }}
    </span>
</template>
