// Works out every shade and readable text color the guest themes need from a brand's two colors (spec 0023).
// Returns plain hex values, not CSS color-mix(), so older phones and the proof screenshot get plain colors.

type Rgb = [number, number, number]

const WHITE = '#ffffff'
const BLACK = '#000000'
/** Normal text on light surfaces. */
export const GUEST_INK = '#17202e'
/** The least contrast allowed between text and its background. */
const MIN_CONTRAST = 4.5
/** Below this a button is hard to tell apart from the white card, so it gets a darker edge. */
const MIN_BUTTON_CONTRAST = 1.5
/** The darkest of the near white surfaces brand colored text sits on. */
const PAPER = '#f7f8fa'

function toRgb(hex: string): Rgb {
    const value = hex.slice(1)

    return [0, 2, 4].map((start) => parseInt(value.slice(start, start + 2), 16)) as Rgb
}

/** Accepts #rgb and #rrggbb; anything else gives the fallback. */
function cleanHex(color: string | null | undefined, fallback: string): string {
    const value = (color ?? '').trim().toLowerCase()

    if (/^#[0-9a-f]{6}$/.test(value)) {
        return value
    }

    return /^#[0-9a-f]{3}$/.test(value) ? `#${[...value.slice(1)].map((c) => c + c).join('')}` : fallback
}

/** `share` percent of `color`, the rest `base`. */
export function mix(color: string, base: string, share: number): string {
    const [a, b] = [toRgb(color), toRgb(base)]

    return `#${a
        .map((channel, i) =>
            Math.round((channel * share + b[i] * (100 - share)) / 100)
                .toString(16)
                .padStart(2, '0'),
        )
        .join('')}`
}

function luminance(color: string): number {
    const [r, g, b] = toRgb(color).map((channel) => {
        const value = channel / 255

        return value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4
    })

    return 0.2126 * r + 0.7152 * g + 0.0722 * b
}

export function contrast(a: string, b: string): number {
    const [light, dark] = [luminance(a), luminance(b)].sort((x, y) => y - x)

    return (light + 0.05) / (dark + 0.05)
}

/** The first wanted color that is readable on `background`, else white, dark ink or black (one always is). */
export function readableOn(background: string, ...wanted: string[]): string {
    return [...wanted, WHITE, GUEST_INK, BLACK].find((color) => contrast(color, background) >= MIN_CONTRAST) ?? BLACK
}

export function brandPalette(brand: { primary_color: string; secondary_color?: string | null }) {
    const primary = cleanHex(brand.primary_color, '#0f172a')
    const button = cleanHex(brand.secondary_color, primary)
    const onPrimary = readableOn(primary)
    const onButton = readableOn(button)

    return {
        primary,
        onPrimary,
        /** Quieter text on the brand color. */
        onPrimarySoft: readableOn(primary, mix(onPrimary, primary, 86), onPrimary),
        /** Brand colored text on white; dark ink when the brand color is too pale to read. */
        primaryInk: contrast(primary, PAPER) >= MIN_CONTRAST ? primary : GUEST_INK,
        button,
        onButton,
        /** The variables the page's own buttons and default components read. */
        vars: {
            '--guest-button': button,
            '--guest-button-text': onButton,
            '--primary': button,
            '--primary-foreground': onButton,
            '--ring': contrast(button, WHITE) >= 3 ? button : GUEST_INK,
            ...(contrast(button, WHITE) < MIN_BUTTON_CONTRAST ? { '--guest-button-edge': mix(GUEST_INK, button, 55) } : {}),
        } as Record<string, string>,
    }
}
