const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

export function resolveChatTimezone(businessTimezone) {
    const configured = window.AdasiPreferences?.regional?.timezone;
    if (typeof configured === 'string' && configured !== '' && configured !== 'system') {
        try {
            new Intl.DateTimeFormat('en-GB', { timeZone: configured });
            return configured;
        } catch {}
    }
    return businessTimezone;
}

function monthName(monthIndex, localeTag) {
    if (window.AdasiI18n.locale === 'id') {
        return new Intl.DateTimeFormat(localeTag, { timeZone: 'UTC', month: 'short' })
            .format(new Date(Date.UTC(2000, monthIndex - 1, 1)));
    }
    const registered = window.AdasiPreferences?.regionalRegistry?.months;
    return Array.isArray(registered) && typeof registered[monthIndex - 1] === 'string'
        ? registered[monthIndex - 1]
        : MONTHS[monthIndex - 1];
}

function utcOffset(minutes) {
    const absolute = Math.abs(minutes);
    const pad = (value) => String(value).padStart(2, '0');
    return `UTC${minutes < 0 ? '-' : '+'}${pad(Math.floor(absolute / 60))}:${pad(absolute % 60)}`;
}

/** Same labels as the server (RegionalDisplayFormatter), for messages that arrive without them. */
export function formatChatFallback(date, { timezone, timezoneLabel }) {
    const localeTag = window.AdasiI18n.locale === 'id' ? 'id-ID' : 'en-GB';
    const timeZone = resolveChatTimezone(timezone);
    const regional = window.AdasiPreferences?.regional;
    const parts = new Intl.DateTimeFormat('en-GB', {
        timeZone,
        calendar: 'gregory',
        numberingSystem: 'latn',
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
        hourCycle: 'h23',
    }).formatToParts(date);
    const part = (type) => parts.find((item) => item.type === type)?.value || '';
    const [year, month, day, minute] = [part('year'), part('month'), part('day'), part('minute').padStart(2, '0')];
    const hour = Number(part('hour')) % 24;
    const dateKey = `${year}-${month}-${day}`;

    let formattedDate = `${day} ${monthName(Number(month), localeTag)} ${year}`;
    if (regional?.date_format === 'dmy') formattedDate = `${day}/${month}/${year}`;
    if (regional?.date_format === 'iso') formattedDate = dateKey;

    const clock = regional?.time_format === '12h'
        ? `${hour % 12 || 12}:${minute} ${hour < 12 ? 'AM' : 'PM'}`
        : `${String(hour).padStart(2, '0')}:${minute}`;
    const weekday = (width) => new Intl.DateTimeFormat(localeTag, { timeZone, weekday: width }).format(date);

    let zoneLabel = timezoneLabel;
    if (timeZone !== timezone) {
        const wall = Date.UTC(Number(year), Number(month) - 1, Number(day), hour, Number(minute), Number(part('second')));
        zoneLabel = utcOffset(Math.round((wall - Math.floor(date.getTime() / 1000) * 1000) / 60000));
    }

    return {
        dateKey,
        dateLabel: `${weekday('long')}, ${formattedDate}`,
        time: `${weekday('short')}, ${formattedDate}, ${clock} ${zoneLabel}`,
    };
}

/** Compact clock-and-zone label extracted from time_short or full regional chat timestamp. */
export function extractShortChatTime(fullTime, shortTime = '') {
    if (typeof shortTime === 'string' && shortTime.trim() !== '') {
        return shortTime.trim();
    }
    const raw = String(fullTime ?? '').trim();
    if (raw === '') return '';
    const segments = raw.split(', ');
    const last = segments[segments.length - 1] ?? raw;
    return /\d{1,2}:\d{2}/.test(last) ? last.trim() : raw;
}
