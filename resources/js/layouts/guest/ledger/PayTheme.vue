<script setup lang="ts">
import { useSlots } from 'vue'
import BrandMark from '@/components/guest/BrandMark.vue'
import StatusPill from '@/components/guest/StatusPill.vue'
import TrustNote from '@/components/guest/TrustNote.vue'
import { brandPalette, mix } from '@/lib/brandPalette'
import { useGuestOrder } from '@/lib/guestOrder'
import type { PayThemeProps } from '@/types/guest'

const props = defineProps<PayThemeProps>()

/** Success, Failed and Unavailable fill the headline slot; the pay pages do not. */
const isResult = !!useSlots().headline
const order = useGuestOrder(props)

const palette = brandPalette(props.brand)
const rootStyle = {
    ...palette.vars,
    '--brand-primary': props.brand.primary_color,
    '--brand-secondary': props.brand.secondary_color ?? props.brand.primary_color,
    '--ledger-brand': palette.primary,
    '--ledger-ink': palette.primaryInk,
    '--ledger-tint': mix(palette.primary, '#ffffff', 10),
}
</script>

<template>
    <div data-guest-root data-guest-themed data-guest-theme="ledger" :data-brand="brand.slug" :style="rootStyle" class="ledger-pay" :class="{ wide }">
        <div data-proof-end class="sheet" :class="{ narrow: isResult }">
            <header>
                <div class="who">
                    <BrandMark :brand="brand" plate />
                    <p v-if="order?.paid" class="kind">Payment receipt</p>
                </div>
                <div v-if="order?.paid" class="stamp">Paid</div>
                <div v-else-if="order" class="code">
                    <span v-if="order.code">{{ order.code }}</span>
                    <StatusPill v-if="order.status" :status="order.status" />
                </div>
            </header>

            <div v-if="order && !order.paid && order.amount" class="items">
                <div class="items-head"><span>Description</span><span>Amount</span></div>
                <div class="item">
                    <span>
                        <strong>{{ order.service ?? order.package ?? 'Payment' }}</strong>
                        <span v-if="order.service && order.package" class="package">{{ order.package }}</span>
                    </span>
                    <span class="mono">{{ order.amount }}</span>
                </div>
                <div class="total">
                    <span>{{ order.totalLabel }}</span>
                    <span class="mono figure">{{ order.amount }}</span>
                </div>
            </div>

            <main :class="{ plain: isResult && (!order || order.paid) }">
                <slot name="headline" />
                <slot />
                <div v-if="order?.paid && order.amount" class="total paid">
                    <span>{{ order.totalLabel }}</span>
                    <span class="mono figure">{{ order.amount }}</span>
                </div>
                <TrustNote :provider="provider" class="mt-6 text-[#4f5968]" />
            </main>
        </div>
    </div>
</template>

<style scoped>
.ledger-pay {
    --guest-control-height: 48px;
    --guest-control-border: 1px solid #a8b1bd;
    --guest-control-radius: 4px;
    --guest-button-height: 52px;
    --guest-button-radius: 4px;
    font-family: 'IBM Plex Sans', ui-sans-serif, system-ui, sans-serif;
    --guest-headline-align: flex-start;
    --guest-headline-text-align: left;
    --guest-heading: #17202e;
    --guest-heading-size: 30px;
    --guest-heading-weight: 600;
    --guest-heading-tracking: -0.01em;
    --guest-subtext: #4f5968;
    --guest-subtext-size: 15px;
    --guest-subtext-width: none;
    --guest-code-flow: row wrap;
    --guest-code-align: baseline;
    --guest-code-text-align: left;
    --guest-code-rule: 2px solid #17202e;
    --guest-code-padding: 20px 0;
    --guest-code-gap: 0;
    --guest-code-font: 'IBM Plex Mono', monospace;
    --guest-code-weight: 600;
    --guest-code-size: 28px;
    min-height: 100svh;
    display: flex;
    flex-direction: column;
    align-items: center;
    padding: 24px 12px;
    background: var(--ledger-tint);
    color: #17202e;
}

.sheet {
    --pad: 20px;
    width: 100%;
    max-width: 720px;
    border-top: 8px solid var(--ledger-brand);
    background: #ffffff;
    box-shadow:
        0 1px 2px rgba(22, 36, 31, 0.12),
        0 18px 40px rgba(22, 36, 31, 0.08);
}

.wide .sheet {
    max-width: 760px;
}

.sheet.narrow {
    max-width: 600px;
}

header {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: flex-start;
    gap: 16px 20px;
    padding: 28px var(--pad) 24px;
}

.who {
    min-width: 0;
    font-size: 22px;
}

.kind {
    margin-top: 4px;
    color: #4f5968;
    font-size: 14px;
}

.code {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px 12px;
    font-family: 'IBM Plex Mono', monospace;
    font-size: 15px;
    font-weight: 600;
}

.stamp {
    padding: 6px 16px;
    border: 3px solid var(--ledger-ink);
    border-radius: 6px;
    color: var(--ledger-ink);
    font-family: 'IBM Plex Mono', monospace;
    font-size: 22px;
    font-weight: 600;
    line-height: 1.4;
    transform: rotate(-6deg);
}

.items {
    padding: 0 var(--pad);
}

.items-head {
    display: flex;
    justify-content: space-between;
    padding: 10px 0;
    border-top: 2px solid #17202e;
    border-bottom: 1px solid #dadfe6;
    color: #4f5968;
    font-size: 13px;
    font-weight: 600;
}

.item {
    display: flex;
    justify-content: space-between;
    gap: 20px;
    padding: 18px 0;
    border-bottom: 1px solid #dadfe6;
    font-size: 16px;
}

.package {
    display: block;
    color: #4f5968;
    font-size: 14px;
}

.mono {
    font-family: 'IBM Plex Mono', monospace;
    white-space: nowrap;
}

.total {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: baseline;
    gap: 4px 20px;
    padding: 20px 0 28px;
    font-weight: 600;
}

.total.paid {
    padding: 4px 0 0;
}

.figure {
    color: var(--ledger-ink);
    font-size: clamp(24px, 7vw, 34px);
}

main {
    padding: 32px var(--pad) 36px;
    border-top: 1px dashed #a8b1bd;
    background: #f7f8fa;
}

main.plain {
    padding-top: 12px;
    border-top: 0;
    background: #ffffff;
}

@media (min-width: 640px) {
    .ledger-pay {
        padding: 56px 20px;
    }

    .sheet {
        --pad: 44px;
    }
}
</style>
