<script setup lang="ts">
import type { GuestBrand } from '@/types/guest'

/**
 * The brand logo, or its name when there is no logo. Logos are made to sit on the brand's main color (the
 * classic side panel), so `plate` gives them that color behind when a theme shows them on white or black.
 */
defineProps<{
    brand: Pick<GuestBrand, 'name' | 'logo_url' | 'primary_color'>
    plate?: boolean
}>()
</script>

<template>
    <span v-if="brand.logo_url && plate" class="inline-flex rounded-md px-3 py-2" :style="{ background: brand.primary_color }">
        <img :src="brand.logo_url" :alt="brand.name" class="h-auto max-h-14 w-auto max-w-[160px] object-contain" />
    </span>
    <img
        v-else-if="brand.logo_url"
        :src="brand.logo_url"
        :alt="brand.name"
        class="h-auto max-h-24 w-auto max-w-[180px] object-contain"
    />
    <span v-else class="leading-tight font-bold break-words">{{ brand.name }}</span>
</template>
