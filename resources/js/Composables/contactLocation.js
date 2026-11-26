/**
 * آخر موقع شاركه العميل على واتساب (contacts.location).
 *
 * يصل كائناً من cast الموديل: {latitude, longitude, name, address, shared_at, chat_id}.
 * يُقبل نصّ JSON كذلك، وما لا يصلح موقعاً يُرجع null فلا يُعرض الصفّ.
 */
export function normalizeContactLocation(raw) {
    let value = raw

    if (typeof raw === 'string') {
        try {
            value = JSON.parse(raw)
        } catch {
            return null
        }
    }

    if (!value || typeof value !== 'object') {
        return null
    }

    const latitude = Number(value.latitude)
    const longitude = Number(value.longitude)

    if (!Number.isFinite(latitude) || !Number.isFinite(longitude)
        || value.latitude === null || value.longitude === null
        || latitude < -90 || latitude > 90 || longitude < -180 || longitude > 180
        || (latitude === 0 && longitude === 0)) {
        return null
    }

    const text = (field) => (typeof field === 'string' && field.trim() !== '' ? field.trim() : null)

    return {
        latitude,
        longitude,
        name: text(value.name),
        address: text(value.address),
        sharedAt: text(value.shared_at),
    }
}

/** الرابط نفسه الذي تفتحه فقاعة الموقع في المحادثة (ChatBubble.vue). */
export function googleMapsUrl(location) {
    if (!location) {
        return null
    }

    return `https://www.google.com/maps/search/?api=1&query=${location.latitude},${location.longitude}`
}
