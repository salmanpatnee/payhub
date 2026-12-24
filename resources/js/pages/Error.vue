<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3'
import { AlertTriangle, ArrowLeft, Construction, ServerCrash, ShieldAlert, SearchX } from 'lucide-vue-next'
import { computed } from 'vue'
import type { Component } from 'vue'
import { Button } from '@/components/ui/button'
import { activeGuestTheme } from '@/lib/guestTheme'
import { home } from '@/routes'

const props = defineProps<{
    status: number
}>()

type ErrorConfig = {
    icon: typeof AlertTriangle
    circleClass: string
    iconClass: string
    title: string
    description: string
}

const configs: Record<number, ErrorConfig> = {
    404: {
        icon: SearchX,
        circleClass: 'bg-slate-100',
        iconClass: 'text-slate-500',
        title: 'Page not found',
        description: "The page you're looking for doesn't exist or may have been moved.",
    },
    403: {
        icon: ShieldAlert,
        circleClass: 'bg-amber-50',
        iconClass: 'text-amber-500',
        title: 'Access denied',
        description: "You don't have permission to view this page. Contact an administrator if you think this is a mistake.",
    },
    500: {
        icon: ServerCrash,
        circleClass: 'bg-red-50',
        iconClass: 'text-red-500',
        title: 'Something went wrong',
        description: 'An unexpected error occurred on our end. Please try again in a moment.',
    },
    503: {
        icon: Construction,
        circleClass: 'bg-blue-50',
        iconClass: 'text-blue-500',
        title: 'Down for maintenance',
        description: 'This page is temporarily unavailable while we perform maintenance. Please check back shortly.',
    },
}

const defaultConfig: ErrorConfig = {
    icon: AlertTriangle,
    circleClass: 'bg-slate-100',
    iconClass: 'text-slate-500',
    title: 'Unexpected error',
    description: 'Something unexpected happened.',
}

const config = computed(() => configs[props.status] ?? defaultConfig)

// The look lives in layouts/guest/{theme}/ErrorTheme.vue (spec 0023).
const theme = activeGuestTheme(
    import.meta.glob<Component>('../layouts/guest/*/ErrorTheme.vue', { eager: true, import: 'default' }),
)

const BUTTON =
    'bg-[var(--guest-button,#F26522)] text-[color:var(--guest-button-text,#fff)] hover:bg-[var(--guest-button,#F26522)]/90 focus-visible:ring-[var(--guest-button,#F26522)]/50 font-semibold'

const page = usePage()
const isAuthenticated = computed(() => !!page.props.auth?.user)

function goBack() {
    window.history.back()
}
</script>

<template>
    <Head :title="`${config.title} — Error ${status}`" />

    <component :is="theme" :status="status" :title="config.title" :description="config.description">
        <template #icon>
            <div class="flex h-18 w-18 items-center justify-center rounded-full" :class="config.circleClass">
                <component :is="config.icon" class="size-9" :class="config.iconClass" />
            </div>
        </template>

        <Button v-if="isAuthenticated" as-child size="lg" class="w-full" :class="BUTTON">
            <Link :href="home()">Go to Dashboard</Link>
        </Button>
        <Button
            size="lg"
            :variant="isAuthenticated ? 'outline' : undefined"
            class="w-full"
            :class="!isAuthenticated && BUTTON"
            @click="goBack"
        >
            <ArrowLeft class="size-4" />
            Go back
        </Button>
    </component>
</template>
