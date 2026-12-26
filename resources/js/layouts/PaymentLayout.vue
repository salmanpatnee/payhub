<script setup lang="ts">
import type { Component } from 'vue'
import { activeGuestTheme } from '@/lib/guestTheme'
import type { PayThemeProps } from '@/types/guest'

// Entry point of every pay and result page (spec 0023). The look lives in layouts/guest/{theme}/PayTheme.vue.
const props = defineProps<PayThemeProps>()

// Normal imports on purpose: some pages mount card fields at once and need the layout to be there.
const theme = activeGuestTheme(
    import.meta.glob<Component>('./guest/*/PayTheme.vue', { eager: true, import: 'default' }),
)
</script>

<template>
    <component :is="theme" v-bind="props">
        <!-- Result pages put their icon, title and short text here, so a theme can place them apart. -->
        <template v-if="$slots.headline" #headline><slot name="headline" /></template>
        <slot />
    </component>
</template>
