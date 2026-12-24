<script setup lang="ts">
import { Head, router, useHttp } from '@inertiajs/vue3'
import { AlertCircle, X } from 'lucide-vue-next'
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { storeConsent } from '@/actions/App/Http/Controllers/ClientPaymentController'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogContent, DialogTitle, DialogClose, DialogDescription } from '@/components/ui/dialog'
import { Label } from '@/components/ui/label'
import PaymentLayout from '@/layouts/PaymentLayout.vue'
import { mountDodoEmbed, unmountDodoEmbed } from '@/lib/dodoEmbed'
import type { DodoBreakdown, DodoEmbedEvent } from '@/lib/dodoEmbed'
import { formatMoney } from '@/lib/utils'

type Policy = { key: string; title: string; version: string; html: string }

const props = defineProps<{
    payment: {
        uuid: string
        reference_code: string | null
        amount: number
        currency: string
        service: string | null
        package: string | null
    }
    brand: {
        name: string
        slug: string
        logo_url: string | null
        primary_color: string
        secondary_color: string
    }
    policies: Policy[]
    hasConsent: boolean
    hasSession: boolean
    returnStatus: 'succeeded' | 'failed' | null
    checkoutMode: 'redirect' | 'embed'
    dodoEnvironment: 'test' | 'live'
}>()

// Fixed client messages (spec 0017, AC-9). Dodo text never reaches this page.
const FIXED = {
    busy: 'Your payment is being prepared. Please try again in a moment.',
    unavailable: 'This payment link can no longer be used.',
    tooMany: 'Too many attempts. Please try again later.',
    failed: 'We could not start your payment. Please try again.',
    declined: 'Your payment was not completed. Please try again.',
    frameFailed: 'Your payment could not be shown here. Please try again.',
    frameStalled: 'The payment form did not load. You can pay on our payment partner\'s page instead.',
    consent: 'You must agree to the Terms & Conditions, Refund Policy, and Privacy Policy before proceeding.',
} as const

// 'ready': consent plus Pay now. 'starting': waiting for the checkout endpoint.
// 'waiting': the payment has a Dodo session or the client came back paid, polling. 'timed-out': 10 minutes of waiting.
type UiState = 'ready' | 'starting' | 'waiting' | 'timed-out'

// Spec 0018: embed mode draws Dodo's form in a frame on this page. Redirect mode (spec 0017) is untouched.
const isEmbed = props.checkoutMode === 'embed'
// Dodo may return the client to this page inside its own frame; then only a blank notice shows (AC-12).
const inFrame = typeof window !== 'undefined' && window.self !== window.top
const FRAME_ELEMENT_ID = 'dodo-inline-checkout'
const FRAME_READY_MS = 15000

// 'idle': nothing mounted. 'loading' / 'mounted': the frame is up. 'failed': Try again. 'stalled': fallback button.
type EmbedState = 'idle' | 'loading' | 'mounted' | 'failed' | 'stalled'
const embedState = ref<EmbedState>('idle')
const breakdown = ref<DodoBreakdown | null>(null)
const savedUrl = ref<string | null>(null)
let readyTimer: ReturnType<typeof setTimeout> | null = null

const STORAGE_KEY = `dodo-confirming:${props.payment.uuid}`
const POLL_INTERVAL_MS = 3000
const GIVE_UP_MS = 10 * 60 * 1000

const uiState = ref<UiState>('ready')
const message = ref<string | null>(null)
const canRetry = ref(false)

const consent = ref(true)
const consentError = ref<string | undefined>(undefined)
const consentBusy = ref(false)
const activePolicy = ref<Policy | null>(null)
const policyScrolled = ref(false)

function openPolicy(key: string): void {
    const found = props.policies.find((p) => p.key === key)

    if (found) {
        policyScrolled.value = false
        activePolicy.value = found
    }
}

function onPolicyScroll(event: Event): void {
    policyScrolled.value = (event.target as HTMLElement).scrollTop > 4
}

function blockCopyKeys(event: KeyboardEvent): void {
    if ((event.ctrlKey || event.metaKey) && ['c', 'a', 'x', 's', 'p'].includes(event.key.toLowerCase())) {
        event.preventDefault()
    }
}

function csrfHeaders(): Record<string, string> {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/)

    return {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        ...(match ? { 'X-XSRF-TOKEN': decodeURIComponent(match[1]) } : {}),
    }
}

