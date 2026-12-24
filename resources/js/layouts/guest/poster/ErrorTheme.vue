<script setup lang="ts">
import GuestErrorBody from '@/components/guest/GuestErrorBody.vue'
import type { ErrorThemeProps } from '@/types/guest'
import AuthTheme from './AuthTheme.vue'

defineProps<ErrorThemeProps>()
</script>

<template>
    <AuthTheme :title="title" :description="description">
        <GuestErrorBody :status="status">
            <template #icon><slot name="icon" /></template>
            <slot />
        </GuestErrorBody>
    </AuthTheme>
</template>
