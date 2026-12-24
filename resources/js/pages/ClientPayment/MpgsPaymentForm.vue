<script setup lang="ts">
import { AlertCircle, LockIcon } from 'lucide-vue-next'
import { ref, onMounted, onBeforeUnmount } from 'vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Spinner } from '@/components/ui/spinner'
import {
    authenticatePayer,
    captureCard,
    loadLibraries,
    mountFields,
    MpgsUserError,
    type MpgsFieldTargets,
    type MpgsSession,
} from '@/lib/mpgs/gateway'
import { reloadWithNotice, takeNotice } from '@/lib/mpgs/notice'
import { withBase } from '@/lib/basePath'

const props = defineProps<{
    payment: {
        uuid: string
        amount: number
        currency: string
    }
    mpgsAccount: {
        gateway_host: string
        merchant_id: string
        api_version: number
    }
    // Records consent for the audit trail; resolves false (and the parent shows why)
    // if consent is missing or couldn't be recorded. Called before any card data is
    // captured so a payment never starts without it.
    beforeCharge: () => Promise<boolean>
}>()

const emit = defineEmits<{
    unknown: []
}>()

const ready        = ref(false)
const processing   = ref(false)
// True once the server says another tab took over this payment's card session.
const stale        = ref(false)
const errorMessage = ref<string | null>(null)

const fieldInvalid = ref<Record<keyof MpgsFieldTargets, boolean>>({
    cardNumber: false,
    expiryMonth: false,
    expiryYear: false,
    securityCode: false,
    cardholderName: false,
})

// Fields the gateway needs before a charge can work. The gateway only reports a field
// after the payer touches it, so every one starts as not complete.
const requiredFields = {
    cardholderName: 'name on card',
    cardNumber: 'card number',
    expiryMonth: 'expiry month',
    expiryYear: 'expiry year',
    securityCode: 'security code (CVV)',
} as const

const fieldComplete = ref<Record<keyof typeof requiredFields, boolean>>({
    cardholderName: false,
    cardNumber: false,
    expiryMonth: false,
    expiryYear: false,
    securityCode: false,
})

const targets: MpgsFieldTargets = {
    cardNumber: '#card-number',
    expiryMonth: '#expiry-month',
    expiryYear: '#expiry-year',
    securityCode: '#security-code',
    cardholderName: '#cardholder-name',
}

// The server issued session for this page load. The gateway libraries configure
// once per page load, so a retry after a decline reloads the page (new session,
// new order id) rather than re-mounting.
let session: MpgsSession | null = null

function formatAmount(cents: number, currency: string): string {
    const formatter = new Intl.NumberFormat(
        currency === 'gbp' ? 'en-GB' : currency === 'pkr' ? 'en-PK' : 'en-US',
        { style: 'currency', currency: currency.toUpperCase() }
    )

    return formatter.formatToParts(cents / 100).map((part, i, parts) => {
        if (part.type === 'currency' && parts[i + 1]?.type !== 'literal') {
            return part.value + ' '
        }

        return part.value
    }).join('')
}

function xsrfHeaders(): Record<string, string> {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/)

    return {
        'Content-Type': 'application/json',
        Accept: 'application/json',
        ...(match ? { 'X-XSRF-TOKEN': decodeURIComponent(match[1]) } : {}),
    }
}

/**
 * Ask the server for a session (it writes amount, currency and the 3DS fields
 * from the Payment record onto it) and attach the hosted fields to it. Returns
 * false and sets errorMessage when the processor could not be reached.
 */
async function prepare(): Promise<boolean> {
    const response = await fetch(`/pay/${props.payment.uuid}/mpgs/session`, {
        method: 'POST',
        headers: xsrfHeaders(),
    })
    const data = await response.json().catch(() => ({}))

    // Paused after too many failed cards: reload so the page shows the paused notice.
    if (response.status === 423) {
        window.location.reload()

        return false
    }

    if (!response.ok) {
        errorMessage.value = response.status === 429
            ? (data.error ?? 'Too many attempts. Please wait a while and try again.')
            : (data.error ?? 'Your payment could not be processed. Please try again.')

        return false
    }

    session = data as MpgsSession

    await mountFields(session, targets, {
        onFieldInvalid: (field, invalid) => { fieldInvalid.value[field] = invalid },
        onFieldComplete: (field, complete) => {
            if (field in fieldComplete.value) {
                fieldComplete.value[field as keyof typeof requiredFields] = complete
            }
        },
    })

    return true
}