// The confirming state and its start time outlive the stripped query string and a reload (AC-9).
// Storage may be blocked, so every access is guarded.
function readStartedAt(): number | null {
    try {
        const raw = window.sessionStorage.getItem(STORAGE_KEY)
        const parsed = raw ? (JSON.parse(raw) as { startedAt?: unknown }) : null

        return parsed && typeof parsed.startedAt === 'number' ? parsed.startedAt : null
    } catch {
        return null
    }
}

function writeStartedAt(value: number | null): void {
    try {
        if (value === null) {
            window.sessionStorage.removeItem(STORAGE_KEY)
        } else {
            window.sessionStorage.setItem(STORAGE_KEY, JSON.stringify({ startedAt: value }))
        }
    } catch {
        // Storage blocked: the waiting state still works until the next reload.
    }
}

let pollTimer: ReturnType<typeof setInterval> | null = null
let startedAt = 0

function stopPolling(): void {
    if (pollTimer !== null) {
        clearInterval(pollTimer)
        pollTimer = null
    }
}

function giveUpIfDue(): boolean {
    // Wall clock time since the first return, not visible time (AC-9).
    if (Date.now() - startedAt >= GIVE_UP_MS) {
        stopPolling()
        uiState.value = 'timed-out'

        return true
    }

    return false
}

async function pollStatus(): Promise<void> {
    if (giveUpIfDue()) {
        return
    }

    // Poll only while the tab is visible.
    if (document.visibilityState !== 'visible') {
        return
    }

    try {
        const response = await fetch(`/pay/${props.payment.uuid}/dodo/status`, { headers: { Accept: 'application/json' } })
        const data = await response.json().catch(() => ({}))

        if (data.state === 'completed') {
            stopPolling()
            writeStartedAt(null)
            router.visit(`/pay/${props.payment.uuid}/success`)

            return
        }

        if (data.state === 'unavailable') {
            stopPolling()
            writeStartedAt(null)
            router.visit(`/pay/${props.payment.uuid}`)

            return
        }
    } catch {
        // Transient network error: keep trying until the give up time.
    }

    giveUpIfDue()
}

function startWaiting(quiet = false): void {
    // The quiet poll (embed, after Pay is clicked in the frame) keeps the frame visible so a failed card can retry.
    if (!quiet) {
        uiState.value = 'waiting'
    }

    startedAt = readStartedAt() ?? Date.now()
    writeStartedAt(startedAt)

    if (giveUpIfDue()) {
        return
    }

    if (pollTimer === null) {
        pollTimer = setInterval(pollStatus, POLL_INTERVAL_MS)
        void pollStatus()
    }
}

// "Check again" after the give up time starts a fresh wait; the saved start time would time out at once.
function checkAgain(): void {
    writeStartedAt(Date.now())
    startWaiting()
}

// Gate for Pay now: records consent for the audit trail before anything is created at Dodo.
async function recordConsent(): Promise<boolean> {
    if (!consent.value) {
        consentError.value = FIXED.consent

        return false
    }

    if (props.hasConsent) {
        return true
    }

    consentBusy.value = true
    let recorded = false
    await useHttp({ accepted: true }).post(storeConsent(props.payment.uuid).url, {
        onSuccess: () => {
            recorded = true
        },
    })
    consentBusy.value = false

    return recorded
}

async function payNow(): Promise<void> {
    message.value = null
    canRetry.value = false
    consentError.value = undefined

    if (!(await recordConsent())) {
        if (consent.value) {
            message.value = FIXED.failed
            canRetry.value = true
        }

        return
    }

    uiState.value = 'starting'

    try {
        const response = await fetch(`/pay/${props.payment.uuid}/dodo/checkout`, {
            method: 'POST',
            headers: csrfHeaders(),
            body: '{}',
        })

        if (!response.ok) {
            uiState.value = 'ready'

            if (response.status === 409) {
                message.value = FIXED.busy
                canRetry.value = true
            } else if (response.status === 422) {
                message.value = FIXED.unavailable
            } else if (response.status === 429) {
                message.value = FIXED.tooMany
            } else {
                message.value = FIXED.failed
                canRetry.value = true
            }

            return
        }

        const data: { url?: string; state?: string } = await response.json().catch(() => ({}))

        // A payment already in flight at Dodo: wait for the webhook instead of opening a second checkout.
        if (data.state === 'waiting') {
            startWaiting()

            return
        }

        // Only an https address is followed; anything else is a failure, never a redirect.
        if (typeof data.url === 'string' && data.url.startsWith('https://')) {
            window.location.assign(data.url)

            return
        }

        uiState.value = 'ready'
        message.value = FIXED.failed
        canRetry.value = true
    } catch {
        // The client sees the fixed message. No card values exist on this page.
        uiState.value = 'ready'
        message.value = FIXED.failed
        canRetry.value = true
    }
}

