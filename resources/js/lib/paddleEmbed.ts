// The only file that knows the Paddle.js package and its event names (spec 0019, AC-5, AC-15).
// If staging shows a different name or shape, fix it here and nowhere else.
//
// Nothing here ever decides a payment status. Events are hints for the page; the signed webhook is the only
// thing that completes a payment. No card value, token or Paddle text is stored by PayHub.
//
// Note: @paddle/paddle-js is pinned, but it loads Paddle's script from cdn.paddle.com at run time, so the pin
// covers the loader only.

import type { CheckoutEventsData, Paddle, PaddleEventData, initializePaddle as InitializePaddle } from '@paddle/paddle-js'

export type PaddleEnvironment = 'sandbox' | 'live'

export type PaddleEmbedEvent =
    | { kind: 'loaded' }
    | { kind: 'completed' }
    | { kind: 'error'; code: string | null; detail: string | null }
    | { kind: 'payment_failed'; code: string | null; detail: string | null }

let paddle: Paddle | null = null
let initializedKey: string | null = null
let handler: ((event: PaddleEmbedEvent) => void) | null = null
let opened = false

function text(value: unknown): string | null {
    return typeof value === 'string' && value !== '' ? value : null
}

// Turns Paddle's raw event into the small set the page cares about. Unknown events are dropped.
function translate(raw: PaddleEventData): PaddleEmbedEvent | null {
    const record = raw as { name?: unknown; code?: unknown; detail?: unknown; error?: { code?: unknown; detail?: unknown } }

    switch (record.name) {
        case 'checkout.loaded':
            return { kind: 'loaded' }
        case 'checkout.completed':
            return { kind: 'completed' }
        case 'checkout.error':
            return { kind: 'error', code: text(record.code) ?? text(record.error?.code), detail: text(record.detail) ?? text(record.error?.detail) }
        case 'checkout.payment.failed':
        case 'checkout.failed':
            return { kind: 'payment_failed', code: text(record.code) ?? text(record.error?.code), detail: text(record.detail) ?? text(record.error?.detail) }
        default:
            return null
    }
}

/**
 * Loads Paddle.js (dynamic import, so other providers' pages never download it) and opens the inline frame in the
 * element with the given id. Initialize runs once per page; Checkout.open runs once per call and the previous frame
 * is closed first. Throws 'sdk_load_failed', 'init_failed' or 'mount_failed': the caller shows the fallback.
 */
export async function mountPaddleEmbed(options: {
    environment: PaddleEnvironment
    clientToken: string
    transactionId: string
    /** Class name (no dot) of the container element. Paddle.js does not take an id here. */
    frameClass: string
    email: string
    country: string | null
    onEvent: (event: PaddleEmbedEvent) => void
}): Promise<void> {
    handler = options.onEvent

    if (paddle === null || initializedKey !== `${options.environment}:${options.clientToken}`) {
        let initializePaddle: typeof InitializePaddle

        try {
            initializePaddle = (await import('@paddle/paddle-js')).initializePaddle
        } catch {
            throw new Error('sdk_load_failed')
        }

        try {
            const instance = await initializePaddle({
                token: options.clientToken,
                environment: options.environment === 'live' ? 'production' : 'sandbox',
                eventCallback: (raw: PaddleEventData) => {
                    const event = translate(raw)

                    if (event !== null) {
                        handler?.(event)
                    }
                },
            })

            if (!instance) {
                throw new Error('no instance')
            }

            paddle = instance
            initializedKey = `${options.environment}:${options.clientToken}`
        } catch {
            throw new Error('init_failed')
        }
    }

    try {
        if (opened) {
            paddle.Checkout.close()
            opened = false
        }

        // The total cannot change (no discounts, no tax id) and the prefilled email cannot be changed.
        // No successUrl: Paddle never redirects past the waiting state. Paddle asks for anything else it needs.
        paddle.Checkout.open({
            transactionId: options.transactionId,
            settings: {
                displayMode: 'inline',
                frameTarget: options.frameClass,
                frameInitialHeight: 450,
                frameStyle: 'width: 100%; min-width: 312px; background-color: transparent; border: none;',
                allowLogout: false,
                showAddDiscounts: false,
                showAddTaxId: false,
            },
            // Email only. Paddle refuses a country with no postal code for some countries (the US needs a ZIP), and then
            // warns and may not show the form. The frame asks the client for country and postal code itself.
            customer: { email: options.email },
        } as Parameters<Paddle['Checkout']['open']>[0])
        opened = true
    } catch {
        throw new Error('mount_failed')
    }
}

/** Removes the frame. Safe to call when nothing is open. */
export function unmountPaddleEmbed(): void {
    handler = null

    if (paddle !== null && opened) {
        try {
            paddle.Checkout.close()
        } catch {
            // Closing a frame that is already gone is not an error.
        }
    }

    opened = false
}

export type { CheckoutEventsData }
