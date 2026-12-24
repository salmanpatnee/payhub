<script setup lang="ts">
import { computed } from 'vue'
import BrandMark from '@/components/guest/BrandMark.vue'
import TrustNote from '@/components/guest/TrustNote.vue'
import { useGuestOrder } from '@/lib/guestOrder'
import type { PayThemeProps } from '@/types/guest'

const props = defineProps<PayThemeProps>()
const order = useGuestOrder(props, { spaced: true })

const statusConfig = computed(() => {
    const s = props.payment?.status

    if (s === 'completed') {
return {
        label: 'Paid',
        dot: '#4ade80',
        style: 'background: rgba(74,222,128,0.15); color: #bbf7d0; border: 1px solid rgba(74,222,128,0.3);',
    }
}

    if (s === 'failed') {
return {
        label: 'Failed',
        dot: '#f87171',
        style: 'background: rgba(248,113,113,0.15); color: #fecaca; border: 1px solid rgba(248,113,113,0.3);',
    }
}

    return {
        label: 'Pending',
        dot: '#fbbf24',
        style: 'background: rgba(251,191,36,0.15); color: #fde68a; border: 1px solid rgba(251,191,36,0.3);',
    }
})
</script>

<template>
    <div
        data-guest-root
        data-guest-theme="classic"
        :data-brand="brand.slug"
        :style="`--brand-primary: ${brand.primary_color}; --brand-secondary: ${brand.secondary_color}`"
        class="min-h-svh flex flex-col lg:flex-row"
    >
        <!-- Sidebar -->
        <aside class="brand-sidebar relative overflow-hidden text-white flex-shrink-0 lg:w-96 lg:sticky lg:top-0 lg:h-svh flex flex-col">
            <div class="relative z-10 flex flex-col flex-1 p-8 lg:p-10 min-h-full">

                <!-- Brand identity -->
                <div class="brand-header mb-8 lg:mb-10">
                    <BrandMark :brand="brand" class="classic-brand" />
                </div>

                <!-- Payment summary -->
                <template v-if="payment">
                    <div class="summary-card flex flex-col gap-5 flex-1">
                        <!-- Status -->
                        <div v-if="payment.status">
                            <span
                                :style="statusConfig.style"
                                class="status-pill"
                            >
                                <span :style="`background: ${statusConfig.dot}`" class="status-dot"></span>
                                {{ statusConfig.label }}
                            </span>
                        </div>

                        <!-- Order code -->
                        <div v-if="order?.code">
                            <p class="field-label">Order Code</p>
                            <p class="field-value ref-code mt-1">
                                {{ order.code }}
                            </p>
                        </div>

                        <!-- Service -->
                        <div v-if="payment.service">
                            <p class="field-label">Service</p>
                            <p class="field-value mt-1">{{ payment.service }}</p>
                        </div>

                        <!-- Package -->
                        <div v-if="payment.package">
                            <p class="field-label">Package</p>
                            <p class="field-value mt-1">{{ payment.package }}</p>
                        </div>

                        <!-- Push amount to bottom -->
                        <div class="flex-1"></div>

                        <!-- Amount hero -->
                        <div v-if="order?.amount" class="pt-5 border-t border-white/10">
                            <p class="field-label mb-2">Total due</p>
                            <p class="amount-hero">{{ order.amount }}</p>
                        </div>
                    </div>
                </template>

                <div v-else class="flex-1"></div>

                <!-- Trust footer -->
                <footer class="mt-auto pt-7 border-t border-white/10">
                    <TrustNote variant="rows" :provider="provider" />
                </footer>
            </div>
        </aside>

        <!-- Main content -->
        <main class="form-panel flex-1 flex flex-col items-center px-6 lg:px-14" :class="tight ? 'justify-start pt-4 pb-8' : 'justify-center py-14'">
            <div class="w-full" :class="wide ? 'max-w-2xl' : 'max-w-lg'">
                <slot name="headline" />
                <slot />
            </div>
        </main>
    </div>
</template>

<style scoped>
.brand-sidebar {
    background:
        radial-gradient(ellipse 80% 55% at 5% 5%, rgba(255,255,255,0.14) 0%, transparent 100%),
        radial-gradient(ellipse 65% 50% at 95% 95%, rgba(0,0,0,0.28) 0%, transparent 100%),
        var(--brand-primary);
    animation: sidebarIn 0.48s cubic-bezier(0.22, 1, 0.36, 1) both;
}

/* Subtle dot-grid texture */
.brand-sidebar::before {
    content: '';
    position: absolute;
    inset: 0;
    background-image: radial-gradient(circle, rgba(255,255,255,0.065) 1px, transparent 1px);
    background-size: 22px 22px;
    pointer-events: none;
    z-index: 0;
}

.form-panel {
    background: #f8fafc;
    animation: panelIn 0.48s cubic-bezier(0.22, 1, 0.36, 1) 0.1s both;
}

.brand-header {
    animation: fadeDown 0.4s ease-out 0.15s both;
}

@keyframes sidebarIn {
    from { opacity: 0; transform: translateX(-24px); }
    to   { opacity: 1; transform: translateX(0); }
}

@keyframes panelIn {
    from { opacity: 0; transform: translateY(16px); }
    to   { opacity: 1; transform: translateY(0); }
}

@keyframes fadeDown {
    from { opacity: 0; transform: translateY(-8px); }
    to   { opacity: 1; transform: translateY(0); }
}

/* Glass summary card */
.summary-card {
    background: rgba(0, 0, 0, 0.18);
    border: 1px solid rgba(255, 255, 255, 0.1);
    border-radius: 16px;
    padding: 1.375rem 1.5rem;
}

.status-pill {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    font-size: 10.5px;
    font-weight: 700;
    letter-spacing: 0.055em;
    text-transform: uppercase;
    padding: 3px 10px 3px 8px;
    border-radius: 999px;
    flex-shrink: 0;
}

.status-dot {
    width: 5px;
    height: 5px;
    border-radius: 50%;
    flex-shrink: 0;
}

.field-label {
    font-size: 10px;
    font-weight: 700;
    letter-spacing: 0.1em;
    text-transform: uppercase;
    color: rgba(255, 255, 255, 0.65);
}

.field-value {
    font-size: 14px;
    font-weight: 500;
    color: rgba(255, 255, 255, 0.92);
    line-height: 1.45;
    text-transform: capitalize;
}

.field-value.ref-code {
    font-family: 'SFMono-Regular', 'Consolas', 'Liberation Mono', monospace;
    font-size: 15px;
    font-weight: 700;
    letter-spacing: 0.06em;
    text-transform: none;
}

.amount-hero {
    font-size: clamp(2rem, 4.5vw, 2.75rem);
    font-weight: 800;
    letter-spacing: -0.035em;
    line-height: 1.05;
    color: #ffffff;
}

/* A brand with no logo shows its name in the size the panel always had. */
span.classic-brand {
    font-size: 1.5rem;
    letter-spacing: -0.025em;
}

img.classic-brand {
    max-height: none;
}
</style>
