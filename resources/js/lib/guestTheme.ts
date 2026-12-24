import { usePage } from '@inertiajs/vue3'
import type { Component } from 'vue'

/**
 * Picks the active theme's file (spec 0023). `files` is an eager glob keyed by path. Call it once in setup and
 * keep the plain value: a theme change must never rebuild a page a client has open.
 */
export function activeGuestTheme(files: Record<string, Component>): Component {
    const wanted = String(usePage().props.guestTheme ?? 'classic')
    const find = (name: string) => Object.entries(files).find(([path]) => path.includes(`/guest/${name}/`))?.[1]

    return (find(wanted) ?? find('classic')) as Component
}
