/**
 * «إعادة تشغيل المسار لجهة الاتصال» في عقدة البداية (Start-node.vue).
 *
 * العقد المحفوظ لا يتغيّر: fields.timeout بالدقائق (FlowService يكتبه في
 * flows.trigger_timeout). الواجهة تعرضه بالساعات، وتُبقي القيم القديمة غير
 * القابلة للقسمة على 60 بالدقائق كما هي، فلا يتغيّر مسار محفوظ بفتحه.
 *
 * يُشغَّل من جذر المشروع: node tests/js/flow-rerun.mjs
 */
import { rerunFromMinutes, rerunToMinutes, DEFAULT_RERUN } from '../../modules/FlowBuilder/Pages/User/Components/vue-flow/flowRerun.js'

let checks = 0
const fail = []
const same = (actual, expected, msg) => {
    checks++
    const a = JSON.stringify(actual)
    const e = JSON.stringify(expected)
    if (a !== e) fail.push(`${msg} — توقّعنا ${e} ووجدنا ${a}`)
}

// ------------------------------------------------ القراءة من المحفوظ

same(rerunFromMinutes(1440), { enabled: true, amount: 24, unit: 'hours' }, '1440 دقيقة = 24 ساعة')
same(rerunFromMinutes(60), { enabled: true, amount: 1, unit: 'hours' }, 'المسار الوحيد المستعمل اليوم (60) يظهر ساعة')
same(rerunFromMinutes('120'), { enabled: true, amount: 2, unit: 'hours' }, 'القيمة النصّية تُقرأ رقماً')
same(rerunFromMinutes(90), { enabled: true, amount: 90, unit: 'minutes' }, '90 لا تُقرّب إلى ساعة ونصف')
same(rerunFromMinutes(45), { enabled: true, amount: 45, unit: 'minutes' }, 'أقل من ساعة تبقى دقائق')
same(rerunFromMinutes(null), { enabled: false, amount: DEFAULT_RERUN.amount, unit: 'hours' }, 'بلا مدة: الخيار مطفأ')
same(rerunFromMinutes(undefined), { enabled: false, amount: DEFAULT_RERUN.amount, unit: 'hours' }, 'مسار قديم بلا الحقل')
same(rerunFromMinutes(''), { enabled: false, amount: DEFAULT_RERUN.amount, unit: 'hours' }, 'الفراغ غياب')
same(rerunFromMinutes(0), { enabled: false, amount: DEFAULT_RERUN.amount, unit: 'hours' }, 'الصفر معطّل كما في FlowService')
same(rerunFromMinutes(-5), { enabled: false, amount: DEFAULT_RERUN.amount, unit: 'hours' }, 'السالب معطّل')
same(rerunFromMinutes('abc'), { enabled: false, amount: DEFAULT_RERUN.amount, unit: 'hours' }, 'غير الرقمي معطّل')

// ------------------------------------------------ الكتابة إلى المحفوظ

same(rerunToMinutes({ enabled: true, amount: 24, unit: 'hours' }), 1440, '24 ساعة = 1440 دقيقة')
same(rerunToMinutes({ enabled: true, amount: '3', unit: 'hours' }), 180, 'المدخل نصّاً من حقل الرقم')
same(rerunToMinutes({ enabled: true, amount: 90, unit: 'minutes' }), 90, 'الدقائق كما هي')
same(rerunToMinutes({ enabled: false, amount: 24, unit: 'hours' }), null, 'المطفأ لا يُحفظ له مدة')
same(rerunToMinutes({ enabled: true, amount: '', unit: 'hours' }), null, 'مفعّل بلا مدة: لا شيء يُحفظ (والعقدة تُنبّه)')
same(rerunToMinutes({ enabled: true, amount: 0, unit: 'hours' }), null, 'الصفر لا يُحفظ')
same(rerunToMinutes({ enabled: true, amount: 1.5, unit: 'hours' }), 90, 'ساعة ونصف = 90 دقيقة')
same(rerunToMinutes({ enabled: true, amount: 24, unit: 'days' }), 1440, 'وحدة غير معروفة تُعامل ساعات')

// ------------------------------------------------ ذهاب وإياب

for (const minutes of [60, 90, 1440, 2880, 30, 10080]) {
    same(rerunToMinutes(rerunFromMinutes(minutes)), minutes, `فتح المسار وحفظه لا يغيّر ${minutes}`)
}

same(DEFAULT_RERUN, { amount: 24, unit: 'hours' }, 'تفعيل الخيار يقترح 24 ساعة (مثال التاجر)')

if (fail.length) {
    console.error(fail.join('\n'))
    process.exit(1)
}

console.log(`OK — ${checks} فحصاً`)
