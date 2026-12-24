<script setup lang="ts">
import { useSlots } from 'vue'
import BrandMark from '@/components/guest/BrandMark.vue'
import OrderRows from '@/components/guest/OrderRows.vue'
import TrustNote from '@/components/guest/TrustNote.vue'
import { brandPalette } from '@/lib/brandPalette'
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
    '--poster-brand': palette.primary,
    '--poster-text': palette.onPrimary,
    '--poster-soft': palette.onPrimarySoft,
}
</script>

<template>
    <div data-guest-root data-guest-themed data-guest-theme="poster" :data-brand="brand.slug" :style="rootStyle" class="poster-pay" :class="{ wide }">
        <header>
            <BrandMark :brand="brand" plate />
            <span v-if="order?.code">{{ order.code }}</span>
        </header>

        <div v-if="!isResult && order?.amount" class="block">
            <p class="label">{{ order.totalLabel }}</p>
            <p class="amount">{{ order.amount }}</p>
        </div>

        <div class="columns" :class="{ result: isResult }">
            <div v-if="isResult" class="half">
                <slot name="headline" />
                <p v-if="order?.paid && order.amount" class="sentence">{{ order.amount }} received. Thank you.</p>
            </div>
            <aside v-else-if="order">
                <h2>Your order</h2>
                <OrderRows :order="order" class="rows" />
                <TrustNote :provider="provider" class="mt-6 text-[#4a4a4a]" />
            </aside>
            <main>
                <div v-if="isResult && order && !order.paid" class="mb-8">
                    <OrderRows :order="order" class="rows" />
                    <p v-if="order.amount" class="total">
                        <span>{{ order.totalLabel }}</span
                        ><span>{{ order.amount }}</span>
                    </p>
                </div>
                <slot />
                <TrustNote v-if="isResult || !order" :provider="provider" class="mt-6 text-[#4a4a4a]" />
            </main>
        </div>
    </div>
</template>

<style scoped>
.poster-pay {
    --guest-control-height: 54px;
    --guest-control-border: 2px solid #111111;
    --guest-control-radius: 0;
    --guest-button-height: 60px;
    --guest-button-radius: 0;
    font-family: 'Archivo', ui-sans-serif, system-ui, sans-serif;
    --guest-headline-align: flex-start;
    --guest-headline-text-align: left;
    --guest-headline-gap: 0;
    --guest-title-gap: 20px;
    --guest-heading: var(--poster-text);
    --guest-heading-size: clamp(44px, 7.5vw, 104px);
    --guest-heading-weight: 800;
    --guest-heading-tracking: -0.045em;
    --guest-heading-leading: 0.95;
    --guest-subtext: var(--poster-soft);
    --guest-subtext-size: 18px;
    --guest-subtext-width: 40ch;
    --guest-subtext-margin: 0;
    --guest-seal-background: #ffffff;
    --guest-code-align: flex-start;
    --guest-code-text-align: left;
    --guest-code-weight: 800;
    --guest-code-size: 48px;
    --guest-code-gap: 24px;
    --guest-receipt-rule: 2px solid #111111;
    --guest-receipt-line: #111111;
    --guest-order-rule: #111111;
    --guest-order-label: #4a4a4a;
    --guest-order-value: #111111;
    --guest-row-size: 17px;
    min-height: 100svh;
    display: flex;
    flex-direction: column;
    background: #ffffff;
    color: #111111;
}

header {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: center;
    gap: 10px;
    padding: 20px;
    border-bottom: 2px solid #111111;
    font-size: 18px;
    font-weight: 700;
}

.block {
    padding: 28px 20px 32px;
    border-bottom: 2px solid #111111;
    background: var(--poster-brand);
    color: var(--poster-text);
}

.label {
    font-size: 18px;
    font-weight: 600;
}

.amount {
    margin-top: 12px;
    font-size: clamp(44px, 13vw, 180px);
    font-weight: 800;
    letter-spacing: -0.045em;
    line-height: 0.95;
}

.columns {
    flex: 1;
    display: flex;
    flex-direction: column;
}

.half {
    padding: 32px 20px;
    background: var(--poster-brand);
    color: var(--poster-text);
}

.sentence {
    margin-top: 16px;
    font-size: 20px;
    font-weight: 500;
}

aside {
    padding: 28px 20px 0;
}

h2 {
    margin-bottom: 16px;
    font-size: 24px;
    font-weight: 700;
}

.rows {
    border-top: 2px solid #111111;
}

.total {
    display: flex;
    justify-content: space-between;
    gap: 20px;
    padding-top: 16px;
    font-size: 20px;
    font-weight: 700;
}

main {
    width: 100%;
    min-width: 0;
    max-width: 800px;
    padding: 32px 20px 40px;
}

@media (min-width: 640px) {
    header,
    .block,
    .half,
    main {
        padding-inline: 40px;
    }

    aside {
        padding: 40px 40px 0;
    }
}

/* Side by side only when the form keeps its full width; wide provider frames need a larger screen. */
@media (min-width: 1024px) {
    .poster-pay:not(.wide) .columns {
        flex-direction: row;
    }

    .poster-pay:not(.wide) aside {
        flex: 0 1 36%;
        min-width: 340px;
        padding-bottom: 40px;
    }

    .poster-pay:not(.wide) main {
        flex: 1 1 0;
        padding-block: 40px;
    }

    .result .half {
        flex: 1 1 54%;
        display: flex;
        flex-direction: column;
        justify-content: space-between;
        gap: 48px;
        padding-block: 40px;
    }

    .poster-pay:not(.wide) .result main {
        flex: 1 1 46%;
        align-self: flex-end;
    }
}

@media (min-width: 1200px) {
    .poster-pay.wide .columns {
        flex-direction: row;
    }

    .poster-pay.wide aside {
        flex: 1 1 340px;
        padding-bottom: 40px;
    }

    .poster-pay.wide main {
        flex: 0 0 752px;
        padding-block: 40px;
    }
}
</style>
