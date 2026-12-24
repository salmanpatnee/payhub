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
    '--banner-brand': palette.primary,
    '--banner-text': palette.onPrimary,
    '--banner-soft': palette.onPrimarySoft,
    '--banner-tint': mix(palette.primary, '#ffffff', 5),
}
</script>

<template>
    <div data-guest-root data-guest-themed data-guest-theme="banner" :data-brand="brand.slug" :style="rootStyle" class="banner-pay" :class="{ wide }">
        <header>
            <div class="who"><BrandMark :brand="brand" /></div>
            <div v-if="isResult" class="band-headline">
                <slot name="headline" />
                <p v-if="order?.paid && order.amount" class="sentence">We have received your {{ order.amount }}</p>
            </div>
            <template v-else-if="order?.amount">
                <p class="label">{{ order.totalLabel }}</p>
                <p class="amount">{{ order.amount }}</p>
            </template>
        </header>

        <div data-proof-end class="card">
            <dl v-if="order && !order.paid" class="details">
                <div v-for="row in order.rows" :key="row.label">
                    <dt>{{ row.label }}</dt>
                    <dd>{{ row.value }}</dd>
                </div>
                <div v-if="isResult && order.amount">
                    <dt>{{ order.totalLabel }}</dt>
                    <dd>{{ order.amount }}</dd>
                </div>
                <div v-if="order.status">
                    <dt>Status</dt>
                    <dd><StatusPill :status="order.status" /></dd>
                </div>
            </dl>
            <main><slot /></main>
        </div>

        <TrustNote :provider="provider" class="mx-auto w-fit px-5 pt-11 pb-12 text-[#4f5968]" />
    </div>
</template>

<style scoped>
.banner-pay {
    --guest-control-height: 50px;
    --guest-control-border: 1px solid #a8b1bd;
    --guest-control-radius: 10px;
    --guest-button-height: 54px;
    --guest-button-radius: 10px;
    font-family: 'Figtree', ui-sans-serif, system-ui, sans-serif;
    --guest-heading-font: 'Bricolage Grotesque', 'Figtree', sans-serif;
    --guest-heading: var(--banner-text);
    --guest-heading-size: clamp(34px, 8vw, 60px);
    --guest-heading-tracking: -0.03em;
    --guest-heading-leading: 1.1;
    --guest-headline-gap: 0;
    --guest-subtext: var(--banner-soft);
    --guest-subtext-size: 17px;
    --guest-subtext-width: 46ch;
    --guest-seal-background: #ffffff;
    --guest-code-font: 'Bricolage Grotesque', 'Figtree', sans-serif;
    --guest-code-size: 38px;
    --guest-row-size: 16px;
    min-height: 100svh;
    background: var(--banner-tint);
    color: #17202e;
}

header {
    padding: 32px 20px 150px;
    background: var(--banner-brand);
    color: var(--banner-text);
    text-align: center;
}

.who {
    display: flex;
    justify-content: center;
    font-family: 'Bricolage Grotesque', 'Figtree', sans-serif;
    font-size: 22px;
}

.band-headline {
    margin-top: 28px;
}

.sentence {
    margin-top: 8px;
    color: var(--banner-soft);
    font-size: 18px;
}

.label {
    margin-top: 36px;
    color: var(--banner-soft);
    font-size: 17px;
}

.amount {
    font-family: 'Bricolage Grotesque', 'Figtree', sans-serif;
    font-size: clamp(42px, 12vw, 84px);
    font-weight: 700;
    letter-spacing: -0.03em;
    line-height: 1.1;
}

.card {
    --pad: 20px;
    position: relative;
    width: calc(100% - 32px);
    max-width: 640px;
    margin: -110px auto 0;
    border-radius: 20px;
    background: #ffffff;
    box-shadow: 0 16px 48px rgba(23, 32, 46, 0.14);
}

.wide .card {
    max-width: 752px;
}

.details {
    display: flex;
    flex-wrap: wrap;
    gap: 16px;
    margin: 0;
    padding: 24px var(--pad);
    border-bottom: 1px solid #dadfe6;
}

.details > div {
    flex: 1 1 116px;
    min-width: 0;
}

.details dt {
    color: #4f5968;
    font-size: 14px;
}

.details dd {
    margin: 4px 0 0;
    font-size: 16px;
    font-weight: 600;
    overflow-wrap: anywhere;
}

main {
    padding: 32px var(--pad) 36px;
}

@media (min-width: 640px) {
    .card {
        --pad: 40px;
    }
}
</style>
