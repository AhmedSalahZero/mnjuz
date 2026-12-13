const visitInFlight = (router) => {
    const visit = router.activeVisit
    return Boolean(visit && !visit.completed && !visit.cancelled && !visit.interrupted)
}

/**
 * يشغّل callback حين لا تكون زيارة Inertia جارية.
 *
 * زيارة جديدة في Inertia تلغي الجارية: تحديث يبدأ والموظف يفتح محادثة كان
 * يلغي فتحها. فينتظر التحديث انتهاءها. الفحص بعد finish بلحظة: زيارة
 * قطعت السابقة تُطلق finish لها قبل أن تبدأ هي.
 *
 * @returns {() => void} إلغاء الانتظار (عند إزالة الصفحة)
 */
export function whenNoVisitInFlight(router, callback) {
    if (!visitInFlight(router)) {
        callback()
        return () => {}
    }

    let cancelled = false
    let timer = null
    const stop = router.on('finish', () => {
        clearTimeout(timer)
        timer = setTimeout(() => {
            if (cancelled || visitInFlight(router)) return
            cancelled = true
            stop()
            callback()
        }, 0)
    })

    return () => {
        cancelled = true
        clearTimeout(timer)
        stop()
    }
}
