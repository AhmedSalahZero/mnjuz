/**
 * «إعادة تشغيل المسار لجهة الاتصال» في عقدة البداية.
 *
 * المحفوظ لا يتغيّر: fields.timeout بالدقائق، يكتبه FlowService في
 * flows.trigger_timeout ويقرؤه FlowExecutionService (findTimedOutFlow). الواجهة
 * تعرضه بالساعات كما طلب التاجر، والقيمة القديمة التي لا تنقسم على 60 تُعرض
 * بالدقائق كما هي، ففتح المسار وحفظه لا يغيّر مدّته.
 */

const MINUTES_PER_HOUR = 60

export const RERUN_UNITS = ['hours', 'minutes']

/** ما يقترحه تفعيل الخيار: مثال التاجر، 24 ساعة. */
export const DEFAULT_RERUN = Object.freeze({ amount: 24, unit: 'hours' })

const positiveNumber = (value) => {
    if (value === null || value === undefined || value === '') return null
    const number = Number(value)
    return Number.isFinite(number) && number > 0 ? number : null
}

/**
 * @param {number|string|null|undefined} minutes fields.timeout المحفوظ
 * @returns {{enabled: boolean, amount: number, unit: 'hours'|'minutes'}}
 */
export function rerunFromMinutes(minutes) {
    const value = positiveNumber(minutes)

    if (value === null) {
        return { enabled: false, amount: DEFAULT_RERUN.amount, unit: DEFAULT_RERUN.unit }
    }

    return value % MINUTES_PER_HOUR === 0
        ? { enabled: true, amount: value / MINUTES_PER_HOUR, unit: 'hours' }
        : { enabled: true, amount: value, unit: 'minutes' }
}

/**
 * @param {{enabled: boolean, amount: number|string, unit: string}} rerun
 * @returns {number|null} الدقائق، أو null حين لا إعادة تشغيل
 */
export function rerunToMinutes({ enabled, amount, unit }) {
    if (!enabled) return null

    const value = positiveNumber(amount)
    if (value === null) return null

    const minutes = Math.round(unit === 'minutes' ? value : value * MINUTES_PER_HOUR)

    return minutes > 0 ? minutes : null
}
