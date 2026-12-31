<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { CalendarDays, CircleCheck, CreditCard, Mail, User } from 'lucide-vue-next'
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import OrderCode from '@/components/guest/OrderCode.vue'
import ReceiptCard from '@/components/guest/ReceiptCard.vue'
import type { ReceiptRow } from '@/components/guest/ReceiptCard.vue'
import ResultHeadline from '@/components/guest/ResultHeadline.vue'
import PaymentLayout from '@/layouts/PaymentLayout.vue'
import { PROOF_IGNORE_ATTR, pageRootFrom, usePaymentProof } from '@/lib/paymentProof'

const props = defineProps<{
    payment: {
        uuid: string
        reference_code: string | null
        amount: number
        currency: string
        service: string | null
        package: string | null
        client_name: string | null
        client_email: string | null
        paid_at: string | null
        provider_label: string | null
    }
    brand: {
        name: string
        slug: string
        logo_url: string | null
        primary_color: string
        secondary_color: string
    }
    provider?: 'stripe' | 'revolut' | 'square' | 'viva' | 'clover' | 'mpgs' | 'authorizenet' | 'whop' | 'kurv' | 'nmi' | 'worldpay' | 'dodo' | 'paddle' | 'ziina'
}>()

// Screenshot of this page: taken quietly once the payment is confirmed, and again on the button.
// A convenience copy for PayHub's records and the client; payment status never depends on it.
// The day the payment was paid (not when it was created), in the client's own time zone.
const paidOn = computed(() =>
    props.payment.paid_at
        ? new Date(props.payment.paid_at).toLocaleString('en-GB', {
              day: 'numeric',
              month: 'short',
              year: 'numeric',
          })
        : null,
)

const receiptRows = computed<ReceiptRow[]>(() => [
    { label: 'Provider', value: props.payment.provider_label, icon: CreditCard },
    { label: 'Full Name', value: props.payment.client_name, icon: User },
    { label: 'Email Address', value: props.payment.client_email, icon: Mail, email: true },
    { label: 'Date', value: paidOn.value, icon: CalendarDays },
    { label: 'Service', value: props.payment.service },
    { label: 'Package', value: props.payment.package },
])

const headlineEl = ref<HTMLElement | null>(null)
const successEl = ref<HTMLElement | null>(null)
const proofAttr = { [PROOF_IGNORE_ATTR]: '' }
const { autoDone, auto: autoProof } = usePaymentProof(props.payment.uuid, () =>
    pageRootFrom(successEl.value),
)

// Notice under the receipt while the screenshot is taken. It also lifts
// after 20 seconds, for example when the webhook is slow and the upload is still waiting.
const loaderTimedOut = ref(false)
const showLoader = computed(() => !autoDone.value && !loaderTimedOut.value)
let failSafe: ReturnType<typeof setTimeout> | undefined

onMounted(() => {
    failSafe = setTimeout(() => {
        loaderTimedOut.value = true
    }, 20_000)

    // On a phone the brand panel can stack above the result, so the page opens on the panel and hides the
    // details. Bring the headline into view (screens narrower than the layout's lg breakpoint only).
    if (window.matchMedia('(max-width: 1023px)').matches) {
        void nextTick(() => headlineEl.value?.scrollIntoView({ block: 'start' }))
    }

    void autoProof()
})

onBeforeUnmount(() => {
    clearTimeout(failSafe)
})
</script>

<template>
    <PaymentLayout
        tight
        :brand="props.brand"
        :provider="props.provider"
        :payment="{
            uuid: payment.uuid,
            reference_code: payment.reference_code,
            amount: payment.amount,
            currency: payment.currency,
            service: payment.service,
            package: payment.package,
            status: 'completed',
        }"
    >
        <Head :title="`Payment received — ${props.brand.name}`" />

        <template #headline>
            <div ref="headlineEl">
                <ResultHeadline mark="paid" title="Payment Confirmed" confetti />
            </div>
        </template>

        <div ref="successEl" class="success-root">
            <OrderCode v-if="payment.reference_code !== null" :code="payment.reference_code" />

            <ReceiptCard :rows="receiptRows" :status-icon="CircleCheck" />

            <!-- Do-not-close notice while the screenshot is taken; left out of the screenshot itself -->
            <Transition name="proof-notice">
                <div
                    v-if="showLoader"
                    class="proof-notice-wrap"
                    v-bind="proofAttr"
                    :style="{ '--accent': brand.primary_color }"
                >
                    <div class="proof-notice" role="status" aria-live="polite">
                        <div class="notice-row">
                            <svg class="notice-spinner" viewBox="0 0 24 24" fill="none" stroke-width="2.6" stroke-linecap="round" aria-hidden="true">
                                <path d="M12 3a9 9 0 1 0 9 9" />
                            </svg>
                            <div class="notice-text">
                                <p class="notice-lead">Finalizing your payment…</p>
                                <p class="notice-warn">Please don't close this tab yet.</p>
                            </div>
                        </div>
                        <div class="notice-line" aria-hidden="true"><i></i></div>
                    </div>
                </div>
            </Transition>

        </div>
    </PaymentLayout>
</template>

<style scoped>

/* ─── Root ───────────────────────────────────────────── */
.success-root {
    position: relative;
    display: flex;
    flex-direction: column;
    align-items: center;
    text-align: center;
    padding: 0 0 0.5rem;
}

/* ─── Do-not-close notice ────────────────────────────── */
.proof-notice-wrap {
    --accent: #0f766e;
    width: 100%;
    max-height: 120px;
    overflow: hidden;
    margin-bottom: 1.25rem;
}

.proof-notice {
    display: flex;
    flex-direction: column;
    gap: 12px;
    animation: noticeRise 0.5s ease-out both;
}

.notice-row {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 12px;
}

.notice-spinner {
    width: 26px;
    height: 26px;
    flex: none;
    stroke: var(--accent);
    animation: noticeSpin 0.9s linear infinite;
}

.notice-text {
    text-align: left;
}

.notice-lead {
    margin: 0;
    font-size: 0.8125rem;
    line-height: 1.4;
    color: #64748b;
}

.notice-warn {
    margin: 1px 0 0;
    font-size: 1.05rem;
    line-height: 1.3;
    font-weight: 700;
    letter-spacing: -0.015em;
    color: #0f172a;
}

.notice-line {
    height: 2px;
    border-radius: 999px;
    background: #e2e8f0;
    overflow: hidden;
}

.notice-line i {
    display: block;
    width: 30%;
    height: 100%;
    border-radius: inherit;
    background: var(--accent);
    animation: noticeSweep 1.5s ease-in-out infinite;
}

.proof-notice-leave-active {
    transition: max-height 0.4s ease, opacity 0.3s ease, margin 0.4s ease;
}
.proof-notice-leave-to {
    max-height: 0;
    opacity: 0;
    margin-bottom: 0;
}

@keyframes noticeSpin { to { transform: rotate(360deg); } }
@keyframes noticeRise {
    from { opacity: 0; transform: translateY(6px); }
    to   { opacity: 1; transform: none; }
}
@keyframes noticeSweep {
    0%   { transform: translateX(-110%); }
    100% { transform: translateX(300%); }
}

@media (prefers-reduced-motion: reduce) {
    .notice-spinner, .notice-line i { animation-duration: 3s; }
}
</style>
