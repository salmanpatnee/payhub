// The only file that knows the Dodo inline checkout SDK and its event names (spec 0018, AC-5, AC-13).
// If staging shows a different name or shape, fix it here and nowhere else.
//
// Nothing here ever decides a payment status. Events are hints for the page; the signed webhook is the only
// thing that completes a payment. No card value, token or Dodo text is stored by PayHub.

import type { DodoPayments } from 'dodopayments-checkout'

export type DodoMode = 'test' | 'live'

export type DodoBreakdown = {
    subTotal: number | null
    discount: number | null
    tax: number | null
    total: number | null
    currency: string | null
}

export type DodoEmbedEvent =
    | { kind: 'ready' }
    | { kind: 'breakdown'; breakdown: DodoBreakdown }
    | { kind: 'pay_clicked' }
    | { kind: 'error'; code: string | null; message: string | null }
    | { kind: 'expired' }

type RawEvent = { event_type?: unknown; data?: { message?: unknown } | null }

type Sdk = typeof DodoPayments

let sdk: Sdk | null = null
let initializedMode: DodoMode | null = null
let handler: ((event: DodoEmbedEvent) => void) | null = null
let opened = false

function num(value: unknown): number | null {
    return typeof value === 'number' && Number.isFinite(value) ? value : null
}

function text(value: unknown): string | null {
    return typeof value === 'string' && value !== '' ? value : null
}

// Turns Dodo's raw event into the small set the page cares about. Unknown events are dropped.
function translate(raw: RawEvent): DodoEmbedEvent | null {
    const message = raw.data?.message

    switch (raw.event_type) {
        case 'checkout.form_ready':
            return { kind: 'ready' }
        case 'checkout.breakdown': {
            const m = (message ?? {}) as Record<string, unknown>

            // finalTotal is what the customer is charged; fall back to total. Display only.
            return {
                kind: 'breakdown',
                breakdown: {
                    subTotal: num(m.subTotal),
                    discount: num(m.discount),
                    tax: num(m.tax),
                    total: num(m.finalTotal) ?? num(m.total),
                    currency: text(m.finalTotalCurrency) ?? text(m.currency),
                },
            }
        }
        case 'checkout.pay_button_clicked':
            return { kind: 'pay_clicked' }
        case 'checkout.link_expired':
            return { kind: 'expired' }
        case 'checkout.error': {
            const m = message && typeof message === 'object' ? (message as Record<string, unknown>) : {}

            return {
                kind: 'error',
                code: text(m.code) ?? text(m.error_code),
                message: text(message) ?? text(m.message) ?? text(m.error_message),
            }
        }
        default:
            return null
    }
}

/**
 * Loads the SDK (dynamic import, so redirect pages never download it) and opens the frame in the element
 * with the given id. Initialize runs once per page; Checkout.open runs once per call and the previous
 * frame is closed first. Throws when the SDK cannot load or open: the caller shows the fallback.
 */
export async function mountDodoEmbed(options: {
    mode: DodoMode
    checkoutUrl: string
    elementId: string
    onEvent: (event: DodoEmbedEvent) => void
}): Promise<void> {
    // Only an https address is opened; anything else is a failure.
    if (!options.checkoutUrl.startsWith('https://')) {
        throw new Error('checkout url is not https')
    }

    if (sdk === null) {
        try {
            sdk = (await import('dodopayments-checkout')).DodoPayments
        } catch {
            throw new Error('sdk_not_loaded')
        }
    }

    handler = options.onEvent

    try {
        openFrame(sdk, options)
    } catch {
        throw new Error('mount_failed')
    }
}

function openFrame(
    sdk: Sdk,
    options: { mode: DodoMode; checkoutUrl: string; elementId: string },
): void {
    if (initializedMode === null) {
        sdk.Initialize({
            mode: options.mode,
            displayType: 'inline',
            onEvent: (raw: RawEvent) => {
                const event = translate(raw)

                if (event !== null) {
                    handler?.(event)
                }
            },
        } as Parameters<Sdk['Initialize']>[0])
        initializedMode = options.mode
    }

    if (opened) {
        sdk.Checkout.close()
        opened = false
    }

    sdk.Checkout.open({ checkoutUrl: options.checkoutUrl, elementId: options.elementId })
    opened = true
}

/** Removes the frame. Safe to call when nothing is open. */
export function unmountDodoEmbed(): void {
    handler = null

    if (sdk !== null && opened) {
        try {
            sdk.Checkout.close()
        } catch {
            // Already gone.
        }
    }

    opened = false
}