// A page restored from the back/forward cache still holds a session the server may have
// retired, so start again with a fresh one.
function onPageShow(event: PageTransitionEvent): void {
    if (event.persisted) {
        window.location.reload()
    }
}

onBeforeUnmount(() => window.removeEventListener('pageshow', onPageShow))

/**
 * 'superseded' when another page load made a newer session (this tab must stay put:
 * reloading would retire that tab's live session), 'dead' when this session is gone for
 * another reason (expired, unknown), 'ok' otherwise. A failed check returns 'ok': the
 * pay step still decides.
 */
async function checkSession(attemptId: number): Promise<'ok' | 'superseded' | 'dead'> {
    try {
        const response = await fetch(`/pay/${props.payment.uuid}/mpgs/status?attempt_id=${attemptId}`, {
            headers: { Accept: 'application/json' },
        })

        if (!response.ok) {
            return 'ok'
        }

        const data = await response.json()

        if (data.session_valid !== false) {
            return 'ok'
        }

        return data.session_reason === 'superseded' ? 'superseded' : 'dead'
    } catch {
        return 'ok'
    }
}

onMounted(async () => {
    window.addEventListener('pageshow', onPageShow)

    const notice = takeNotice(props.payment.uuid)

    try {
        await loadLibraries({
            gatewayHost: props.mpgsAccount.gateway_host,
            merchantId: props.mpgsAccount.merchant_id,
            apiVersion: props.mpgsAccount.api_version,
        })

        ready.value = await prepare()

        if (ready.value && notice) {
            errorMessage.value = notice
        }
    } catch (e) {
        console.error('[MPGS] init failed:', e)
        errorMessage.value = 'Payment system is unavailable. Please refresh and try again.'
    }
})

async function submit(): Promise<void> {
    if (!ready.value || !session) {
        errorMessage.value = 'Payment system is unavailable. Please refresh and try again.'

        return
    }

    // Stop here when card details are unfinished: the gateway accepts a session without a
    // CVV, so the payer would otherwise clear 3DS and only then fail at the charge.
    const missing = (Object.keys(requiredFields) as (keyof typeof requiredFields)[])
        .filter((field) => !fieldComplete.value[field])

    if (missing.length > 0) {
        missing.forEach((field) => { fieldInvalid.value[field] = true })
        errorMessage.value = `Please enter your ${missing.map((field) => requiredFields[field]).join(', ')}.`

        return
    }

    processing.value = true
    errorMessage.value = null

    const consented = await props.beforeCharge()

    if (!consented) {
        processing.value = false

        return
    }

    try {
        // Don't send the payer through the bank step on a session the server already retired.
        const sessionCheck = await checkSession(session.attempt_id)

        if (sessionCheck === 'superseded') {
            // Another tab owns the live session. Don't reload: that would create a new session
            // and retire the other tab's. Stay blocked until the payer refreshes on purpose.
            stale.value = true
            errorMessage.value = 'This payment page was opened in another tab or window. Please continue there, or refresh this page to use it instead.'
            processing.value = false

            return
        }

        if (sessionCheck === 'dead') {
            reloadWithNotice(props.payment.uuid, 'This payment session is no longer valid. Please try again.')

            return
        }

        await captureCard()

        const threeDs = await authenticatePayer(session)

        if (!threeDs.authenticated) {
            reloadWithNotice(props.payment.uuid, 'Your bank could not verify this payment. Please try a different card.')

            return
        }

        // NEVER write DB status here — the server classifies the gateway's own
        // synchronous response and writes status; this only reacts to what it
        // reports back. The request carries the attempt id and nothing else:
        // amount, currency and session id all come from the server.
        const response = await fetch(`/pay/${props.payment.uuid}/mpgs/pay`, {
            method: 'POST',
            headers: xsrfHeaders(),
            body: JSON.stringify({ attempt_id: session.attempt_id }),
        })

        const data = await response.json().catch(() => ({}))

        if (response.status === 423) {
            window.location.reload()

            return
        }

        if (response.status === 422) {
            reloadWithNotice(props.payment.uuid, data.error ?? 'This payment session is no longer valid. Please try again.')

            return
        }

        if (!response.ok) {
            errorMessage.value = data.error ?? 'Your payment could not be processed. Please try again.'
            processing.value = false

            return
        }

        if (data.outcome === 'approved') {
            window.location.href = withBase(`/pay/${props.payment.uuid}/success`)

            return
        }

        if (data.outcome === 'declined') {
            reloadWithNotice(props.payment.uuid, data.message ?? 'Your card was declined. Please try a different card.')

            return
        }

        // 'unknown': the synchronous response didn't resolve cleanly; hand off to
        // the parent page's processing/poll state rather than trying again here.
        emit('unknown')
    } catch (e) {
        console.error('[MPGS] payment failed:', e)
        errorMessage.value = e instanceof MpgsUserError ? e.message : 'An unexpected error occurred. Please try again.'
        processing.value = false
    }
}
</script>

