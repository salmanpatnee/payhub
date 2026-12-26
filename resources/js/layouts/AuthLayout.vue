<script setup lang="ts">
import type { Component } from 'vue';
import { activeGuestTheme } from '@/lib/guestTheme';
import type { AuthThemeProps } from '@/types/guest';

// Entry point of the login pages (spec 0023). The look lives in layouts/guest/{theme}/AuthTheme.vue.
const { title = '', description = '' } = defineProps<AuthThemeProps>();

const theme = activeGuestTheme(
    import.meta.glob<Component>('./guest/*/AuthTheme.vue', {
        eager: true,
        import: 'default',
    }),
);
</script>

<template>
    <component :is="theme" :title="title" :description="description">
        <slot />
    </component>
</template>