function stripReturnQuery(): void {
    const url = new URL(window.location.href)

    if (url.search !== '') {
        // Dodo appends payment_id, status and email to the return address; none of them are used.
        url.search = ''
        window.history.replaceState(window.history.state, '', url.pathname + url.hash)
    }
}

// Frame stall reports (AC-9): a fixed event name, Dodo's short code and message. Fire and forget, never blocks.
function reportEvent(event: string, code: string | null = null, text: string | null = null): void {
    void fetch(`/pay/${props.payment.uuid}/dodo/event`, {
        method: 'POST',
        headers: csrfHeaders(),
        body: JSON.stringify({ event, code: code?.slice(0, 200) ?? null, message: text?.slice(0, 500) ?? null }),
    }).catch(() => undefined)
}

function clearReadyTimer(): void {
    if (readyTimer !== null) {
        clearTimeout(readyTimer)
        readyTimer = null
    }
}

function closeFrame(): void {
    clearReadyTimer()
    unmountDodoEmbed()
}

function onFrameEvent(event: DodoEmbedEvent): void {
    if (event.kind === 'ready') {
        clearReadyTimer()
        embedState.value = 'mounted'
    } else if (event.kind === 'breakdown') {
        breakdown.value = event.breakdown

        // Staging showed the frame draws and sends its totals but never sends form_ready, so the first totals event
        // also means the frame is up. Only while still loading: a later totals event must not undo a failure.
        if (embedState.value === 'loading') {
            clearReadyTimer()
            embedState.value = 'mounted'
        }
    } else if (event.kind === 'pay_clicked') {
        // A hint only: start asking whether the webhook has completed the payment (AC-7).
        startWaiting(true)
    } else if (event.kind === 'error' || event.kind === 'expired') {
        // A completed poll answer still wins: the poll keeps running behind this message (AC-8c).
        reportEvent(event.kind === 'error' ? 'frame_error' : 'link_expired', event.kind === 'error' ? event.code : null, event.kind === 'error' ? event.message : null)
        closeFrame()
        embedState.value = 'failed'
        message.value = FIXED.frameFailed
    }
}

async function mountEmbed(): Promise<void> {
    message.value = null
    consentError.value = undefined

    // No Dodo session is created before consent is recorded, and nothing mounts without it (AC-4).
    if (!consent.value) {
        consentError.value = FIXED.consent
        embedState.value = 'idle'

        return
    }

    embedState.value = 'loading'

    if (!(await recordConsent())) {
        embedState.value = 'idle'
        message.value = FIXED.failed

        return
    }

    try {
        const response = await fetch(`/pay/${props.payment.uuid}/dodo/checkout`, { method: 'POST', headers: csrfHeaders(), body: '{}' })

        if (!response.ok) {
            embedState.value = 'failed'
            message.value = response.status === 409 ? FIXED.busy : response.status === 422 ? FIXED.unavailable : response.status === 429 ? FIXED.tooMany : FIXED.failed

            return
        }

        const data: { url?: string; state?: string } = await response.json().catch(() => ({}))

        if (data.state === 'waiting') {
            closeFrame()
            embedState.value = 'idle'
            startWaiting()

            return
        }

        if (typeof data.url !== 'string' || !data.url.startsWith('https://')) {
            embedState.value = 'failed'
            message.value = FIXED.failed

            return
        }

        savedUrl.value = data.url
        await nextTick()
        readyTimer = setTimeout(() => {
            reportEvent('frame_not_ready')
            closeFrame()
            embedState.value = 'stalled'
            message.value = FIXED.frameStalled
        }, FRAME_READY_MS)

        await mountDodoEmbed({ mode: props.dodoEnvironment, checkoutUrl: data.url, elementId: FRAME_ELEMENT_ID, onEvent: onFrameEvent })
    } catch (error) {
        const sdkMissing = error instanceof Error && error.message === 'sdk_not_loaded'

        reportEvent(sdkMissing ? 'sdk_not_loaded' : 'mount_failed')
        closeFrame()
        embedState.value = savedUrl.value !== null ? 'stalled' : 'failed'
        message.value = savedUrl.value !== null ? FIXED.frameStalled : FIXED.failed
    }
}

