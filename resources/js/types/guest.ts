export type GuestBrand = {
    name: string
    slug: string
    logo_url: string | null
    primary_color: string
    secondary_color: string | null
}

export type GuestPayment = {
    uuid?: string
    reference_code?: string | null
    amount?: number
    currency?: string
    service?: string | null
    package?: string | null
    status?: 'pending' | 'completed' | 'failed'
}

export type GuestProvider =
    | 'stripe'
    | 'revolut'
    | 'square'
    | 'viva'
    | 'clover'
    | 'mpgs'
    | 'authorizenet'
    | 'whop'
    | 'kurv'
    | 'nmi'
    | 'worldpay'
    | 'dodo'
    | 'paddle'
    | 'ziina'

/** What PaymentLayout hands to the active theme's PayTheme.vue. */
export type PayThemeProps = {
    brand: GuestBrand
    payment?: GuestPayment
    /** Payment processor shown in the trust note. Defaults to Stripe. */
    provider?: GuestProvider
    /** Wider content column for pages that embed a third party form. */
    wide?: boolean
    /** Less space above the content (result pages). */
    tight?: boolean
}

/** What AuthLayout hands to the active theme's AuthTheme.vue. */
export type AuthThemeProps = {
    title?: string
    description?: string
}

/** What Error.vue hands to the active theme's ErrorTheme.vue. */
export type ErrorThemeProps = {
    status: number
    title: string
    description: string
}
