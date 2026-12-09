<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { CalendarDays, CircleCheck, CreditCard, Mail, User } from 'lucide-vue-next'
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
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
    provider?: 'stripe' | 'revolut' | 'square' | 'viva' | 'clover' | 'mpgs' | 'authorizenet' | 'whop' | 'kurv' | 'nmi' | 'worldpay' | 'dodo'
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

    // On a phone the brand panel stacks above the result, so the page opens on the panel and hides the
    // details. Bring the result card into view (screens narrower than the layout's lg breakpoint only).
    if (window.matchMedia('(max-width: 1023px)').matches) {
        void nextTick(() => successEl.value?.scrollIntoView({ block: 'start' }))
    }

    void autoProof()
})

onBeforeUnmount(() => {
    clearTimeout(failSafe)
})

// 16 confetti particles — static positions computed once
const particles = Array.from({ length: 16 }, (_, i) => ({
    id: i,
    style: [
        `--angle: ${Math.round((i / 16) * 360)}deg`,
        `--dist: ${48 + (i % 4) * 14}px`,
        `--delay: ${(i * 0.05).toFixed(3)}s`,
        `--color: ${['#4ade80', '#86efac', '#fbbf24', '#a78bfa', '#60a5fa', '#f472b6', '#34d399', '#fb923c'][i % 8]}`,
        `--size: ${4 + (i % 4) * 2}px`,
    ].join('; '),
}))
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

        <div ref="successEl" class="success-root">

            <!-- Confetti burst — radiates from checkmark centre -->
            <div class="confetti-stage" aria-hidden="true">
                <span
                    v-for="p in particles"
                    :key="p.id"
                    class="particle"
                    :style="p.style"
                ></span>
            </div>

            <!-- Animated SVG checkmark seal -->
            <div class="seal-wrap">
                <svg class="check-svg" viewBox="0 0 80 80" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
                    <circle class="ring" cx="40" cy="40" r="33" stroke-width="2.5" />
                    <path class="tick" d="M24 41 L35 52 L57 29" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" />
                </svg>
            </div>

            <!-- Heading block -->
            <div class="heading-block">
                <h1 class="heading-text">Payment Confirmed</h1>
            </div>

            <!-- Reference hero — the one thing the client needs to note -->
            <div v-if="payment.reference_code !== null" class="ref-hero" aria-label="Your order code">
                <span class="ref-hero-label">Your Order Code</span>
                <div class="ref-hero-value">
                    <span class="ref-hero-number">{{ payment.reference_code }}</span>
                </div>
            </div>

            <!-- Receipt details -->
            <dl class="receipt-card">
                <div class="receipt-row">
                    <dt><CircleCheck class="receipt-icon" aria-hidden="true" />Status</dt>
                    <dd>
                        <span class="paid-badge">
                            <span class="paid-dot"></span>
                            Paid
                        </span>
                    </dd>
                </div>
                <div v-if="payment.provider_label" class="receipt-row">
                    <dt><CreditCard class="receipt-icon" aria-hidden="true" />Provider</dt>
                    <dd>{{ payment.provider_label }}</dd>
                </div>
                <div v-if="payment.client_name" class="receipt-row">
                    <dt><User class="receipt-icon" aria-hidden="true" />Full Name</dt>
                    <dd>{{ payment.client_name }}</dd>
                </div>
                <div v-if="payment.client_email" class="receipt-row">
                    <dt><Mail class="receipt-icon" aria-hidden="true" />Email Address</dt>
                    <dd class="receipt-email">{{ payment.client_email }}</dd>
                </div>
                <div v-if="paidOn" class="receipt-row">
                    <dt><CalendarDays class="receipt-icon" aria-hidden="true" />Date</dt>
                    <dd class="receipt-email">{{ paidOn }}</dd>
                </div>
                <div v-if="payment.service" class="receipt-row">
                    <dt>Service</dt>
                    <dd>{{ payment.service }}</dd>
                </div>
                <div v-if="payment.package" class="receipt-row">
                    <dt>Package</dt>
                    <dd>{{ payment.package }}</dd>
                </div>
            </dl>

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
    padding: 0.25rem 0 0.5rem;
    scroll-margin-top: 0.5rem;
}

/* ─── Confetti ───────────────────────────────────────── */
.confetti-stage {
    position: absolute;
    top: 40px;   /* align with checkmark centre */
    left: 50%;
    width: 0;
    height: 0;
    pointer-events: none;
    z-index: 0;
}

.particle {
    position: absolute;
    top: 0;
    left: 0;
    width: var(--size);
    height: var(--size);
    background: var(--color);
    border-radius: 50%;
    opacity: 0;
    transform-origin: 0 0;
    animation: burst 1.1s cubic-bezier(0.15, 0.8, 0.4, 1) var(--delay) forwards;
}

/* Every third particle is a tiny square instead of a circle */
.particle:nth-child(3n) {
    border-radius: 2px;
}

@keyframes burst {
    0%   { opacity: 1;   transform: rotate(var(--angle)) translateX(0)              scale(1);   }
    70%  { opacity: 0.7; transform: rotate(var(--angle)) translateX(var(--dist))    scale(0.9); }
    100% { opacity: 0;   transform: rotate(var(--angle)) translateX(calc(var(--dist) * 1.3)) scale(0.2); }
}