// "Try again": the checkout endpoint replaces a session where a payment already failed, then a fresh frame mounts.
function retryEmbed(): void {
    closeFrame()
    void mountEmbed()
}

// "Pay on Dodo's page instead": the same saved checkout address, https only.
function payOnDodoPage(): void {
    if (savedUrl.value !== null && savedUrl.value.startsWith('https://')) {
        window.location.assign(savedUrl.value)
    }
}

const frameSummary = computed(() => {
    const b = breakdown.value

    if (!b || b.total === null) {
        return null
    }

    const currency = (b.currency ?? props.payment.currency).toLowerCase()

    return {
        item: props.payment.package ?? props.payment.service ?? 'Payment',
        subTotal: b.subTotal !== null ? formatMoney(b.subTotal, currency) : null,
        tax: b.tax !== null ? formatMoney(b.tax, currency) : null,
        total: `${formatMoney(b.total, currency)} ${currency.toUpperCase()}`,
    }
})

// If the box is ticked again after an unticked load, the frame mounts then.
watch(consent, (ticked) => {
    if (isEmbed && ticked && embedState.value === 'idle' && uiState.value === 'ready') {
        void mountEmbed()
    }
})

onMounted(() => {
    // Inside Dodo's own frame nothing runs: the top page keeps polling (AC-12).
    if (inFrame) {
        return
    }

    stripReturnQuery()

    // A failed return shows the fixed message and Pay now again (the saved session is reused while it lives).
    if (props.returnStatus === 'failed') {
        writeStartedAt(null)
        message.value = FIXED.declined

        // Embed: show the message and a fresh frame (the endpoint replaces the failed session).
        if (isEmbed) {
            void mountEmbed().then(() => {
                message.value = message.value ?? FIXED.declined
            })
        }

        return
    }

    // Wait for the webhook only after a real paid return or a saved wait. A client who opened Dodo and came back
    // without paying (Back button, reopened link) still sees Pay now, with a note not to pay twice (AC-9).
    if (props.returnStatus === 'succeeded' || readStartedAt() !== null) {
        startWaiting()

        return
    }

    if (isEmbed) {
        void mountEmbed()
    }
})

onBeforeUnmount(() => {
    stopPolling()
    closeFrame()
})
</script>

