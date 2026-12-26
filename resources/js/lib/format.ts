/** "£12.75" from pence. */
export function formatMoney(pence: number, currency: string): string {
    return new Intl.NumberFormat('en-GB', {
        style: 'currency',
        currency,
    }).format(pence / 100);
}

/** "3 Jan 2027" from "2027-01-03", without shifting between timezones. */
export function formatDay(day: string): string {
    return new Intl.DateTimeFormat('en-GB', {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        timeZone: 'UTC',
    }).format(new Date(`${day}T00:00:00Z`));
}

/** "7h 30m" from minutes. */
export function formatMinutes(minutes: number): string {
    const hours = Math.floor(minutes / 60);
    const rest = minutes % 60;

    if (hours === 0 && rest > 0) {
        return `${rest}m`;
    }

    return rest === 0 ? `${hours}h` : `${hours}h ${rest}m`;
}

/** "8:45am" or "10pm" from "08:45" or "22:00". */
export function formatTime(time: string): string {
    const [hours, minutes] = time.split(':').map(Number);
    const hour = hours % 12 === 0 ? 12 : hours % 12;
    const rest = minutes === 0 ? '' : `:${String(minutes).padStart(2, '0')}`;

    return `${hour}${rest}${hours < 12 ? 'am' : 'pm'}`;
}

/** "Mon 28 Dec" from "2026-12-28". */
export function formatShortDay(day: string): string {
    return new Intl.DateTimeFormat('en-GB', {
        weekday: 'short',
        day: 'numeric',
        month: 'short',
        timeZone: 'UTC',
    })
        .format(new Date(`${day}T00:00:00Z`))
        .replace(',', '');
}

/** "9am – 5pm", "10pm – 6am (+1 day)", or "9am – ?" when the end is missing. */
export function formatTimes(
    start: string,
    end: string | null,
    endsNextDay = false,
): string {
    return `${formatTime(start)} – ${end ? formatTime(end) : '?'}${endsNextDay ? ' (+1 day)' : ''}`;
}

/** "December 2026" from "2026-12-01". */
export function formatMonth(day: string): string {
    return new Intl.DateTimeFormat('en-GB', {
        month: 'long',
        year: 'numeric',
        timeZone: 'UTC',
    }).format(new Date(`${day}T00:00:00Z`));
}
