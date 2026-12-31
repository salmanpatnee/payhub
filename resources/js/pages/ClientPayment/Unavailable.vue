<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { computed } from 'vue'
import OrderCode from '@/components/guest/OrderCode.vue'
import ReceiptCard from '@/components/guest/ReceiptCard.vue'
import ResultHeadline from '@/components/guest/ResultHeadline.vue'
import PaymentLayout from '@/layouts/PaymentLayout.vue'

const props = defineProps<{
    status: 'completed' | 'failed' | 'cancelled'
    payment?: {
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
    provider?: 'stripe' | 'revolut' | 'square' | 'viva' | 'clover' | 'mpgs' | 'authorizenet' | 'whop' | 'kurv' | 'nmi' | 'worldpay' | 'dodo' | 'paddle' | 'ziina'
}>()

const content = computed(() => {
    const map: Record<string, { title: string; description: string; pageTitle: string }> = {
        completed: {
            title:       'Already paid',
            description: `This payment to ${props.brand.name} has already been completed. No further action is needed.`,
            pageTitle:   `Already paid — ${props.brand.name}`,
        },
        failed: {
            title:       'Payment link unavailable',
            description: 'Payment was unsuccessful. Please contact us to arrange a new payment.',
            pageTitle:   `Payment unavailable — ${props.brand.name}`,
        },
        cancelled: {
            title:       'Link no longer active',
            description: 'This payment link has been cancelled. Please contact us if you need assistance.',
            pageTitle:   `Link no longer active — ${props.brand.name}`,
        },
    }

    return map[props.status] ?? map['cancelled']
})

const receiptRows = computed(() => [
    { label: 'Service', value: props.payment?.service },
    { label: 'Package', value: props.payment?.package },
])

const layoutPayment = computed(() =>
    props.payment
        ? { ...props.payment, status: props.status === 'cancelled' ? undefined : props.status }
        : undefined,
)
</script>

<template>
    <PaymentLayout :brand="props.brand" :provider="props.provider" :payment="layoutPayment">
        <Head :title="content.pageTitle" />

        <template #headline>
            <ResultHeadline
                :mark="status === 'completed' ? 'paid' : status === 'failed' ? 'failed' : 'inactive'"
                :title="content.title"
                :description="content.description"
            />
        </template>

        <div class="unavailable-root">
            <!-- What the client quotes when contacting the brand -->
            <OrderCode
                v-if="payment?.reference_code"
                :code="payment.reference_code"
                hint="Quote this code if you contact us"
            />

            <!-- Receipt details (paid only) -->
            <ReceiptCard v-if="status === 'completed' && payment" :rows="receiptRows" />

            <p class="help-text">
                Need help? Contact <span class="font-medium text-slate-600">{{ brand.name }}</span> directly.
            </p>
        </div>
    </PaymentLayout>
</template>

<style scoped>
.unavailable-root {
    display: flex;
    flex-direction: column;
    align-items: center;
    text-align: center;
    padding: 0 0 0.5rem;
}

.help-text {
    font-size: 0.75rem;
    color: #94a3b8;
    animation: riseIn 0.48s ease-out 0.6s both;
}

@keyframes riseIn {
    from { opacity: 0; transform: translateY(13px); }
    to   { opacity: 1; transform: translateY(0); }
}
</style>
