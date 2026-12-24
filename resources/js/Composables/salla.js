/** نصوص سلة ومنطقها في الواجهة، بلا مكوّنات: يُختبر بـ node. */

export const eventLabels = {
    cart_abandoned: 'A customer leaves items in the cart',
    cod_confirm: 'A cash on delivery order needs confirming',
    payment_pending: 'An order is waiting for payment',
    in_progress: 'The order is in progress',
    shipped: 'The order is shipped',
    delivered: 'The order is delivered',
    canceled: 'The order is cancelled',
    tracking: 'The tracking link is ready',
    rating: 'Time to ask for a review after delivery',
    new_order: 'A new order arrives',
}

/** رسائل لا تُرسل من العاشرة مساءً حتى التاسعة صباحاً (SallaQuietHours). */
export const waitsForMorning = (event) => ['cart_abandoned', 'payment_pending', 'rating'].includes(event)

export const fieldLabels = {
    customer: 'Customer name',
    reference: 'Order number',
    total: 'Total',
    status: 'Order status',
    items: 'Products',
    order_url: 'Order link',
    cart_url: 'Cart link',
    tracking_url: 'Tracking link',
    rating_url: 'Review link',
}

export const buttonActions = { confirm: 'Confirm the order', cancel: 'Ask to cancel' }

export const runReasons = {
    order_changed: 'The order changed before the message time.',
    cart_changed: 'The cart was bought or removed before the message time.',
    confirmed_by_button: 'The customer confirmed with the button and got a reply.',
    link_missing: 'There is no link from Salla, so the message was not sent.',
    cancel_asked: 'The customer asked to cancel this order.',
    order_old: 'The order is older than the rule.',
    shipment_done: 'The shipment was delivered, cancelled or returned.',
    buttons_changed: 'The template buttons changed. Edit the rule and choose what each button does.',
    rule_off: 'The rule was turned off or deleted.',
    too_late: 'The message time passed long ago.',
    subscription_ended: 'The subscription ended.',
    addon_off: 'The Salla plugin is off in the plan.',
    not_connected: 'The Salla store is not connected.',
    salla_refused: 'Salla refused to show the order.',
    whatsapp_not_connected: 'WhatsApp is not connected.',
    channel_not_in_plan: 'WhatsApp is not available in your plan.',
    message_limit: 'The monthly message limit was reached.',
    template_unavailable: 'The template is no longer available.',
    no_phone: 'The order has no phone number.',
    contact_deleted: 'The contact was deleted.',
    contact_other_channel: 'The number belongs to a contact on another channel.',
    contacts_limit: 'The plan contacts limit was reached.',
    opted_out: 'The contact opted out of marketing.',
    send_failed: 'WhatsApp did not accept the message.',
    unknown: 'The result is unknown. Check the conversation.',
    error: 'Something went wrong.',
}

/** سبب حال الرسالة. خطأ والرسالة تنتظر: سنعيد المحاولة. */
export const runReason = (status, reason) => (status === 'pending' && reason === 'error' ? 'Something went wrong. We will try again.' : (runReasons[reason] ?? 'Other reason'))

/** حالة الربط ← [النص، الألوان، الشرح]. */
export const connectionStatuses = {
    waiting: ['Waiting for Salla', 'bg-slate-100 text-slate-600', 'The code arrived. We are waiting for Salla to finish installing the app.'],
    active: ['Connected', 'bg-green-50 text-green-700', null],
    reconnect_required: ['Needs a new installation', 'bg-amber-50 text-amber-700', 'Salla no longer accepts our access. Delete the app from your Salla store, then install it again. The connection comes back by itself.'],
    uninstalled: ['The app was removed', 'bg-amber-50 text-amber-700', 'The app was removed from your Salla store, so messages stopped. Install it again and the connection comes back by itself.'],
}

/** رسائل نافذة الطلبات. */
export const orderMessages = {
    not_connected: 'The Salla store is not connected.',
    unsupported_channel: 'Salla orders are shown for WhatsApp conversations only.',
    unsupported_phone: 'The number must be saved in international format.',
    no_message: 'Salla orders open after the customer sends a first message.',
    not_found: 'There is no Salla customer with this number. The order may be under another number.',
    reconnect: 'The Salla connection needs to be renewed by the owner or a manager in Plugins.',
    missing_scope: 'The Salla app does not have permission to read the orders.',
    busy: 'Salla is busy. Try again in a minute.',
    forbidden: 'You are not allowed to access this conversation.',
    gone: 'This is no longer available.',
}
export const orderMessage = (state) => orderMessages[state] ?? 'Salla is not available now. Try again later.'
/** صف الشحنة: «لا يوجد» هنا عن الطلب، لا عن رقم العميل. */
export const shipmentMessage = (state) => (state === 'not_found' ? 'This order is no longer available.' : orderMessage(state))

/** حالات تنفع معها إعادة المحاولة. */
export const canRetry = (state) => ['down', 'busy', 'not_found', 'refused'].includes(state)

const TONES = {
    payment_pending: 'bg-amber-50 text-amber-700',
    under_review: 'bg-amber-50 text-amber-700',
    delivered: 'bg-green-50 text-green-700',
    completed: 'bg-green-50 text-green-700',
    canceled: 'bg-red-50 text-red-700',
    deleted: 'bg-red-50 text-red-700',
}
export const statusTone = (slug) => TONES[slug] ?? 'bg-sky-50 text-sky-700'

const THREE_DECIMALS = ['KWD', 'BHD', 'OMR', 'JOD']
export function money(total, locale = 'ar') {
    const amount = Number(total?.amount)
    if (total?.amount === null || total?.amount === undefined || Number.isNaN(amount)) return '—'
    const text = new Intl.NumberFormat('en', { maximumFractionDigits: THREE_DECIMALS.includes(total.currency) ? 3 : 2 }).format(amount)
    const currency = total.currency === 'SAR' && locale === 'ar' ? 'ريال' : (total.currency ?? '')

    return `${text} ${currency}`.trim()
}

/** الزر لكل محادثة واتساب والمتجر مربوط. الخادم يقرر هل يعرض الطلبات. */
export const showsSalla = (salla, contact) => Boolean(salla?.connected) && (contact?.channel || 'whatsapp') === 'whatsapp'

/** متغيرات القالب بعد تغيير الحدث: قيمة لا توجد في الحدث الجديد تعود لاسم العميل. */
export const keepKnownFields = (variables, fields) => variables.map((v) => (v.source === 'salla' && !fields.includes(v.value) ? { source: 'salla', value: 'customer' } : v))

/** رقم الزر ← اسمه كما تعرضه الصفحة. */
export function buttonTexts(buttons) {
    return Object.fromEntries((buttons ?? []).map((button) => [button.index, button.text]))
}

/** معنى كل زر في القالب كما حُفظ. الجديد يختاره التاجر: ترتيب الأزرار لا يقول أيها «تأكيد». */
export function buttonsFor(buttons, saved = {}) {
    return Object.fromEntries((buttons ?? []).map((button) => [button.index, saved?.[button.index] ?? null]))
}
