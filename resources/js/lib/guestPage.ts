/**
 * Pages people see without signing in (spec 0023). They never show the app name or icon, and they use the
 * site's theme. Keep the list the same as App\Support\GuestPage.
 */
export function isGuestPage(component: string): boolean {
    return (
        component === 'Error' ||
        component.startsWith('auth/') ||
        component.startsWith('ClientPayment/') ||
        component.startsWith('theme-preview/')
    )
}

/**
 * Logging in, logging out or a session running out swaps the page without a full load, so the font, tab icon
 * and title of the old page would stay. True when the move goes between a login page and a staff page.
 */
export function needsFullLoad(from: string, to: string): boolean {
    const fromAuth = from.startsWith('auth/')
    const toAuth = to.startsWith('auth/')

    return fromAuth !== toAuth && !isGuestPage(fromAuth ? to : from)
}

export function pageTitle(title: string, component: string, appName: string): string {
    if (isGuestPage(component)) {
        return title
    }

    return title ? `${title} - ${appName}` : appName
}