<template>
    <div class="space-y-6">
        <!-- Fatal error before the card fields could render -->
        <Alert v-if="!ready && errorMessage" variant="destructive">
            <AlertCircle class="size-4" />
            <AlertDescription>{{ errorMessage }}</AlertDescription>
        </Alert>

        <!-- The card inputs must always exist in the DOM so the gateway can find them. They are
             readonly with no name attribute: the gateway replaces them with its own frames. -->
        <!-- Never hide this form (no v-show / display:none / zero height): the gateway sizes each hosted
             frame from its input when it mounts and only finishes initializing for rendered frames.
             The Pay button stays disabled until the fields are ready instead. -->
        <form @submit.prevent="submit" class="space-y-4">
            <!-- The skeleton sits ON TOP of the real fields (never instead of them, see above) until the
                 gateway has attached its frames. It copies the real boxes (same border, radius, height
                 and grid), and the real fields underneath are only made transparent, never hidden or
                 resized, so the swap to live fields is invisible and nothing peeks out. -->
            <div class="relative">
                <div
                    v-if="!ready && !errorMessage"
                    class="absolute inset-0 z-10 space-y-4"
                    role="status"
                    aria-label="Loading secure card fields"
                >
                    <div class="flex h-[44px] items-center rounded-xl border border-slate-200 bg-white px-3">
                        <div class="mpgs-skeleton-bar h-2.5 rounded-full" style="width: 38%"></div>
                    </div>
                    <div class="flex h-[44px] items-center rounded-xl border border-slate-200 bg-white px-3">
                        <div class="mpgs-skeleton-bar h-2.5 rounded-full" style="width: 52%"></div>
                    </div>
                    <div class="grid grid-cols-3 gap-3">
                        <div class="flex h-[44px] items-center rounded-xl border border-slate-200 bg-white px-3">
                            <div class="mpgs-skeleton-bar h-2.5 rounded-full" style="width: 50%"></div>
                        </div>
                        <div class="flex h-[44px] items-center rounded-xl border border-slate-200 bg-white px-3">
                            <div class="mpgs-skeleton-bar h-2.5 rounded-full" style="width: 50%"></div>
                        </div>
                        <div class="flex h-[44px] items-center rounded-xl border border-slate-200 bg-white px-3">
                            <div class="mpgs-skeleton-bar h-2.5 rounded-full" style="width: 50%"></div>
                        </div>
                    </div>
                </div>
                <div
                    class="space-y-4 transition-opacity duration-150"
                    :class="!ready && !errorMessage ? 'pointer-events-none opacity-0' : 'opacity-100'"
                >
                    <div
                        class="mpgs-field-wrap rounded-xl border bg-white overflow-hidden px-3 transition-colors duration-150"
                        :class="fieldInvalid.cardholderName ? 'border-red-300 ring-2 ring-red-100' : 'border-slate-200 hover:border-slate-300'"
                    >
                        <input id="cardholder-name" type="text" class="mpgs-field" placeholder="Name on card" title="cardholder name" aria-label="enter name on card" tabindex="1" readonly>
                    </div>
                    <div
                        class="mpgs-field-wrap rounded-xl border bg-white overflow-hidden px-3 transition-colors duration-150"
                        :class="fieldInvalid.cardNumber ? 'border-red-300 ring-2 ring-red-100' : 'border-slate-200 hover:border-slate-300'"
                    >
                        <input id="card-number" type="text" class="mpgs-field" placeholder="Card number" title="card number" aria-label="enter your card number" tabindex="2" readonly>
                    </div>
                    <div class="grid grid-cols-3 gap-3">
                        <div
                            class="mpgs-field-wrap rounded-xl border bg-white overflow-hidden px-3 transition-colors duration-150"
                            :class="fieldInvalid.expiryMonth ? 'border-red-300 ring-2 ring-red-100' : 'border-slate-200 hover:border-slate-300'"
                        >
                            <input id="expiry-month" type="text" class="mpgs-field" placeholder="MM" title="expiry month" aria-label="two digit expiry month" tabindex="3" readonly>
                        </div>
                        <div
                            class="mpgs-field-wrap rounded-xl border bg-white overflow-hidden px-3 transition-colors duration-150"
                            :class="fieldInvalid.expiryYear ? 'border-red-300 ring-2 ring-red-100' : 'border-slate-200 hover:border-slate-300'"
                        >
                            <input id="expiry-year" type="text" class="mpgs-field" placeholder="YY" title="expiry year" aria-label="two digit expiry year" tabindex="4" readonly>
                        </div>
                        <div
                            class="mpgs-field-wrap rounded-xl border bg-white overflow-hidden px-3 transition-colors duration-150"
                            :class="fieldInvalid.securityCode ? 'border-red-300 ring-2 ring-red-100' : 'border-slate-200 hover:border-slate-300'"
                        >
                            <input id="security-code" type="text" class="mpgs-field" placeholder="CVV" title="security code" aria-label="three digit security code" tabindex="5" readonly>
                        </div>
                    </div>
                </div>
            </div>

            <Alert v-if="ready && errorMessage" variant="destructive">
                <AlertCircle class="size-4" />
                <AlertDescription>{{ errorMessage }}</AlertDescription>
            </Alert>

            <Button
                type="submit"
                size="lg"
                class="w-full bg-[var(--guest-button,var(--brand-primary))] text-[color:var(--guest-button-text,#fff)] hover:bg-[var(--guest-button,var(--brand-primary))]/90 focus-visible:ring-[var(--guest-button,var(--brand-primary))]/50 font-semibold tracking-wide cursor-pointer"
                :disabled="processing || !ready || stale"
            >
                <Spinner v-if="processing" class="size-4 mr-2" />
                <span>{{ processing ? 'Processing…' : `Pay ${formatAmount(payment.amount, payment.currency)}` }}</span>
            </Button>

            <p class="flex items-center justify-center gap-1.5 text-xs text-slate-600 text-center leading-relaxed">
                <LockIcon class="size-3 shrink-0" />
                Your card details are never stored · 256-bit SSL
            </p>
        </form>

        <!-- Bank 3DS challenge renders here, inline on the page. It must stay OUTSIDE the payment
             <form>: the gateway's challenge markup contains its own <form>, and browsers drop a form
             nested inside another one when the HTML is inserted, leaving nothing to submit. -->
        <div id="mpgs-3ds-challenge" class="w-full"></div>
    </div>
