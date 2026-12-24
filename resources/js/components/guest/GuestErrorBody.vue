<script setup lang="ts">
/** Icon, error number and buttons, placed inside a theme's login layout. */
defineProps<{ status: number }>()
</script>

<template>
    <div class="flex flex-col gap-6">
        <div class="flex items-center gap-4">
            <slot name="icon" />
            <span class="text-sm font-semibold text-slate-600">Error {{ status }}</span>
        </div>
        <div class="flex flex-col gap-2.5"><slot /></div>
    </div>
</template>
