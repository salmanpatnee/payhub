import { withBase } from '@/lib/basePath'

/**
 * Link to give a client. New payments have a short code (/p/{code}); payments made before
 * short codes existed only have the uuid link (/pay/{uuid}). The reference is display only.
 */
export type PayLinkSource = { uuid: string; short_code?: string | null; reference_slug?: string | null }

export function payLink(payment: PayLinkSource): string {
    const slug = payment.reference_slug ? `/${payment.reference_slug}` : ''
    const path = payment.short_code ? `/p/${payment.short_code}${slug}` : `/pay/${payment.uuid}${slug}`

    return `${window.location.origin}${withBase(path)}`
}
