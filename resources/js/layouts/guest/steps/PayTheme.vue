<script setup lang="ts">
import { computed, useSlots } from 'vue'
import BrandMark from '@/components/guest/BrandMark.vue'
import OrderRows from '@/components/guest/OrderRows.vue'
import TrustNote from '@/components/guest/TrustNote.vue'
import { brandPalette, mix } from '@/lib/brandPalette'
import { useGuestOrder } from '@/lib/guestOrder'
import type { PayThemeProps } from '@/types/guest'
import StepRow from './StepRow.vue'

const props = defineProps<PayThemeProps>()

/** Success, Failed and Unavailable fill the headline slot; the pay pages do not. */
const isResult = !!useSlots().headline
const order = useGuestOrder(props)

const palette = brandPalette(props.brand)

/** Which path to draw. A cancelled or expired link, or a page with no payment, has no path. */
const view = computed<'pay' | 'paid' | 'failed' | 'plain'>(() => {
    if (!isResult) {
        return order.value ? 'pay' : 'plain'
    }

    if (order.value?.paid) {
        return 'paid'
    }

    return order.value?.status === 'failed' ? 'failed' : 'plain'
})

const contentStep = computed(() => {
    switch (view.value) {
        case 'pay':
            return { number: 2, state: 'current', title: 'Pay securely' }
        case 'paid':
            return { number: 3, state: 'done', title: 'Your receipt', last: true }
        case 'failed':
            return { number: 2, state: 'failed', title: 'Payment' }
        default:
            return {}
    }
})

const rootStyle = {
    ...palette.vars,
    '--brand-primary': props.brand.primary_color,
    '--brand-secondary': props.brand.secondary_color ?? props.brand.primary_color,
    '--steps-brand': palette.primary,
    '--steps-text': palette.onPrimary,
    '--steps-soft': palette.onPrimarySoft,
    '--steps-tint': mix(palette.primary, '#ffffff', 7),
}
</script>

<template>
    <div data-guest-root data-guest-themed data-guest-theme="steps" :data-brand="brand.slug" :style="rootStyle" class="steps-pay" :class="{ wide }">
        <header>
            <div class="bar">
                <div class="who"><BrandMark :brand="brand" plate /></div>
                <TrustNote :provider="provider" class="text-[#4f5968]" />
            </div>
        </header>

        <div class="path">
            <StepRow v-if="view !== 'plain'" :number="1" :state="view === 'pay' ? 'current' : 'done'" :title="view === 'pay' ? 'Review your order' : 'Order reviewed'">
                <div v-if="order && !order.paid" class="card order">
                    <OrderRows :order="order" />
                    <div v-if="order.amount" class="total">
                        <span>{{ order.totalLabel }}</span>
                        <span class="figure">{{ order.amount }}</span>
                    </div>
                </div>
            </StepRow>
            <StepRow v-if="view === 'paid'" :number="2" state="done" :title="order?.amount ? `Paid ${order.amount}` : 'Paid'" />

            <!-- The step in view holds the page itself. With no path it is one plain card. -->
            <component :is="view === 'plain' ? 'div' : StepRow" v-bind="contentStep">
                <slot name="headline" />
                <div v-if="view === 'plain' && order" class="card order mb-5">
                    <OrderRows :order="order" />
                    <div v-if="order.amount" class="total">
                        <span>{{ order.totalLabel }}</span>
                        <span class="figure">{{ order.amount }}</span>
                    </div>
                </div>
                <main data-proof-end class="card">
                    <slot />
                    <div v-if="order?.paid && order.amount" class="total">
                        <span>{{ order.totalLabel }}</span>
                        <span class="figure">{{ order.amount }}</span>
                    </div>
                </main>
            </component>

            <StepRow v-if="view === 'pay' || view === 'failed'" :number="3" state="next" title="Get your receipt" last />
        </div>
    </div>
</template>

<style scoped>
.steps-pay {
    --guest-control-height: 50px;
    --guest-control-border: 1px solid #a8b1bd;
    --guest-control-radius: 8px;
    --guest-button-height: 54px;
    --guest-button-radius: 8px;
    font-family: 'DM Sans', ui-sans-serif, system-ui, sans-serif;
    --guest-headline-align: flex-start;
    --guest-headline-text-align: left;
    --guest-headline-gap: 20px;
    --guest-heading: #17202e;
    --guest-heading-size: clamp(26px, 6vw, 32px);
    --guest-heading-tracking: -0.02em;
    --guest-subtext: #4f5968;
    --guest-subtext-size: 16px;
    --guest-subtext-width: none;
    --guest-seal-background: #ffffff;
    --guest-code-flow: row wrap;
    --guest-code-text-align: left;
    --guest-code-background: var(--steps-brand);
    --guest-code-color: var(--steps-text);
    --guest-code-label: var(--steps-soft);
    --guest-code-radius: 10px;
    --guest-code-padding: 20px;
    --guest-code-gap: 8px;
    --guest-code-size: 28px;
    --guest-receipt-rule: 0;
    --guest-row-size: 16px;
    min-height: 100svh;
    background: var(--steps-tint);
    color: #17202e;
}

header {
    padding: 20px;
    border-bottom: 1px solid #dadfe6;
    background: #ffffff;
}

.bar {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: center;
    gap: 10px 16px;
    max-width: 680px;
    margin: 0 auto;
}

.who {
    min-width: 0;
    font-size: 20px;
}

.path {
    max-width: 680px;
    margin: 0 auto;
    padding: 32px 16px 56px;
}

.wide .path,
.wide .bar {
    max-width: 820px;
}

.card {
    padding: 20px;
    border: 1px solid #dadfe6;
    border-radius: 14px;
    background: #ffffff;
}

.order {
    padding-top: 6px;
}

.total {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: baseline;
    gap: 4px 20px;
    padding-top: 18px;
    font-size: 17px;
    font-weight: 600;
}

main .total {
    padding-top: 0;
}

.figure {
    font-size: clamp(24px, 7vw, 32px);
    font-weight: 700;
    letter-spacing: -0.02em;
}

@media (min-width: 640px) {
    .path {
        padding: 40px 20px 56px;
    }

    .card {
        padding: 24px;
    }

    .order {
        padding-top: 8px;
    }
}
</style>
