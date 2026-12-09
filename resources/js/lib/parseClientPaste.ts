/**
 * Reads client details out of pasted text (for example a WhatsApp message).
 * Rule based, runs in the browser, nothing is sent anywhere.
 *
 * Understands labels ("Name: Leo", "Email: ...", "Country: ..."), but also plain
 * lines: the email is found anywhere, the name is the line above the email (or the
 * first name-like line) and the country is a line that matches a country name.
 */

export type ParsedClient = { name?: string; email?: string; country?: string };
export type CountryOption = { id: string; name: string };

const EMAIL = /[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)*\.[A-Za-z]{2,}/;
const NAME_LABEL = /^(?:full\s*name|client(?:\s*name)?|customer(?:\s*name)?|name)\s*[:=\-–]\s*(.*)$/i;
const COUNTRY_LABEL = /^country\s*[:=\-–]\s*(.*)$/i;
// Any "word: value" line that is not a name, such as "Phone: +44..." or "Address: ...".
const ANY_LABEL = /^[\p{L} ]{1,20}\s*[:=]/u;
const EMAIL_WORD = /\b(?:e-?mail|emal|mail)\b\s*(?:id|address)?\s*[:=\-–]?/i;
const NAME_LIKE = /^[\p{L}][\p{L}'’.\- ]*$/u;
const NOT_NAMES = new Set([
    'hi', 'hello', 'hey', 'dear', 'thanks', 'thank you', 'please', 'ok', 'okay', 'yes', 'no',
    'salam', 'assalamualaikum', 'name', 'email', 'phone', 'mobile', 'country', 'address', 'details',
]);

// Short forms people type for a country, mapped to the ISO code the form uses.
const COUNTRY_ALIASES: Record<string, string> = {
    'usa': 'US', 'us': 'US', 'u s a': 'US', 'u s': 'US', 'america': 'US', 'united states of america': 'US',
    'uk': 'GB', 'u k': 'GB', 'england': 'GB', 'scotland': 'GB', 'wales': 'GB', 'britain': 'GB', 'great britain': 'GB',
    'uae': 'AE', 'u a e': 'AE', 'emirates': 'AE',
};

const normalize = (text: string): string =>
    text.toLowerCase().replace(/[.,]/g, ' ').replace(/\s+/g, ' ').trim();

function buildCountryLookup(countries: CountryOption[]): Map<string, string> {
    const lookup = new Map<string, string>();
    const known = new Set(countries.map(c => c.id));

    for (const country of countries) {
        lookup.set(normalize(country.name), country.id);
    }

    for (const [alias, id] of Object.entries(COUNTRY_ALIASES)) {
        if (known.has(id)) {
            lookup.set(alias, id);
        }
    }

    return lookup;
}

/** Drops WhatsApp bold/italic marks and list bullets from one line. */
function cleanLine(line: string): string {
    return line
        .replace(/[*~]/g, '')
        .replace(/^\s*(?:[-•>]\s+|\d+[.)]\s+)/, '')
        .replace(/\s+/g, ' ')
        .trim();
}

function looksLikeName(text: string): boolean {
    const value = text.trim();

    if (value === '' || value.length > 60 || !NAME_LIKE.test(value)) {
        return false;
    }

    if (NOT_NAMES.has(value.toLowerCase())) {
        return false;
    }

    return value.split(' ').length <= 4;
}

export function parseClientPaste(text: string, countries: CountryOption[]): ParsedClient {
    const result: ParsedClient = {};
    const countryLookup = buildCountryLookup(countries);
    const resolveCountry = (value: string): string | undefined => countryLookup.get(normalize(value));

    // Email first, from the raw text, so "_" in an address is never stripped.
    const emailMatch = text.match(EMAIL);

    if (emailMatch) {
        let address = emailMatch[0].replace(/\.+$/, '');

        // WhatsApp italic "_leo@x.com_": the opening "_" is a mark, not part of the address.
        if (address.startsWith('_') && text.includes(`${address}_`)) {
            address = address.replace(/^_+/, '');
        }

        result.email = address.toLowerCase();
    }

    const lines = text.split(/\r?\n/).map(cleanLine).filter(line => line !== '');
    const emailIndex = result.email ? lines.findIndex(line => line.toLowerCase().includes(result.email as string)) : -1;

    // Country: a labeled line wins, otherwise a line that is just a country name.
    for (const line of lines) {
        const labeled = line.match(COUNTRY_LABEL);
        const id = resolveCountry(labeled ? labeled[1] : line);

        if (id) {
            result.country = id;
            break;
        }
    }

    // Name: a labeled line wins.
    for (const line of lines) {
        const labeled = line.match(NAME_LABEL);

        if (!labeled) {
            continue;
        }

        const value = labeled[1].replace(EMAIL, '').trim();

        if (looksLikeName(value)) {
            result.name = value;
            break;
        }
    }

    if (result.name) {
        return result;
    }

    // No label: collect name-like lines. A line with an email may also carry the name ("Leo leo@x.com").
    const candidates: { index: number; value: string }[] = [];
    lines.forEach((line, index) => {
        const rest = (result.email ? line.replace(EMAIL, '') : line).replace(EMAIL_WORD, '').trim();

        if (rest !== line && index === emailIndex) {
            if (looksLikeName(rest)) {
                candidates.push({ index, value: rest });
            }

            return;
        }

        if (ANY_LABEL.test(line) || resolveCountry(line) || !looksLikeName(line)) {
            return;
        }

        candidates.push({ index, value: line });
    });

    const above = candidates.find(c => c.index === emailIndex - 1);
    const inline = candidates.find(c => c.index === emailIndex);
    const chosen = above ?? inline ?? candidates[0];

    if (chosen) {
        result.name = chosen.value;
    }

    return result;
}

/**
 * Paste handler for the name and email inputs. Does nothing for a plain single word
 * (normal paste), only acts on multi line text or text that contains an email.
 */
export function handleClientPaste(
    event: ClipboardEvent,
    countries: CountryOption[],
    apply: (found: ParsedClient) => void,
): void {
    const text = event.clipboardData?.getData('text') ?? '';

    if (!/[\r\n@]/.test(text)) {
        return;
    }

    const found = parseClientPaste(text, countries);

    if (!found.name && !found.email && !found.country) {
        return;
    }

    event.preventDefault();
    apply(found);
}
