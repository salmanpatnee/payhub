<script setup lang="ts">
import { useSlots } from 'vue'
import BrandMark from '@/components/guest/BrandMark.vue'
import OrderRows from '@/components/guest/OrderRows.vue'
import TrustNote from '@/components/guest/TrustNote.vue'
import { brandPalette, mix, readableOn } from '@/lib/brandPalette'
import { useGuestOrder } from '@/lib/guestOrder'
import type { PayThemeProps } from '@/types/guest'

const props = defineProps<PayThemeProps>()

/** Success, Failed and Unavailable fill the headline slot; the pay pages do not. */
const isResult = !!useSlots().headline
const order = useGuestOrder(props)

const palette = brandPalette(props.brand)
const page = mix(palette.primary, '#05070b', 38)
const panel = mix(palette.primary, '#05070b', 66)
const panelText = readableOn(panel)
const rootStyle = {
    ...palette.vars,
    '--brand-primary': props.brand.primary_color,
    '--brand-secondary': props.brand.secondary_color ?? props.brand.primary_color,
    '--midnight-page': page,
    '--midnight-soft': readableOn(page, '#cbd2dd'),
    '--midnight-tint': mix(palette.primary, '#ffffff', 9),
    '--midnight-panel': panel,
    '--midnight-panel-text': panelText,
    '--midnight-amount': readableOn(panel, mix(palette.primary, '#ffffff', 28), panelText),
    '--guest-order-label': readableOn(panel, mix(panelText, panel, 80), panelText),
    '--guest-order-value': panelText,
    '--guest-order-rule': mix(panelText, panel, 24),
}
</script>

<template>
    <div data-guest-root data-guest-themed data-guest-theme="midnight" :data-brand="brand.slug" :style="rootStyle" class="midnight-pay" :class="{ wide }">
        <header>
            <BrandMark :brand="brand" plate />
            <span v-if="order?.code" class="soft">Order {{ order.code }}</span>
        </header>

        <div class="columns" :class="{ result: isResult }">
            <div class="side">
                <slot name="headline" />
                <p v-if="order?.paid && order.amount" class="sentence">
                    {{ brand.name }} has received your payment of <strong>{{ order.amount }}</strong
                    >.
                </p>
                <aside v-if="order && !order.paid" class="panel">
                    <template v-if="order.amount">
                        <p class="panel-label">{{ order.totalLabel }}</p>
                        <p class="amount">{{ order.amount }}</p>
                    </template>
                    <OrderRows :order="order" class="rows" />
                    <TrustNote :provider="provider" class="panel-label mt-6" />
                </aside>
                <TrustNote v-else :provider="provider" class="soft mt-8" />
            </div>
            <main data-proof-end><slot /></main>
        </div>
    </div>
</template>

<style scoped>
.midnight-pay {
    --guest-control-height: 50px;
    --guest-control-border: 1px solid #a8b1bd;
    --guest-control-radius: 12px;
    --guest-button-height: 54px;
    --guest-button-radius: 27px;
    font-family: 'Sora', ui-sans-serif, system-ui, sans-serif;
    --guest-headline-align: flex-start;
    --guest-headline-text-align: left;
    --guest-headline-gap: 0;
    --guest-heading: #ffffff;
    --guest-heading-size: clamp(34px, 5vw, 56px);
    --guest-heading-weight: 600;
    --guest-heading-tracking: -0.02em;
    --guest-heading-leading: 1.1;
    --guest-subtext: var(--midnight-soft);
    --guest-subtext-size: 17px;
    --guest-subtext-width: 44ch;
    --guest-subtext-margin: 0;
    --guest-seal-background: #ffffff;
    --guest-code-background: var(--midnight-tint);
    --guest-code-radius: 18px;
    --guest-code-padding: 22px;
    --guest-receipt-rule: 0;
    min-height: 100svh;
    background: var(--midnight-page);
    color: #ffffff;
}

header {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    padding: 24px 20px;
    font-size: 19px;
}

.soft {
    color: var(--midnight-soft);
    font-size: 14px;
}

.columns {
    display: flex;
    flex-direction: column;
    gap: 24px;
    width: 100%;
    max-width: 1120px;
    margin: 0 auto;
    padding: 8px 16px 56px;
}

.wide .columns {
    max-width: 1180px;
}

.side {
    min-width: 0;
}

.sentence {
    margin-top: 12px;
    color: var(--midnight-soft);
    font-size: 17px;
    line-height: 1.6;
}

.sentence strong {
    color: #ffffff;
    font-weight: 600;
}

.panel {
    padding: 28px 24px;
    border-radius: 28px;
    background: var(--midnight-panel);
    color: var(--midnight-panel-text);
}

.result .panel {
    margin-top: 28px;
}

.panel-label {
    color: var(--guest-order-label);
    font-size: 15px;
}

.amount {
    margin: 8px 0 20px;
    color: var(--midnight-amount);
    font-size: clamp(32px, 9vw, 44px);
    font-weight: 600;
    letter-spacing: -0.02em;
    line-height: 1.15;
}

.rows {
    border-top: 1px solid var(--guest-order-rule);
}

main {
    min-width: 0;
    padding: 28px 20px;
    border-radius: 28px;
    background: #ffffff;
    color: #17202e;
}

@media (min-width: 640px) {
    header {
        padding: 28px 40px;
    }

    .panel {
        padding: 32px;
    }

    main {
        padding: 40px;
    }
}

/* Side by side only when the form keeps its full width; wide provider frames need a larger screen. */
@media (min-width: 1024px) {
    .midnight-pay:not(.wide) .columns {
        flex-direction: row;
        align-items: flex-start;
        gap: 32px;
        padding: 24px 20px 64px;
    }

    .midnight-pay:not(.wide) .side {
        flex: 1 1 340px;
        order: 2;
    }

    .midnight-pay:not(.wide) main {
        flex: 999 1 592px;
    }

    .midnight-pay .columns.result {
        align-items: center;
        gap: 72px;
        padding-top: 40px;
    }

    .midnight-pay:not(.wide) .result .side {
        flex: 1 1 0;
        order: 0;
    }

    .midnight-pay:not(.wide) .result main {
        flex: 1 1 0;
    }
}

@media (min-width: 1200px) {
    .midnight-pay.wide .columns {
        flex-direction: row;
        align-items: flex-start;
    }

    .midnight-pay.wide .side {
        flex: 1 1 320px;
        order: 2;
    }

    .midnight-pay.wide main {
        flex: 0 0 752px;
    }
}
</style>
