<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref, type Component } from 'vue';
import {
    ArrowLeft, Ban, Check, CheckCircle2,
    Clock4, Copy, Link2, LockKeyhole, LockOpen, Pencil, Plus, Trash2, XCircle,
} from 'lucide-vue-next';
import { Button } from '@/components/ui/button';
import ConfirmDeleteDialog from '@/components/ConfirmDeleteDialog.vue';
import PaymentAttemptLog, { type PaymentAttemptLogData } from '@/components/payments/PaymentAttemptLog.vue';
import PaymentProviderBadge from '@/components/PaymentProviderBadge.vue';
import PaymentStatusBadge from '@/components/PaymentStatusBadge.vue';
import { withBase } from '@/lib/basePath';
import { payLink } from '@/lib/payLink';
import { Card } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog';

type PaymentDetail = {
    uuid: string;
    reference_code: string | null;
    reference_slug: string | null;
    short_code: string | null;
    amount: number;
    currency: string;
    status: string;
    client_name: string;
    client_email: string;
    country_name: string | null;
    service: string | null;
    package: string | null;
    note: string | null;
    brand_name: string;
    account_name: string | null;
    provider: string;
    provider_label: string;
    relationship_manager_name: string | null;
    created_at: string;
    provider_reference: string | null;
    /** Ziina only: paid, or about to be paid, through a test link. */
    is_test: boolean;
    paid_at: string | null;
    expires_at: string | null;
    /** Admin only: when the card attempt lock ends, or null when not locked. */
    card_locked_until: string | null;
    /** Screenshot of the client's success page, or null when none was captured. */
    proof_url: string | null;
    proof_uploaded_at: string | null;
};

type AttemptRow = {
    sequence: number;
    reference: string | null;
    status: string;
    reason: string | null;
    started_at: string;
    /** NMI only: the customer's browser and device, for support. */
    client_info?: string | null;
    /** Kurv only: Kurv's status and result code for the lookup. */
    status_detail?: string | null;
    /** Kurv only: what triggered the lookup (callback, poll or sweep). */
    source?: string;
};

// Authorize.net payments made before attempts were stored have no rows, only the summary.
type AttemptHistory =
    | { provider: 'mpgs'; rows: AttemptRow[] }
    | {
        provider: 'kurv';
        rows: AttemptRow[];
        summary: { kurv_request_id: string | null; kurv_payment_id: string | null; charge_started_at: string | null };
    }
    | { provider: 'nmi'; rows: AttemptRow[] }
    | {
        provider: 'worldpay';
        rows: AttemptRow[];
        summary: {
            worldpay_payment_id: string | null;
            page_count: number;
            charge_attempt_count: number;
            charge_started_at: string | null;
            has_duplicate: boolean;
            has_unsettled_charge: boolean;
        };
    }
    | {
        provider: 'authorizenet';
        rows: AttemptRow[];
        summary: { first_attempt_at: string | null; last_attempt_at: string | null; transaction_id: string | null; status: string };
    };

type FrameEvent = {
    id: number;
    event: string;
    code: string | null;
    message: string | null;
    client_info: string | null;
    created_at: string | null;
};

// Plain words for each Dodo embed frame event (spec 0018, AC-10).
const frameEventLabels: Record<string, string> = {
    sdk_not_loaded: 'Dodo script did not load',
    frame_not_ready: 'Payment form did not load in 15 seconds',
    frame_error: 'Payment form reported an error',
    link_expired: 'Payment session expired',
    mount_failed: 'Payment form could not open',
    // Paddle pay page events (spec 0019, AC-15).
    sdk_load_failed: 'Paddle script did not load',
    init_failed: 'Paddle checkout could not start',
    checkout_error: 'Payment form reported an error',
    checkout_failed: 'A card payment failed in the form',
    timed_out: 'Payment form did not load in time',
};

const proofOpen = ref(false);

const props = defineProps<{
    payment: PaymentDetail;
    isAdmin: boolean;
    canCreate: boolean;
    canViewStripeAccount: boolean;
    attempts: AttemptHistory | null;
    attemptLog: PaymentAttemptLogData | null;
    frameEvents: FrameEvent[] | null;
}>();