<template>
    <PaymentLayout
        :brand="props.brand"
        provider="dodo"
        wide
        :payment="{
            uuid: payment.uuid,
            reference_code: payment.reference_code,
            amount: payment.amount,
            currency: payment.currency,
            service: payment.service,
            package: payment.package,
            status: 'pending',
        }"
    >
        <Head :title="`Pay ${props.brand.name}`" />

        <!-- Dodo returned the client inside its own frame: show a blank notice only, the top page keeps polling (AC-12). -->
        <div v-if="inFrame" class="py-12 text-center text-sm text-slate-500">Payment received, confirming</div>

        <div v-else class="form-content space-y-6" :style="{ '--brand-primary': brand.primary_color }">
            <template v-if="uiState !== 'timed-out'">
                <div>
                    <h1 class="text-2xl font-bold tracking-tight text-slate-900">Complete your payment</h1>
                    <p v-if="isEmbed" class="text-sm text-slate-500 mt-1.5 leading-relaxed">
                        You will pay securely below. You will see a receipt once the payment is confirmed.
                    </p>
                    <p v-else class="text-sm text-slate-500 mt-1.5 leading-relaxed">
                        You will pay securely on our payment partner's page, then come back here. You will see a receipt once the payment is confirmed.
                    </p>
                </div>

                <Alert v-if="uiState === 'waiting'">
                    <AlertCircle class="size-4" />
                    <AlertDescription>We are confirming your payment. Please do not pay again.</AlertDescription>
                </Alert>

                <template v-if="uiState === 'ready' || uiState === 'starting'">
                    <Alert v-if="message" variant="destructive">
                        <AlertCircle class="size-4" />
                        <AlertDescription>{{ message }}</AlertDescription>
                    </Alert>

                    <Alert v-if="hasSession && !message && !isEmbed">
                        <AlertCircle class="size-4" />
                        <AlertDescription>
                            You may have already started this payment. If you paid, please do not pay again.
                            <button type="button" class="underline cursor-pointer" @click="startWaiting()">Check my payment</button>
                        </AlertDescription>
                    </Alert>

                    <div class="space-y-3">
                        <div class="flex items-baseline justify-between rounded-lg border border-slate-200 px-4 py-3">
                            <span class="text-sm text-slate-500">Amount due</span>
                            <span class="text-lg font-semibold text-slate-900">{{ formatMoney(payment.amount, payment.currency) }}</span>
                        </div>

                        <!-- Embed (spec 0018): Dodo draws the form and its own footer; there is no Pay now button. -->
                        <template v-if="isEmbed">
                            <div v-if="frameSummary" class="space-y-1 rounded-lg border border-slate-200 px-4 py-3 text-sm text-slate-600" data-test="dodo-summary">
                                <div class="flex justify-between"><span>{{ frameSummary.item }}</span><span v-if="frameSummary.subTotal">{{ frameSummary.subTotal }}</span></div>
                                <div v-if="frameSummary.tax" class="flex justify-between"><span>Tax</span><span>{{ frameSummary.tax }}</span></div>
                                <div class="flex justify-between font-semibold text-slate-900"><span>Total</span><span>{{ frameSummary.total }}</span></div>
                            </div>

                            <p v-if="embedState === 'loading'" class="text-sm text-slate-500">Loading the payment form</p>
                            <div v-show="embedState === 'loading' || embedState === 'mounted'" :id="FRAME_ELEMENT_ID" class="w-full" />

                            <Button v-if="embedState === 'stalled'" type="button" class="w-full cursor-pointer" variant="outline" @click="payOnDodoPage">
                                Pay on Dodo's page instead
                            </Button>
                            <Button v-else-if="embedState === 'failed' || (embedState === 'idle' && consent && message)" type="button" class="w-full cursor-pointer" @click="retryEmbed">
                                Try again
                            </Button>
                        </template>

                        <Button
                            v-else
                            type="button"
                            class="w-full bg-[var(--btn-color)] text-[color:var(--guest-button-text,#fff)] hover:bg-[var(--btn-color)]/90 focus-visible:ring-[var(--btn-color)]/50 font-semibold cursor-pointer"
                            :style="{ '--btn-color': `var(--guest-button, ${brand.secondary_color || brand.primary_color})` }"
                            :disabled="uiState === 'starting' || consentBusy"
                            @click="payNow"
                        >
                            {{ uiState === 'starting' ? 'Preparing…' : canRetry ? 'Try again' : 'Pay now' }}
                        </Button>
                    </div>
                </template>

                <!-- Compliance footer: consent + policy links -->
                <div class="mt-8 space-y-2.5 border-t border-slate-100 pt-5">
                    <div class="flex items-start gap-2">
                        <Checkbox
                            id="policy-consent"
                            v-model="consent"
                            :aria-invalid="!!consentError"
                            :disabled="consentBusy || uiState !== 'ready' || (isEmbed && embedState !== 'idle')"
                            class="mt-px size-3.5 shrink-0 data-[state=checked]:!bg-slate-400 data-[state=checked]:!border-slate-400 data-[state=checked]:!text-white"
                            @update:model-value="consentError = undefined"
                        />
                        <Label for="policy-consent" class="text-[11px] font-normal leading-relaxed text-slate-400">
                            I have read, understood, and agree to the Terms &amp; Conditions, Refund Policy, and Privacy Policy.
                        </Label>
                    </div>

                    <p v-if="consentError" class="flex items-start gap-1.5 pl-[1.35rem] text-[11px] font-medium text-red-600">
                        <AlertCircle class="mt-px size-3 shrink-0" />
                        <span>{{ consentError }}</span>
                    </p>

                    <div class="flex flex-wrap items-center justify-center gap-x-2 gap-y-1 text-[11px] text-slate-400">
                        <button type="button" class="policy-link" @click="openPolicy('terms')">Terms &amp; Conditions</button>
                        <span aria-hidden="true">·</span>
                        <button type="button" class="policy-link" @click="openPolicy('refund')">Refund Policy</button>
                        <span aria-hidden="true">·</span>
                        <button type="button" class="policy-link" @click="openPolicy('privacy')">Privacy Policy</button>
                    </div>
                </div>
            </template>

            <!-- Past the 10 minute give up time: no more polling; the webhook still completes the payment. -->
            <template v-else>
                <div class="flex flex-col items-center gap-4 py-12 text-center">
                    <div>
                        <h1 class="text-lg font-semibold text-slate-900">Still confirming your payment</h1>
                        <p class="text-sm text-slate-500 mt-1.5 leading-relaxed">
                            We are still confirming your payment. Please do not pay again. You will get a receipt by email once it is confirmed.
                        </p>
                    </div>
                    <Button variant="outline" @click="checkAgain">Check again</Button>
                </div>
            </template>

            <Dialog :open="!!activePolicy" @update:open="(open: boolean) => { if (!open) activePolicy = null }">
                <DialogContent
                    :show-close-button="false"
                    class="policy-dialog flex max-h-[72vh] w-full max-w-[calc(100%-2rem)] flex-col gap-0 overflow-hidden rounded-2xl border-0 p-0 sm:max-w-lg"
                    :style="{ '--brand-primary': brand.primary_color }"
                >
                    <div
                        class="relative z-10 flex shrink-0 items-center justify-between gap-4 border-b border-slate-200 px-5 py-3.5 transition-shadow duration-200"
                        :class="policyScrolled ? 'policy-header-elevated' : ''"
                    >
                        <DialogTitle class="text-[17px] font-semibold leading-snug tracking-[-0.01em] text-slate-900">
                            {{ activePolicy?.title }}
                        </DialogTitle>
                        <DialogClose class="-mr-1 flex size-8 shrink-0 items-center justify-center rounded-md text-slate-500 transition-colors hover:bg-slate-100 hover:text-slate-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-slate-300">
                            <X class="size-4" />
                            <span class="sr-only">Close</span>
                        </DialogClose>
                    </div>
                    <DialogDescription class="sr-only">{{ activePolicy?.title }} — policy document</DialogDescription>

                    <div
                        tabindex="0"
                        class="policy-prose flex-1 overflow-y-auto px-5 pb-6 pt-4 sm:px-6"
                        @scroll="onPolicyScroll"
                        @copy.prevent
                        @cut.prevent
                        @contextmenu.prevent
                        @dragstart.prevent
                        @keydown="blockCopyKeys"
                        v-html="activePolicy?.html"
                    />
                </DialogContent>
            </Dialog>
        </div>
    </PaymentLayout>