</template>

<style scoped>
/* Keep this box a plain block, not flex. The gateway measures the readonly input while its
   frame still sits beside it, then copies that width and every computed style into the
   field inside the frame. In a flex row the frame squeezes the input to 0px, so the real
   field inside the frame ends up 0px wide and cannot be typed into. */
.mpgs-field {
    display: block;
    width: 100%;
    height: 42px;
    border: 0;
    background: transparent;
    outline: none;
}

.mpgs-field-wrap :deep(iframe) {
    display: block;
}

/* Loading skeleton bar: the same neutral slate shimmer the Square and Revolut pay pages use. */
.mpgs-skeleton-bar {
    background: linear-gradient(90deg, #f1f5f9 25%, #e2e8f0 50%, #f1f5f9 75%);
    background-size: 200% 100%;
    animation: mpgs-shimmer 1.4s ease-in-out infinite;
}

@keyframes mpgs-shimmer {
    0%   { background-position: 200% 0; }
    100% { background-position: -200% 0; }
}

/* Focus ring on the wrapper when its hosted field frame has focus. */
.mpgs-field-wrap:focus-within {
    border-color: var(--brand-primary);
    box-shadow: 0 0 0 2px color-mix(in srgb, var(--brand-primary) 15%, transparent);
}
</style>
