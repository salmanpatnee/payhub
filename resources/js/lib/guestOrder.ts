import { computed } from 'vue'
import { formatMoney } from '@/lib/utils'
import type { GuestPayment } from '@/types/guest'

/** The one money formatter of the guest pages. `spaced` keeps the classic theme's gap after the symbol. */
export function guestMoney(cents: number, currency: string, options?: { spaced?: boolean }): string {
    const text = formatMoney(cents, currency)

    return options?.spaced ? text.replace(/^(\D*[^\d\s])(?=\d)/, '$1 ') : text
}

/** What a theme shows about the order. Empty fields are left out together with their label. */
export function useGuestOrder(props: { payment?: GuestPayment }, options?: { spaced?: boolean }) {
    return computed(() => {
        const payment = props.payment

        if (!payment) {
            return null
        }

        const code = payment.reference_code ?? payment.uuid?.slice(0, 8).toUpperCase() ?? null
        const amount =
            payment.amount && payment.currency ? guestMoney(payment.amount, payment.currency, options) : null

        return {
            code,
            amount,
            service: payment.service || null,
            package: payment.package || null,
            status: payment.status ?? null,
            paid: payment.status === 'completed',
            totalLabel: payment.status === 'completed' ? 'Total paid' : payment.status ? 'Total due' : 'Total',
            rows: [
                { label: 'Order code', value: code },
                { label: 'Service', value: payment.service },
                { label: 'Package', value: payment.package },
            ].filter((row): row is { label: string; value: string } => !!row.value),
        }
    })
}
