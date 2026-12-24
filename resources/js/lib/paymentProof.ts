import { domToBlob } from 'modern-screenshot'
import { onBeforeUnmount, ref } from 'vue'

// Screenshot of the success page, taken in the client's browser and uploaded to PayHub.
// A convenience copy only: it never decides payment status (that stays with the webhooks).

type UploadResult = 'stored' | 'not_completed' | 'error'

/** Marks page parts (the proof panel itself) that must not appear in the screenshot. */
export const PROOF_IGNORE_ATTR = 'data-proof-ignore'

const ANIMATIONS_SETTLE_MS = 2200
const WAIT_RETRY_MS = 3000
const WAIT_RETRY_MAX = 20
const ERROR_RETRY_MAX = 2

function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/)

    return match ? decodeURIComponent(match[1]) : ''
}

const sleep = (ms: number) => new Promise<void>((resolve) => setTimeout(resolve, ms))

/** The whole page (brand area and receipt), found from any node inside the layout. */
export function pageRootFrom(inner: Element | null): HTMLElement | null {
    return (
        inner?.closest<HTMLElement>('[data-guest-root]') ??
        inner?.closest('main')?.parentElement ??
        (inner as HTMLElement | null)
    )
}

// The capture is redrawn from a copy of the page, and that copy restarts every CSS animation at
// zero. Anything that fades or draws in (opacity 0 until its delay, dashed ticks) then comes out
// invisible, giving a blank picture. So animations are switched off, with the end look forced,
// while the picture is taken.
// The loader sits inside the page root too, so it is skipped: freezing its animations is what made it flicker.
const KEEP = `:not([${PROOF_IGNORE_ATTR}]):not([${PROOF_IGNORE_ATTR}] *)`
const CAPTURE_CSS = `
.proof-capturing ${KEEP}, .proof-capturing ${KEEP}::before, .proof-capturing ${KEEP}::after {
    animation: none !important;
    transition: none !important;
}
.proof-capturing .ring, .proof-capturing .tick { stroke-dashoffset: 0 !important; }
/* The redrawn copy sets text a little wider than the live page, so short texts that fit on the page
   wrapped or broke mid word on a phone ("Full / Name", "202 / 6"). Keep them on one line. */
.proof-capturing .trust-row span,
.proof-capturing .receipt-row dt,
.proof-capturing .receipt-row dd:not(.receipt-email),
.proof-capturing .ref-hero-label { white-space: nowrap !important; }
.proof-capturing .receipt-row dd { max-width: none !important; }
/* The email is the one long value. In the picture it always sits on its own line under its label,
   unbroken, so the live page and the copy agree on the height (no clipped last row). */
.proof-capturing .receipt-row { flex-wrap: wrap !important; }
.proof-capturing .receipt-row dd.receipt-email {
    flex: 1 1 100% !important;
    white-space: nowrap !important;
    word-break: normal !important;
    overflow-wrap: normal !important;
}
`

const nextFrame = () => new Promise<void>((resolve) => requestAnimationFrame(() => resolve()))

/** The capture paints this over the root's own background, so white text on a dark theme needs the real color. */
function pageBackground(root: HTMLElement): string {
    const color = getComputedStyle(root).backgroundColor

    return color === '' || color === 'transparent' || color === 'rgba(0, 0, 0, 0)' ? '#ffffff' : color
}

async function capture(root: HTMLElement): Promise<Blob> {
    const style = document.createElement('style')
    style.textContent = CAPTURE_CSS
    document.head.appendChild(style)
    root.classList.add('proof-capturing')
    await nextFrame()
    await nextFrame()

    try {
        // On a phone the page is one tall column that is stretched to the screen height, which left a
        // blank band under the receipt. Cut the picture just below the receipt card instead, or below the
        // part a theme marks as the last one to show (a total under the receipt).
        const card = root.querySelector('[data-proof-end]') ?? root.querySelector('.receipt-card')
        const stacked = window.matchMedia('(max-width: 1023px)').matches
        const height =
            stacked && card
                ? Math.min(
                      root.scrollHeight,
                      Math.ceil(card.getBoundingClientRect().bottom - root.getBoundingClientRect().top) + 40,
                  )
                : root.scrollHeight

        const base = {
            type: 'image/png',
            scale: Math.min(window.devicePixelRatio || 1, 2),
            backgroundColor: pageBackground(root),
            width: root.scrollWidth,
            height,
        } as const

        const skipIgnored = (node: Node) => !(node instanceof Element && node.hasAttribute(PROOF_IGNORE_ATTR))

        try {
            return await domToBlob(root, { ...base, filter: skipIgnored })
        } catch {
            // A logo from another site can block the capture: try again without pictures.
            return await domToBlob(root, {
                ...base,
                filter: (node) => skipIgnored(node) && !(node instanceof HTMLImageElement),
            })
        }
    } finally {
        root.classList.remove('proof-capturing')
        style.remove()
    }
}

async function upload(uuid: string, blob: Blob): Promise<UploadResult> {
    const body = new FormData()
    body.append('proof', blob, 'proof.png')

    try {
        const response = await fetch(`/pay/${uuid}/proof`, {
            method: 'POST',
            body,
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrfToken() },
        })

        if (response.ok) {
            return 'stored'
        }

        // 409: the webhook has not marked the payment completed yet.
        return response.status === 409 ? 'not_completed' : 'error'
    } catch {
        return 'error'
    }
}

export type ProofState = 'idle' | 'working' | 'waiting' | 'sent' | 'error'

export function usePaymentProof(uuid: string, getRoot: () => HTMLElement | null) {
    const state = ref<ProofState>('idle')
    // True once the automatic capture has finished, whatever the outcome (drives the loader).
    const autoDone = ref(false)
    let alive = true
    let busy = false

    onBeforeUnmount(() => {
        alive = false
    })

    /** Uploads with patience: retries while the payment is still being confirmed. */
    async function send(image: Blob): Promise<boolean> {
        let errors = 0

        for (let waited = 0; alive; ) {
            const result = await upload(uuid, image)

            if (result === 'stored') {
                return true
            }

            if (result === 'not_completed') {
                if (++waited > WAIT_RETRY_MAX) {
                    return false
                }

                state.value = 'waiting'
            } else if (++errors > ERROR_RETRY_MAX) {
                return false
            }

            await sleep(WAIT_RETRY_MS)
        }

        return false
    }

    /** `quiet` runs (the automatic one) never show an error to the client. */
    async function run(quiet: boolean): Promise<void> {
        const root = getRoot()

        if (busy || !root) {
            return
        }

        busy = true
        state.value = 'working'

        try {
            const image = await capture(root)
            state.value = (await send(image)) ? 'sent' : quiet ? 'idle' : 'error'
        } catch {
            state.value = quiet ? 'idle' : 'error'
        } finally {
            busy = false
        }
    }

    async function auto(): Promise<void> {
        await sleep(ANIMATIONS_SETTLE_MS)

        try {
            if (alive) {
                await run(true)
            }
        } finally {
            autoDone.value = true
        }
    }

    return { state, autoDone, auto, send: () => run(false) }
}