/* ─── Seal ───────────────────────────────────────────── */
.seal-wrap {
    position: relative;
    z-index: 1;
    margin-bottom: 1.75rem;
    animation: sealIn 0.55s cubic-bezier(0.22, 1, 0.36, 1) 0.1s both;
}

.check-svg {
    width: 80px;
    height: 80px;
    overflow: visible;
    filter: drop-shadow(0 0 18px rgba(74, 222, 128, 0.4));
}

/* Circle draws from 12 o'clock */
.ring {
    stroke: #4ade80;
    fill: rgba(74, 222, 128, 0.06);
    stroke-dasharray: 207.3;
    stroke-dashoffset: 207.3;
    transform-origin: 40px 40px;
    transform: rotate(-90deg);
    animation: drawRing 0.65s ease-out 0.2s forwards;
}

/* Tick draws in after ring completes */
.tick {
    stroke: #16a34a;
    fill: none;
    stroke-dasharray: 50;
    stroke-dashoffset: 50;
    animation: drawTick 0.38s ease-out 0.72s forwards;
}

@keyframes sealIn {
    from { opacity: 0; transform: scale(0.55); }
    to   { opacity: 1; transform: scale(1); }
}
@keyframes drawRing {
    to { stroke-dashoffset: 0; }
}
@keyframes drawTick {
    to { stroke-dashoffset: 0; }
}

/* ─── Heading ────────────────────────────────────────── */
.heading-block {
    margin-bottom: 1.625rem;
    animation: riseIn 0.48s ease-out 0.38s both;
}

.heading-text {
    font-size: 1.6rem;
    font-weight: 700;
    letter-spacing: -0.03em;
    color: #0f172a;
    line-height: 1.15;
    margin-bottom: 0.45rem;
}

/* ─── Receipt card ───────────────────────────────────── */
.receipt-card {
    width: 100%;
    background: #ffffff;
    border: 1px solid hsl(0, 0%, 92.8%);
    border-radius: 6px;
    overflow: hidden;
    margin: 0 0 1.5rem;
    animation: riseIn 0.48s ease-out 0.52s both;
}

.receipt-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 13px 20px;
    gap: 12px;
    border-bottom: 1px solid #f1f5f9;
}
.receipt-row:last-child {
    border-bottom: none;
}

.receipt-row dt {
    font-size: 13px;
    color: #374151;
    font-weight: 500;
    flex-shrink: 0;
    margin: 0;
}

.receipt-row dt {
    display: flex;
    align-items: center;
    gap: 6px;
}

.receipt-icon {
    width: 14px;
    height: 14px;
    color: #64748b;
    flex-shrink: 0;
}

.receipt-row dd {
    font-size: 13px;
    font-weight: 500;
    color: #1e293b;
    text-align: right;
    text-transform: capitalize;
    margin: 0;
    max-width: 60%;
}

.receipt-row dd.receipt-email {
    text-transform: none;
    word-break: break-all;
}

/* ─── Paid badge ─────────────────────────────────────── */
.paid-badge {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    font-size: 11px;
    font-weight: 700;
    letter-spacing: 0.05em;
    text-transform: uppercase;
    color: #15803d;
    background: #f0fdf4;
    border: 1px solid #bbf7d0;
    padding: 3px 10px 3px 8px;
    border-radius: 999px;
}

.paid-dot {
    width: 5px;
    height: 5px;
    border-radius: 50%;
    background: #4ade80;
    flex-shrink: 0;
    animation: pulseDot 2.4s ease-in-out 1.3s infinite;
}

@keyframes pulseDot {
    0%, 100% { opacity: 1;   transform: scale(1);   }
    50%       { opacity: 0.5; transform: scale(0.75); }
}

/* ─── Reference hero ─────────────────────────────────── */
.ref-hero {
    width: 100%;
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 5px;
    border: 2px dashed #94a3b8;
    border-radius: 10px;
    padding: 22px 24px 20px;
    margin-bottom: 1.25rem;
    background:
        radial-gradient(circle, #d1d5db 1px, transparent 1px) 0 0 / 20px 20px,
        linear-gradient(160deg, #f8fafc 0%, #eef2f7 100%);
    box-shadow: inset 0 1px 4px rgba(0, 0, 0, 0.04);
    animation: riseIn 0.48s ease-out 0.44s both;
}

.ref-hero-label {
    font-size: 9.5px;
    font-weight: 700;
    letter-spacing: 0.2em;
    text-transform: uppercase;
    color: #64748b;
}

.ref-hero-value {
    display: flex;
    align-items: baseline;
    gap: 0;
    line-height: 1;
}

.ref-hero-hash {
    font-family: 'SFMono-Regular', 'Consolas', 'Liberation Mono', monospace;
    font-size: 1.45rem;
    font-weight: 700;
    color: #16a34a;
    margin-right: 3px;
    opacity: 0.9;
}

.ref-hero-number {
    font-family: 'SFMono-Regular', 'Consolas', 'Liberation Mono', monospace;
    /* Shrinks on a phone: 2.5rem was wider than the card for codes like STSB-001208. */
    font-size: clamp(1.5rem, 8.5vw, 2.5rem);
    font-weight: 800;
    letter-spacing: 0.08em;
    color: #0f172a;
    line-height: 1;
    text-shadow: 0 1px 2px rgba(0, 0, 0, 0.08);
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

/* ─── Shared keyframes ───────────────────────────────── */
@keyframes riseIn {
    from { opacity: 0; transform: translateY(13px); }
    to   { opacity: 1; transform: translateY(0); }
}
</style>
