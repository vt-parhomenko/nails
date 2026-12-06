package ua.nails.core.model

import java.time.Instant

/**
 * A value from the local cache with the moment it was loaded from the server: the offline banner says
 * "оновлено о 14:32" (architecture 10.7).
 */
data class Cached<out T>(val value: T, val fetchedAt: Instant)
