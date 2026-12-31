<script setup lang="ts">
import { CreditCard, Landmark, LockIcon } from 'lucide-vue-next'
import { computed } from 'vue'
import type { GuestProvider } from '@/types/guest'

const props = withDefaults(
    defineProps<{
        provider?: GuestProvider
        /** `rows` is the classic side panel's list, `line` one short line in the surrounding text color. */
        variant?: 'rows' | 'line'
    }>(),
    { provider: 'stripe', variant: 'line' },
)

const NAMES: Record<GuestProvider, string> = {
    stripe: 'Stripe',
    revolut: 'Revolut',
    square: 'Square',
    viva: 'Viva',
    clover: 'Clover',
    mpgs: 'Mastercard Gateway',
    authorizenet: 'Authorize.net',
    whop: 'Whop',
    kurv: 'Kurv',
    nmi: 'NMI',
    worldpay: 'Worldpay',
    dodo: 'Dodo Payments',
    paddle: 'Paddle',
    ziina: 'Ziina',
}

// Stripe, Square and Clover have their own mark; Revolut and Viva share a landmark, the rest a card.
const mark = computed(() =>
    ['stripe', 'square', 'clover'].includes(props.provider)
        ? props.provider
        : ['revolut', 'viva'].includes(props.provider)
          ? 'landmark'
          : 'card',
)
</script>

<template>
    <div v-if="variant === 'rows'" class="space-y-2.5">
        <div class="trust-row">
            <LockIcon class="size-3.5 shrink-0" />
            <span>256-bit SSL encrypted</span>
        </div>
        <div class="trust-row">
            <svg v-if="mark === 'stripe'" class="size-3.5 shrink-0" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                <path d="M13.976 9.15c-2.172-.806-3.356-1.426-3.356-2.409 0-.831.683-1.305 1.901-1.305 2.227 0 4.515.858 6.09 1.631l.89-5.494C18.252.975 15.697 0 12.165 0 9.667 0 7.589.654 6.104 1.872 4.56 3.147 3.757 4.992 3.757 7.218c0 4.039 2.467 5.76 6.476 7.219 2.585.92 3.445 1.574 3.445 2.583 0 .98-.84 1.545-2.354 1.545-1.875 0-4.965-.921-6.99-2.109l-.9 5.555C5.175 22.99 8.385 24 11.714 24c2.641 0 4.843-.624 6.328-1.813 1.664-1.305 2.525-3.236 2.525-5.732 0-4.128-2.524-5.851-6.591-7.305z"/>
            </svg>
            <svg v-else-if="mark === 'square'" class="size-3.5 shrink-0" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                <path d="M4.01 3.5A2.51 2.51 0 0 0 1.5 6.01v11.98A2.51 2.51 0 0 0 4.01 20.5h15.98a2.51 2.51 0 0 0 2.51-2.51V6.01a2.51 2.51 0 0 0-2.51-2.51H4.01zM5 6.5h14v11H5v-11zm4 3a1 1 0 0 0-1 1v3a1 1 0 0 0 1 1h6a1 1 0 0 0 1-1v-3a1 1 0 0 0-1-1H9z"/>
            </svg>
            <svg v-else-if="mark === 'clover'" class="size-3.5 shrink-0" viewBox="0 0 40 40" fill="currentColor" aria-hidden="true">
                <path d="M18.0259 10.433C18.0259 5.45897 13.9888 1.42017 9.01114 1.42017C4.03464 1.42017 0.000244141 5.45382 0.000244141 10.4279C0.000244141 15.4019 4.03457 19.4459 9.0134 19.4459H18.0259L18.0259 10.433Z M20.5541 10.4331C20.5541 5.45903 24.5912 1.42023 29.5689 1.42023C34.5454 1.42023 38.5798 5.45388 38.5798 10.4279C38.5798 15.402 34.5454 19.4459 29.5666 19.4459L20.5541 19.4459L20.5541 10.4331Z M20.5541 30.9872C20.5541 35.9661 24.5901 40 29.5697 40C34.5439 40 38.5798 35.9691 38.5798 30.9901C38.5798 26.0159 34.5439 21.9743 29.5666 21.9743L20.5541 21.9743V30.9872Z M18.0257 30.9872C18.0257 35.9661 13.9897 40 9.01013 40C4.03601 40 0 35.9691 0 30.9901C0 26.0159 4.03593 21.9743 9.01319 21.9743H18.0257V30.9872ZM9.01013 37.4585C12.5872 37.4585 15.4974 34.5569 15.4974 30.9901V24.504H9.01836C5.4397 24.504 2.52802 27.4249 2.52802 30.9901C2.52802 34.5569 5.43577 37.4585 9.01013 37.4585Z" />
            </svg>
            <CreditCard v-else-if="mark === 'card'" class="size-3.5 shrink-0" />
            <Landmark v-else class="size-3.5 shrink-0" />
            <span>Powered by {{ NAMES[provider] }}</span>
        </div>
        <p class="safe-copy">Your card details are never stored on our servers</p>
    </div>
    <div v-else class="trust-line">
        <LockIcon class="mt-0.5 size-3.5 shrink-0" aria-hidden="true" />
        <span class="flex flex-wrap gap-x-1">
            <span class="whitespace-nowrap">256-bit SSL encrypted.</span>
            <span class="whitespace-nowrap">Powered by {{ NAMES[provider] }}</span>
        </span>
    </div>
</template>

<style scoped>
.trust-row {
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 11px;
    font-weight: 500;
    color: rgba(255, 255, 255, 0.65);
}

.safe-copy {
    font-size: 10px;
    color: rgba(255, 255, 255, 0.5);
    letter-spacing: 0.01em;
    padding-top: 2px;
}

.trust-line {
    display: flex;
    align-items: flex-start;
    gap: 8px;
    font-size: 13px;
    line-height: 1.4;
}
</style>