</template>

<style scoped>
.policy-link {
    color: inherit;
    cursor: pointer;
    border-radius: 0.25rem;
    text-underline-offset: 2px;
    transition: color 0.15s ease;
}
.policy-link:hover {
    color: hsl(215, 16%, 38%);
    text-decoration: underline;
}
.policy-link:focus-visible {
    outline: none;
    box-shadow: 0 0 0 2px color-mix(in srgb, var(--brand-primary) 35%, transparent);
}

.policy-dialog {
    border-radius: 1rem !important;
    border: 1px solid hsl(214 20% 90%) !important;
    box-shadow:
        0 12px 32px -12px rgba(15, 23, 42, 0.18),
        0 2px 6px -2px rgba(15, 23, 42, 0.08) !important;
}

.policy-header-elevated {
    box-shadow: 0 3px 8px -4px rgba(15, 23, 42, 0.16);
}

.policy-prose {
    user-select: none;
    -webkit-user-select: none;
    -ms-user-select: none;
    color: hsl(215, 19%, 35%);
    font-size: 0.9rem;
    line-height: 1.72;
}
.policy-prose:focus-visible {
    outline: none;
}
.policy-prose :deep(h1) {
    display: none;
}
.policy-prose :deep(h2) {
    font-size: 0.95rem;
    font-weight: 500;
    color: hsl(222, 30%, 18%);
    margin-top: 1.6rem;
    margin-bottom: 0.5rem;
}
.policy-prose :deep(h2:first-of-type) {
    margin-top: 0.25rem;
}
.policy-prose :deep(p) {
    margin-bottom: 0.85rem;
}
.policy-prose :deep(ul),
.policy-prose :deep(ol) {
    margin: 0.5rem 0 1rem;
    padding-left: 1.35rem;
}
.policy-prose :deep(ul) {
    list-style: disc;
}
.policy-prose :deep(ol) {
    list-style: decimal;
}
.policy-prose :deep(li) {
    margin-bottom: 0.4rem;
    padding-left: 0.15rem;
}
.policy-prose :deep(strong) {
    font-weight: 600;
    color: hsl(222, 47%, 20%);
}
.policy-prose :deep(a) {
    color: var(--brand-primary);
    text-decoration: underline;
    text-underline-offset: 2px;
}

.form-content {
    animation: contentIn 0.4s ease-out 0.22s both;
}

@keyframes contentIn {
    from { opacity: 0; transform: translateY(10px); }
    to   { opacity: 1; transform: translateY(0); }
}
</style>
