/** قواعد لامورا: نصوص الأحداث والأسباب، وتحويل المدة. */

export const ruleEvents = {
    created: 'Is booked',
    confirmed: 'Is confirmed',
    rescheduled: 'Is moved to another time',
    cancelled: 'Is cancelled',
    completed: 'Is completed',
    no_show: 'Customer did not come',
}

export const runReasons = {
    booking_changed: 'The booking changed before the message time.',
    rule_off: 'The rule was turned off or deleted.',
    too_late: 'The message time passed long ago.',
    subscription_ended: 'The subscription ended.',
    addon_off: 'The Lumora plugin is off in the plan.',
    not_connected: 'Lumora needs a new connection.',
    lumora_plan: 'The Lumora plan does not include the API.',
    whatsapp_not_connected: 'WhatsApp is not connected.',
    channel_not_in_plan: 'WhatsApp is not available in your plan.',
    message_limit: 'The monthly message limit was reached.',
    template_unavailable: 'The template is no longer available.',
    no_phone: 'The booking has no phone number.',
    contact_deleted: 'The contact was deleted.',
    contact_other_channel: 'The number belongs to a contact on another channel.',
    contacts_limit: 'The plan contacts limit was reached.',
    opted_out: 'The contact opted out of marketing.',
    send_failed: 'WhatsApp did not accept the message.',
    unknown: 'The result is unknown. Check the conversation.',
    error: 'Something went wrong.',
    branch_removed: 'The branch was removed from the connection.',
    connection_changed: 'Another Lumora app was connected.',
}

export const bookingLabels = {
    reference: 'Booking reference',
    date: 'Booking date',
    time: 'Booking time',
    service: 'Service',
    employee: 'Employee',
    branch: 'Branch',
}

/** الحالة ← [النص، الألوان]. */
export const runStatuses = {
    pending: ['Waiting', 'bg-slate-100 text-slate-600'],
    sending: ['Sending', 'bg-slate-100 text-slate-600'],
    sent: ['Sent', 'bg-green-50 text-green-700'],
    skipped: ['Skipped', 'bg-amber-50 text-amber-700'],
    cancelled: ['Cancelled', 'bg-slate-100 text-slate-600'],
    failed: ['Failed', 'bg-red-50 text-red-700'],
}

export const delayTexts = { none: 'Right away', minutes: 'After {n} minutes', hours: 'After {n} hours', days: 'After {n} days' }

/** مفتاح نص المدة، ومعه {n}. */
export function delayText(minutes) {
    const { amount, unit } = delayParts(minutes)
    return amount === 0 ? delayTexts.none : delayTexts[unit]
}

const UNITS = { days: 1440, hours: 60, minutes: 1 }

/** المدة بالدقائق ← أكبر وحدة تقسمها. */
export function delayParts(minutes) {
    const value = Number(minutes) || 0
    for (const [unit, size] of Object.entries(UNITS)) {
        if (value > 0 && value % size === 0) {
            return { amount: value / size, unit }
        }
    }
    return { amount: 0, unit: 'minutes' }
}

export function delayMinutes({ amount, unit }) {
    const value = Math.max(0, Math.floor(Number(amount) || 0))
    return value * (UNITS[unit] ?? 1)
}