// Attempt statuses reuse the payment badge tones.
const attemptTone: Record<string, string> = {
    approved: 'completed',
    declined: 'failed',
    hard_error: 'failed',
    prepared: 'pending',
    pending: 'pending',
    abandoned: 'cancelled',
    // Worldpay card attempts
    refused: 'failed',
    challenge_failed: 'failed',
    challenge_required: 'pending',
    not_found: 'cancelled',
    // Kurv and Worldpay lookups
    paid: 'completed',
    mismatch: 'failed',
    duplicate: 'failed',
    closed: 'cancelled',
    unknown: 'pending',
    // Authorize.net
    sent: 'pending',
    held: 'pending',
    unclear: 'pending',
    check_details: 'failed',
    error: 'failed',
    // NMI
    '3ds_failed': 'failed',
    page_issue: 'failed',
};

const deleteOpen = ref(false);
const deleteForm = useForm({});

const releasing = ref(false);

function releaseLock() {
    releasing.value = true;
    router.patch(`/payments/${props.payment.uuid}/reset-lock`, {}, {
        preserveScroll: true,
        onFinish: () => {
            releasing.value = false;
        },
    });
}

function executeDelete() {
    deleteForm.delete(`/payments/${props.payment.uuid}`, {
        onSuccess: () => { deleteOpen.value = false; },
    });
}

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Payments', href: '/payments' },
            { title: 'Payment link', href: '#' },
        ],
    },
});

// /pay/{uuid} is the client-facing route (Phase 5). Show page is /payments/{uuid} (auth-only).
const shareableLink = payLink(props.payment);

const copied = ref(false);

async function copyLink(): Promise<void> {
    try {
        await navigator.clipboard.writeText(shareableLink);
    } catch {
        const el = document.createElement('textarea');
        el.value = shareableLink;
        document.body.appendChild(el);
        el.select();
        document.execCommand('copy');
        document.body.removeChild(el);
    }
    copied.value = true;
    setTimeout(() => { copied.value = false; }, 2000);
}

function formatAmount(cents: number, currency: string): string {
    return new Intl.NumberFormat(
        currency === 'gbp' ? 'en-GB' : currency === 'pkr' ? 'en-PK' : 'en-US',
        { style: 'currency', currency: currency.toUpperCase() }
    ).format(cents / 100);
}

function formatDateTime(iso: string): string {
    return new Date(iso).toLocaleString('en-GB', {
        day: 'numeric', month: 'short', year: 'numeric',
        hour: '2-digit', minute: '2-digit',
    });
}

function titleCase(str: string | null): string {
    if (!str) return '—';
    return str.charAt(0).toUpperCase() + str.slice(1);
}

const referenceLabel = computed(() => props.payment.reference_code ?? 'NO REFERENCE');

const providerReferenceLabels: Record<string, string> = {
    stripe: 'Stripe PI',
    revolut: 'Revolut Order',
    square: 'Square Payment ID',
    viva: 'Viva Order/Transaction ID',
    clover: 'Clover Payment ID',
    mpgs: 'Online Bank Order ID',
    authorizenet: 'Authorize.net Transaction ID',
    whop: 'Whop Payment ID',
    kurv: 'Kurv Payment ID',
    nmi: 'NMI Transaction ID',
    worldpay: 'Worldpay Payment ID',
    dodo: 'Dodo Payment ID',
    paddle: 'Paddle Transaction ID',
    ziina: 'Ziina Payment ID',
};

// Unknown providers fall back to Stripe's label, as the old inline ternary did.
// MPGS is shown to staff as "Online Bank" on this page only.
const providerName = computed(() => (props.payment.provider === 'mpgs' ? 'Online Bank' : props.payment.provider_label));

const providerReferenceLabel = computed(() => providerReferenceLabels[props.payment.provider] ?? providerReferenceLabels.stripe);

type Tone = 'done' | 'pending' | 'failed' | 'muted';
type TimelineStep = { label: string; date: string; tone: Tone; icon: Component };

const dotClasses: Record<Tone, string> = {
    done: 'bg-emerald-600 text-white',
    pending: 'bg-amber-400 text-white animate-pulse',
    failed: 'bg-red-500 text-white',
    muted: 'bg-zinc-300 text-zinc-600 dark:bg-zinc-700 dark:text-zinc-300',
};

