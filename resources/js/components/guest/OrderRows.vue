<script setup lang="ts">
import StatusPill from '@/components/guest/StatusPill.vue'
import type { useGuestOrder } from '@/lib/guestOrder'

/** Order details as label and value lines. Colors come from the theme's `--guest-*` variables. */
defineProps<{ order: NonNullable<ReturnType<typeof useGuestOrder>['value']> }>()
</script>

<template>
    <dl class="order-rows">
        <div v-if="order.status" class="order-row">
            <dt>Status</dt>
            <dd><StatusPill :status="order.status" /></dd>
        </div>
        <div v-for="row in order.rows" :key="row.label" class="order-row">
            <dt>{{ row.label }}</dt>
            <dd>{{ row.value }}</dd>
        </div>
    </dl>
</template>

<style scoped>
.order-rows {
    margin: 0;
}

.order-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 20px;
    padding: 14px 0;
    border-bottom: 1px solid var(--guest-order-rule, #dadfe6);
    font-size: var(--guest-row-size, 15px);
}

.order-row dt {
    flex-shrink: 0;
    color: var(--guest-order-label, #4f5968);
}

.order-row dd {
    min-width: 0;
    margin: 0;
    color: var(--guest-order-value, #17202e);
    font-weight: 600;
    text-align: right;
    overflow-wrap: anywhere;
}
</style>
