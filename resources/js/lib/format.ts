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

/** A pay type's amounts, in pence and minutes. Only the ones its kind needs are filled in. */
export type Amounts = {
    hourly_rate_pence: number | null;
    yearly_salary_pence: number | null;
    contracted_weekly_minutes: number | null;
    overtime_rate_pence: number | null;
};

/** "£12.75 an hour" or "£32,000.00 a year, 40h a week, overtime £18.00 an hour". */
export function formatAmounts(
    amounts: Amounts | null,
    currency: string,
): string {
    if (!amounts) {
        return 'No amounts yet';
    }

    return [
        amounts.hourly_rate_pence &&
            `${formatMoney(amounts.hourly_rate_pence, currency)} an hour`,
        amounts.yearly_salary_pence &&
            `${formatMoney(amounts.yearly_salary_pence, currency)} a year`,
        amounts.contracted_weekly_minutes &&
            `${formatMinutes(amounts.contracted_weekly_minutes)} a week`,
        amounts.overtime_rate_pence &&
            `overtime ${formatMoney(amounts.overtime_rate_pence, currency)} an hour`,
    ]
        .filter(Boolean)
        .join(', ');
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
