/**
 * القائمة الجانبية بعد شيل «حجز موعد».
 *
 * اللي عايز موعد مع الدعم يفتح تذكرة من «الدعم»، فمفيش لينك لـ
 * /support/meetings، ولينك الدعم نفسه لسه موجود ويتلوّن على كل /support.
 */
import { readFileSync } from 'node:fs'
import { parse, compileTemplate } from '@vue/compiler-sfc'

const path = 'resources/js/Pages/User/Layout/Menu.vue'
const source = readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8')

let checks = 0
const fail = []
const ok = (cond, msg) => {
    checks++
    if (!cond) fail.push(msg)
}

const { descriptor, errors } = parse(source, { filename: path })
ok(errors.length === 0, `${path}: خطأ في التحليل — ${errors.map((e) => e.message).join('؛ ')}`)

const template = descriptor.template?.content ?? ''
const compiled = compileTemplate({ source: template, filename: path, id: path, compilerOptions: { prefixIdentifiers: true } })
ok(compiled.errors.length === 0, `${path}: خطأ في ترجمة القالب — ${compiled.errors.map((e) => e.message ?? e).join('؛ ')}`)

ok(!template.includes('/support/meetings'), 'القائمة لسه فيها /support/meetings')
ok(!template.includes('Book a meeting'), 'القائمة لسه فيها «Book a meeting»')
ok(template.includes('href="/support"'), 'لينك الدعم اختفى من القائمة')
ok(template.includes(":class=\"$page.url.startsWith('/support') ? 'bg-slate-50 text-black' : ''\""),
    'لينك الدعم لازم يتلوّن على كل /support')

if (fail.length) {
    console.error(fail.join('\n'))
    process.exit(1)
}

console.log(`OK — ${checks} فحصاً`)