const timeline = computed<TimelineStep[]>(() => {
    const p = props.payment;
    const steps: TimelineStep[] = [
        {
            label: 'Payment link created',
            date: formatDateTime(p.created_at),
            tone: 'done',
            icon: Plus,
        },
    ];

    if (p.status === 'completed') {
        steps.push({
            label: 'Payment received',
            date: p.paid_at ? formatDateTime(p.paid_at) : '—',
            tone: 'done',
            icon: CheckCircle2,
        });
    } else if (p.status === 'failed') {
        steps.push({
            label: 'Payment failed',
            date: p.paid_at ? formatDateTime(p.paid_at) : 'Last attempt',
            tone: 'failed',
            icon: XCircle,
        });
    } else if (p.status === 'cancelled') {
        steps.push({
            label: 'Cancelled',
            date: '—',
            tone: 'muted',
            icon: Ban,
        });
    } else {
        steps.push({
            label: 'Awaiting payment',
            date: p.expires_at ? `Expires ${formatDateTime(p.expires_at)}` : 'No expiry',
            tone: 'pending',
            icon: Clock4,
        });
    }

    return steps;
});

const labelClass = 'text-[11px] font-semibold uppercase tracking-widest text-muted-foreground';
</script>

<template>
    <Head title="Payment Link" />

    <div class="space-y-6 p-4 sm:p-6">
        <!-- Top bar -->
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div class="space-y-2 max-sm:w-full">
                <Button variant="ghost" size="sm" as-child class="-ml-2 text-muted-foreground">
                    <Link href="/payments">
                        <ArrowLeft class="mr-1 size-4" />
                        Back to payments
                    </Link>
                </Button>
                <div class="flex items-center gap-3 max-sm:justify-between sm:flex-wrap">
                    <h1 class="min-w-0 text-xl font-semibold tracking-tight sm:text-3xl">
                        <span class="max-sm:sr-only">Payment </span><span class="font-mono">{{ referenceLabel }}</span>
                    </h1>
                    <PaymentStatusBadge :status="payment.status" />
                </div>
            </div>
            <div class="hidden items-center gap-2 sm:flex">
                <Button v-if="canCreate" as-child>
                    <Link href="/payments/create">
                        <Plus class="mr-1 size-4" />
                        New payment
                    </Link>
                </Button>
                <Button v-if="payment.status === 'pending'" variant="outline" as-child>
                    <Link :href="`/payments/${payment.uuid}/edit`">
                        <Pencil class="mr-1 size-4" />
                        Edit
                    </Link>
                </Button>
                <Button
                    v-if="isAdmin"
                    variant="outline"
                    class="text-destructive hover:text-destructive"
                    :disabled="deleteForm.processing"
                    @click="deleteOpen = true"
                >
                    <Trash2 class="mr-1 size-4" />
                    Delete
                </Button>
            </div>
        </div>

        <!-- Phone and tablet: payment link first, then Edit and Delete -->
        <div class="space-y-3 lg:hidden">
            <Card class="gap-0 px-4 py-4">
                <div :class="[labelClass, 'flex items-center gap-1.5']">
                    <Link2 class="size-3.5" />
                    Payment link
                </div>
                <Button class="mt-3 h-11 w-full" @click="copyLink">
                    <Check v-if="copied" class="size-4" />
                    <Copy v-else class="size-4" />
                    {{ copied ? 'Copied!' : 'Copy link' }}
                </Button>
                <p class="mt-2.5 text-xs text-muted-foreground">Share with your client to collect payment.</p>
            </Card>
            <div v-if="canCreate || payment.status === 'pending' || isAdmin" class="grid grid-cols-2 gap-2 sm:hidden [&>*:only-child]:col-span-2">
                <Button v-if="canCreate" as-child class="col-span-2 h-10">
                    <Link href="/payments/create">
                        <Plus class="mr-1 size-4" />
                        New payment
                    </Link>
                </Button>
                <Button v-if="payment.status === 'pending'" variant="outline" as-child class="h-10">
                    <Link :href="`/payments/${payment.uuid}/edit`">
                        <Pencil class="mr-1 size-4" />
                        Edit
                    </Link>
                </Button>
                <Button
                    v-if="isAdmin"
                    variant="outline"
                    class="h-10 text-destructive hover:text-destructive"
                    :disabled="deleteForm.processing"
                    @click="deleteOpen = true"
                >
                    <Trash2 class="mr-1 size-4" />
                    Delete
                </Button>
            </div>
        </div>

        <div
            v-if="isAdmin && payment.card_locked_until"
            class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-red-200 bg-red-50/70 px-4 py-3 text-sm text-red-700 dark:border-red-900/60 dark:bg-red-950/20 dark:text-red-300"
            role="alert"
        >
            <div class="flex items-start gap-2">
                <LockKeyhole class="mt-0.5 size-4 shrink-0" />
                <span>
                    Card payments are paused until {{ formatDateTime(payment.card_locked_until) }} after too many failed attempts.
                    Please contact the customer to help them pay.
                </span>
            </div>
            <Button variant="outline" size="sm" :disabled="releasing" @click="releaseLock">
                <LockOpen class="mr-1 size-3.5" />
                Release lock
            </Button>
        </div>

        <div class="grid grid-cols-1 items-start gap-6 lg:grid-cols-[minmax(0,1fr)_340px]">
            <!-- Main column -->
            <div class="min-w-0 space-y-6">
                <!-- Amount, progress, details -->
                <Card class="gap-0 overflow-hidden py-0">
                    <div class="h-1 bg-primary" aria-hidden="true" />

                    <div class="flex flex-wrap items-end justify-between gap-6 border-b border-dashed border-border px-4 py-4 sm:px-9 sm:py-7">
                        <div>
                            <p :class="labelClass">Amount</p>
                            <div class="mt-1.5 flex items-baseline gap-2.5">
                                <span class="text-[34px] font-semibold tracking-tight tabular-nums sm:text-6xl">
                                    {{ formatAmount(payment.amount, payment.currency) }}
                                </span>
                                <span class="text-xs font-semibold uppercase tracking-wider text-muted-foreground">
                                    {{ payment.currency.toUpperCase() }}
                                </span>
                            </div>
                        </div>
                        <div class="text-right">
                            <p :class="labelClass">Brand</p>
                            <p class="mt-1 text-base font-semibold sm:text-lg">{{ payment.brand_name }}</p>
                        </div>
                    </div>

                    <!-- Progress -->
                    <ol class="flex gap-0 border-b border-border bg-muted/30 px-4 py-4 sm:px-9 sm:py-5">
                        <li
                            v-for="(step, i) in timeline"
                            :key="i"
                            :class="['flex flex-col gap-2', i < timeline.length - 1 ? 'flex-1' : 'flex-none']"
                        >
                            <div class="flex items-center">
                                <span :class="['flex size-7 shrink-0 items-center justify-center rounded-full', dotClasses[step.tone]]">
                                    <component :is="step.icon" class="size-3.5" />
                                </span>
                                <span v-if="i < timeline.length - 1" class="mx-2 h-0.5 flex-1 rounded bg-border" aria-hidden="true" />
                            </div>
                            <div>
                                <p class="text-sm font-semibold leading-tight">{{ step.label }}</p>
                                <p class="mt-0.5 text-xs text-muted-foreground">{{ step.date }}</p>
                            </div>
                        </li>
                    </ol>

                    <!-- Details -->
                    <dl class="grid grid-cols-2 gap-x-4 gap-y-4 px-4 py-4 sm:gap-x-8 sm:gap-y-6 sm:px-9 sm:py-7 xl:grid-cols-3">
                        <div class="min-w-0">
                            <dt :class="labelClass">Client</dt>
                            <dd class="mt-1 break-words font-semibold">{{ payment.client_name }}</dd>
                        </div>
                        <div class="col-span-2 min-w-0 sm:col-span-1">
                            <dt :class="labelClass">Email</dt>
                            <dd class="mt-1 break-words">{{ payment.client_email }}</dd>
                        </div>
                        <div>
                            <dt :class="labelClass">Relationship manager</dt>
                            <dd class="mt-1">{{ payment.relationship_manager_name ?? '—' }}</dd>
                        </div>
                        <div>
                            <dt :class="labelClass">Country</dt>
                            <dd class="mt-1">{{ payment.country_name ?? '—' }}</dd>
                        </div>
                        <div>
                            <dt :class="labelClass">Service</dt>
                            <dd class="mt-1">{{ payment.service ?? '—' }}</dd>
                        </div>
                        <div>
                            <dt :class="labelClass">Package</dt>
                            <dd class="mt-1">{{ titleCase(payment.package) }}</dd>
                        </div>
                        <div>
                            <dt :class="labelClass">Reference</dt>
                            <dd class="mt-1 font-mono">{{ referenceLabel }}</dd>
                        </div>
                        <div v-if="payment.note" class="col-span-2 rounded-lg bg-muted/50 px-4 py-3 xl:col-span-3">
                            <dt :class="labelClass">Note</dt>
                            <dd class="mt-1 text-foreground/80">{{ payment.note }}</dd>
                        </div>
                    </dl>
                </Card>

                <!-- Phone and tablet: processed through sits right after the details -->
                <Card v-if="canViewStripeAccount || payment.provider_reference" class="gap-0 px-4 py-4 lg:hidden">
                    <div v-if="canViewStripeAccount" class="flex items-center gap-3">
                        <span class="flex size-10 shrink-0 items-center justify-center rounded-lg bg-muted">
                            <PaymentProviderBadge :provider="payment.provider" />
                        </span>
                        <div class="min-w-0">
                            <p :class="labelClass">Processed through</p>
                            <p class="truncate font-semibold">{{ providerName }} · {{ payment.account_name ?? '—' }}</p>
                            <span v-if="payment.is_test" class="mt-1 inline-block rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-semibold uppercase text-amber-800 dark:bg-amber-950 dark:text-amber-300">Test payment</span>
                        </div>
                    </div>
                    <div
                        v-if="payment.provider_reference"
                        :class="canViewStripeAccount ? 'mt-3 border-t border-border pt-3' : ''"
                    >
                        <p :class="labelClass">{{ providerReferenceLabel }}</p>
                        <p class="mt-1 break-all font-mono text-xs">{{ payment.provider_reference }}</p>
                    </div>
                </Card>
            </div>

            <!-- Side rail -->
            <aside class="min-w-0 space-y-6">
                <Card class="hidden gap-0 px-5 py-5 lg:block">
                    <div :class="[labelClass, 'flex items-center gap-1.5']">
                        <Link2 class="size-3.5" />
                        Payment link
                    </div>
                    <div class="mt-3 break-all rounded-lg bg-muted/50 px-3 py-2.5 font-mono text-xs select-all">{{ shareableLink }}</div>
                    <Button class="mt-3 w-full" @click="copyLink">
                        <Check v-if="copied" class="size-4" />
                        <Copy v-else class="size-4" />
                        {{ copied ? 'Copied!' : 'Copy link' }}
                    </Button>
                    <p class="mt-3 text-xs text-muted-foreground">Share with your client to collect payment.</p>
                </Card>

                <Card v-if="canViewStripeAccount || payment.provider_reference" class="hidden gap-0 px-5 py-5 lg:block">
                    <h2 class="text-lg font-semibold">Processed through</h2>
                    <div v-if="canViewStripeAccount" class="mt-4 flex items-center gap-3">
                        <span class="flex size-10 shrink-0 items-center justify-center rounded-lg bg-muted">
                            <PaymentProviderBadge :provider="payment.provider" />
                        </span>
                        <div class="min-w-0">
                            <p class="font-semibold">{{ providerName }}</p>
                            <p class="truncate text-sm text-muted-foreground">{{ payment.account_name ?? '—' }}</p>
                            <span v-if="payment.is_test" class="mt-1 inline-block rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-semibold uppercase text-amber-800 dark:bg-amber-950 dark:text-amber-300">Test payment</span>
                        </div>
                    </div>
                    <div
                        v-if="payment.provider_reference"
                        :class="canViewStripeAccount ? 'mt-4 border-t border-border pt-4' : 'mt-4'"
                    >
                        <p :class="labelClass">{{ providerReferenceLabel }}</p>
                        <p class="mt-1 break-all font-mono text-xs">{{ payment.provider_reference }}</p>
                    </div>
                </Card>

                <!-- Screenshot of the client's success page (captured in their browser, a convenience copy only) -->
                <Card v-if="payment.proof_url" class="p-5">
                    <h2 class="text-lg font-semibold">Proof screenshot</h2>
                    <button
                        type="button"
                        class="group mt-4 block w-full overflow-hidden rounded-md border border-border bg-muted/30 text-left focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                        aria-label="Open the proof screenshot"
                        @click="proofOpen = true"
                    >
                        <img
                            :src="withBase(payment.proof_url)"
                            alt="Screenshot of the client's payment success page"
                            class="h-36 w-full object-cover object-top transition-opacity group-hover:opacity-90"
                            loading="lazy"
                        />
                    </button>
                    <div class="mt-3 flex flex-wrap items-center justify-between gap-x-3 gap-y-1 text-sm">
                        <span v-if="payment.proof_uploaded_at" class="text-muted-foreground">
                            Captured {{ formatDateTime(payment.proof_uploaded_at) }}
                        </span>
                        <button type="button" class="font-medium text-foreground underline underline-offset-4 hover:no-underline" @click="proofOpen = true">
                            View full size
                        </button>
                    </div>
                </Card>
            </aside>
        </div>

        <!-- Shared attempt log (admins only; null for everyone else and for providers with no extractor) -->
        <PaymentAttemptLog v-if="attemptLog" :log="attemptLog" />

        <!-- Dodo and Paddle frame events (admins only; null for everyone else and for other providers) -->
        <Card v-if="frameEvents && frameEvents.length" class="gap-0 overflow-hidden py-0">
            <div class="flex items-center justify-between gap-3 border-b border-border px-5 py-4 sm:px-6">
                <h2 class="text-lg font-semibold">Frame events</h2>
                <span class="rounded-md bg-muted px-2 py-1 text-xs font-semibold text-muted-foreground">Admins only</span>
            </div>
            <ul class="divide-y divide-border">
                <li v-for="e in frameEvents" :key="e.id" class="px-5 py-3.5 text-sm sm:px-6">
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <span class="font-medium">{{ frameEventLabels[e.event] ?? e.event }}</span>
                        <span class="text-xs tabular-nums text-muted-foreground">{{ e.created_at ? formatDateTime(e.created_at) : '' }}</span>
                    </div>
                    <p v-if="e.code || e.message" class="mt-1 break-words text-xs text-muted-foreground">
                        <span v-if="e.code">[{{ e.code }}] </span>{{ e.message }}
                    </p>
                    <p v-if="e.client_info" class="mt-0.5 text-xs text-muted-foreground">{{ e.client_info }}</p>
                </li>
            </ul>
        </Card>

        <!-- Attempt history (admins only; the server sends null for everyone else) -->
        <Card v-if="attempts" class="gap-0 overflow-hidden py-0">
            <div class="flex items-center justify-between gap-3 border-b border-border px-5 py-4 sm:px-6">
                <h2 class="text-lg font-semibold">Payment attempts</h2>
                <span class="rounded-md bg-muted px-2 py-1 text-xs font-semibold text-muted-foreground">Admins only</span>
            </div>

            <div v-if="attempts.rows.length || attempts.provider === 'mpgs' || attempts.provider === 'kurv' || attempts.provider === 'nmi' || attempts.provider === 'worldpay'" class="overflow-x-auto">
                <template v-if="attempts.rows.length">
                <table class="hidden w-full text-sm sm:table">
                    <thead>
                        <tr class="bg-muted/30 text-left text-[11px] font-semibold uppercase tracking-wider text-muted-foreground">
                            <th class="px-4 py-3">#</th>
                            <th class="px-4 py-3">Started</th>
                            <th class="px-4 py-3">{{ attempts.provider === 'mpgs' ? 'Order ID' : attempts.provider === 'kurv' ? 'Request ID' : attempts.provider === 'worldpay' ? 'Reference' : 'Transaction ID' }}</th>
                            <th class="px-4 py-3">Status</th>
                            <th class="px-4 py-3">Reason</th>
                            <th v-if="attempts.provider === 'kurv' || attempts.provider === 'worldpay'" class="px-4 py-3">Source</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="row in attempts.rows"
                            :key="`${row.source ?? 'row'}-${row.sequence}`"
                            class="border-t border-border"
                        >
                            <td class="px-4 py-3.5 align-top tabular-nums">{{ row.sequence }}</td>
                            <td class="whitespace-nowrap px-4 py-3.5 align-top tabular-nums">{{ formatDateTime(row.started_at) }}</td>
                            <td class="px-4 py-3.5 align-top font-mono text-xs">{{ row.reference ?? '—' }}</td>
                            <td class="px-4 py-3.5 align-top">
                                <PaymentStatusBadge
                                    :status="attemptTone[row.status] ?? 'cancelled'"
                                    :label="row.status.replace('_', ' ')"
                                />
                                <div v-if="row.status_detail" class="mt-1 text-xs text-muted-foreground">{{ row.status_detail }}</div>
                            </td>
                            <td class="px-4 py-3.5 align-top sm:max-w-[34ch]">
                                {{ row.reason ?? '—' }}
                                <div v-if="row.client_info" class="mt-1 text-xs text-muted-foreground">{{ row.client_info }}</div>
                            </td>
                            <td v-if="attempts.provider === 'kurv' || attempts.provider === 'worldpay'" class="px-4 py-3.5 align-top capitalize">{{ row.source ?? '—' }}</td>
                        </tr>
                    </tbody>
                </table>

                <!-- Phone: one labelled card per attempt -->
                <ul class="divide-y divide-border sm:hidden">
                    <li v-for="row in attempts.rows" :key="`m-${row.source ?? 'row'}-${row.sequence}`" class="space-y-2 px-4 py-3.5">
                        <div class="flex items-center justify-between gap-3">
                            <span class="text-sm font-semibold">Attempt {{ row.sequence }}</span>
                            <PaymentStatusBadge
                                :status="attemptTone[row.status] ?? 'cancelled'"
                                :label="row.status.replace('_', ' ')"
                            />
                        </div>
                        <p class="text-xs tabular-nums text-muted-foreground">{{ formatDateTime(row.started_at) }}</p>
                        <dl class="grid grid-cols-[76px_minmax(0,1fr)] items-baseline gap-x-2 gap-y-1.5 text-[13px]">
                            <dt :class="labelClass">{{ attempts.provider === 'mpgs' ? 'Order ID' : attempts.provider === 'kurv' ? 'Request' : attempts.provider === 'worldpay' ? 'Reference' : 'Txn ID' }}</dt>
                            <dd class="break-all font-mono text-xs">{{ row.reference ?? '—' }}</dd>
                            <dt :class="labelClass">Reason</dt>
                            <dd class="break-words">
                                {{ row.reason ?? '—' }}
                                <span v-if="row.status_detail" class="mt-0.5 block text-xs text-muted-foreground">{{ row.status_detail }}</span>
                                <span v-if="row.client_info" class="mt-0.5 block text-xs text-muted-foreground">{{ row.client_info }}</span>
                            </dd>
                            <template v-if="attempts.provider === 'kurv' || attempts.provider === 'worldpay'">
                                <dt :class="labelClass">Source</dt>
                                <dd class="capitalize">{{ row.source ?? '—' }}</dd>
                            </template>
                        </dl>
                    </li>
                </ul>
                </template>
                <p v-else-if="attempts.provider === 'worldpay'" class="px-5 py-5 text-sm text-muted-foreground sm:px-6">No charges or lookups yet. The client has not paid and PayHub has not asked Worldpay about this payment.</p>
                <p v-else-if="attempts.provider === 'kurv'" class="px-5 py-5 text-sm text-muted-foreground sm:px-6">No lookups yet. PayHub has not asked Kurv about this payment.</p>
                <p v-else class="px-5 py-5 text-sm text-muted-foreground sm:px-6">No attempts yet. The client has not opened the payment link.</p>

                <dl v-if="attempts.provider === 'kurv'" class="grid grid-cols-1 gap-x-4 gap-y-4 border-t border-border px-5 py-5 text-sm sm:grid-cols-3 sm:px-6">
                    <div class="min-w-0">
                        <dt :class="labelClass">Kurv request ID</dt>
                        <dd class="mt-1 truncate font-mono text-xs">{{ attempts.summary.kurv_request_id ?? '—' }}</dd>
                    </div>
                    <div class="min-w-0">
                        <dt :class="labelClass">Kurv payment ID</dt>
                        <dd class="mt-1 truncate font-mono text-xs">{{ attempts.summary.kurv_payment_id ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt :class="labelClass">Link created</dt>
                        <dd class="mt-1 tabular-nums">{{ attempts.summary.charge_started_at ? formatDateTime(attempts.summary.charge_started_at) : '—' }}</dd>
                    </div>
                </dl>
            </div>

            <div
                v-if="attempts.provider === 'worldpay' && attempts.summary.has_duplicate"
                class="border-t border-border bg-destructive/10 px-5 py-3 text-sm font-medium text-destructive sm:px-6"
            >
                Two charges were found for this payment. Refund one in Worldpay.
            </div>
            <div
                v-if="attempts.provider === 'worldpay' && attempts.summary.has_unsettled_charge"
                class="border-t border-border bg-destructive/10 px-5 py-3 text-sm font-medium text-destructive sm:px-6"
            >
                This payment has a charge that Worldpay has not settled. New charges stay blocked until you resolve it in Worldpay.
            </div>

            <dl v-if="attempts.provider === 'worldpay'" class="grid grid-cols-1 gap-x-4 gap-y-4 border-t border-border px-5 py-5 text-sm sm:grid-cols-4 sm:px-6">
                <div class="min-w-0">
                    <dt :class="labelClass">Worldpay payment ID</dt>
                    <dd class="mt-1 truncate font-mono text-xs">{{ attempts.summary.worldpay_payment_id ?? '—' }}</dd>
                </div>
                <div>
                    <dt :class="labelClass">Pages created</dt>
                    <dd class="mt-1 tabular-nums">{{ attempts.summary.page_count }}</dd>
                </div>
                <div>
                    <dt :class="labelClass">Card attempts</dt>
                    <dd class="mt-1 tabular-nums">{{ attempts.summary.charge_attempt_count }}</dd>
                </div>
                <div>
                    <dt :class="labelClass">First page created</dt>
                    <dd class="mt-1 tabular-nums">{{ attempts.summary.charge_started_at ? formatDateTime(attempts.summary.charge_started_at) : '—' }}</dd>
                </div>
            </dl>

            <div v-else-if="attempts.provider === 'authorizenet'" class="space-y-3 px-5 py-5 sm:px-6">
                <dl class="grid grid-cols-2 gap-x-4 gap-y-4 text-sm sm:grid-cols-4">
                    <div>
                        <dt :class="labelClass">First attempt</dt>
                        <dd class="mt-1 tabular-nums">{{ attempts.summary.first_attempt_at ? formatDateTime(attempts.summary.first_attempt_at) : '—' }}</dd>
                    </div>
                    <div>
                        <dt :class="labelClass">Latest attempt</dt>
                        <dd class="mt-1 tabular-nums">{{ attempts.summary.last_attempt_at ? formatDateTime(attempts.summary.last_attempt_at) : '—' }}</dd>
                    </div>
                    <div class="min-w-0">
                        <dt :class="labelClass">Transaction ID</dt>
                        <dd class="mt-1 truncate font-mono text-xs">{{ attempts.summary.transaction_id ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt :class="labelClass">Status</dt>
                        <dd class="mt-1"><PaymentStatusBadge :status="attempts.summary.status" /></dd>
                    </div>
                </dl>
                <p class="text-xs text-muted-foreground">
                    No attempts were recorded for this payment. Only the first and latest attempt times were kept before attempts were stored.
                </p>
            </div>
        </Card>
    </div>

    <!-- Enlarged client screenshot -->
    <Dialog v-if="payment.proof_url" v-model:open="proofOpen">
        <DialogContent class="max-h-[92vh] w-[min(94vw,68rem)] max-w-none overflow-auto p-3 sm:max-w-none">
            <DialogTitle class="sr-only">Proof screenshot</DialogTitle>
            <DialogDescription class="sr-only">Screenshot of the client's payment success page.</DialogDescription>
            <img
                :src="withBase(payment.proof_url)"
                alt="Screenshot of the client's payment success page"
                class="h-auto w-full rounded-md"
            />
        </DialogContent>
    </Dialog>

    <ConfirmDeleteDialog
        v-model:open="deleteOpen"
        :title="`Delete payment ${payment.reference_code ?? ''}?`"
        description="This will remove the payment from the list. The payment link will no longer be accessible."
        :processing="deleteForm.processing"
        @confirm="executeDelete"
    />
</template>
