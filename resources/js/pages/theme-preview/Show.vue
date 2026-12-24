<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import OrderCode from '@/components/guest/OrderCode.vue'
import ReceiptCard from '@/components/guest/ReceiptCard.vue'
import ResultHeadline from '@/components/guest/ResultHeadline.vue'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import AuthLayout from '@/layouts/AuthLayout.vue'
import PaymentLayout from '@/layouts/PaymentLayout.vue'
import { guestMoney } from '@/lib/guestOrder'
import { preview } from '@/routes/theme'
import type { GuestBrand } from '@/types/guest'

// Fixed sample content inside the real theme layouts (spec 0023). It never uses the real pages: they talk to
// payment providers, and the thank you page uploads a screenshot when it opens. Nothing here can be sent.
const props = defineProps<{
    guestTheme: string
    themeLabel: string
    page: 'login' | 'pay' | 'thanks'
    brand: GuestBrand
    payment: {
        reference_code: string
        service: string
        package: string
        amount: number
        currency: string
        client_name: string
        client_email: string
        paid_at: string
    }
}>()

const pages = [
    { value: 'login', label: 'Login' },
    { value: 'pay', label: 'Pay' },
    { value: 'thanks', label: 'Thank you' },
]

const receiptRows = [
    { label: 'Provider', value: 'Stripe' },
    { label: 'Full Name', value: props.payment.client_name },
    { label: 'Email Address', value: props.payment.client_email, email: true },
    {
        label: 'Date',
        value: new Date(props.payment.paid_at).toLocaleString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }),
    },
    { label: 'Service', value: props.payment.service },
    { label: 'Package', value: props.payment.package },
]
</script>

<template>
    <Head :title="`${themeLabel} preview`" />

    <!-- Not part of the theme -->
    <nav class="flex flex-wrap items-center gap-x-5 gap-y-1 bg-slate-900 px-5 py-2.5 font-[system-ui] text-sm text-slate-300" aria-label="Preview pages">
        <span class="font-semibold text-white">{{ themeLabel }} preview</span>
        <a
            v-for="item in pages"
            :key="item.value"
            :href="preview.url({ theme: guestTheme, page: item.value })"
            class="py-1 underline-offset-4 hover:text-white hover:underline"
            :class="{ 'text-white underline': item.value === page }"
            :aria-current="item.value === page ? 'page' : undefined"
            >{{ item.label }}</a
        >
    </nav>

    <AuthLayout v-if="page === 'login'" title="Log in to your account" description="Enter your username and password below to log in">
        <div class="grid gap-6">
            <div class="grid gap-2">
                <Label for="sample-username">Username</Label>
                <Input id="sample-username" placeholder="username" disabled />
            </div>
            <div class="grid gap-2">
                <Label for="sample-password">Password</Label>
                <Input id="sample-password" type="password" placeholder="Password" disabled />
            </div>
            <Label for="sample-remember" class="flex items-center space-x-3">
                <Checkbox id="sample-remember" disabled />
                <span>Remember me</span>
            </Label>
            <Button type="button" class="w-full disabled:opacity-100" disabled>Log in</Button>
        </div>
    </AuthLayout>

    <PaymentLayout v-else-if="page === 'pay'" :brand="brand" provider="stripe" :payment="{ ...payment, status: 'pending' }">
        <div class="space-y-6">
            <div>
                <h1 class="text-2xl font-bold tracking-tight text-slate-900">Complete your payment</h1>
                <p class="mt-1.5 text-sm leading-relaxed text-slate-500">Enter your card details below to pay securely.</p>
            </div>
            <div class="grid grid-cols-2 gap-4">
                <div class="col-span-2 grid gap-2">
                    <Label for="sample-card">Card number</Label>
                    <Input id="sample-card" placeholder="1234 1234 1234 1234" disabled />
                </div>
                <div class="grid gap-2">
                    <Label for="sample-expiry">Expiry date</Label>
                    <Input id="sample-expiry" placeholder="MM / YY" disabled />
                </div>
                <div class="grid gap-2">
                    <Label for="sample-code">Security code</Label>
                    <Input id="sample-code" placeholder="CVC" disabled />
                </div>
            </div>
            <Button
                type="button"
                size="lg"
                class="w-full bg-[var(--btn-color)] font-semibold text-[color:var(--guest-button-text,#fff)] disabled:opacity-100"
                :style="{ '--btn-color': `var(--guest-button, ${brand.secondary_color || brand.primary_color})` }"
                disabled
            >
                Pay {{ guestMoney(payment.amount, payment.currency) }}
            </Button>
            <div class="flex items-start gap-2 border-t border-slate-100 pt-5">
                <Checkbox id="sample-consent" class="mt-px size-3.5 shrink-0" disabled />
                <Label for="sample-consent" class="text-[11px] leading-relaxed font-normal text-slate-500">
                    I have read, understood, and agree to the Terms &amp; Conditions, Refund Policy, and Privacy Policy.
                </Label>
            </div>
        </div>
    </PaymentLayout>

    <PaymentLayout v-else tight :brand="brand" provider="stripe" :payment="{ ...payment, status: 'completed' }">
        <template #headline>
            <ResultHeadline mark="paid" title="Payment Confirmed" confetti />
        </template>
        <div class="text-center">
            <OrderCode :code="payment.reference_code" />
            <ReceiptCard :rows="receiptRows" />
        </div>
    </PaymentLayout>
</template>
