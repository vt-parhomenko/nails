package ua.nails.core.model

/**
 * A category of the standard service catalog (GET /catalog/services, architecture 4.3.1) with its active items in
 * order. The catalog is the same for every tenant.
 */
data class CatalogCategory(
    val id: String,
    val code: String,
    val name: String,
    val items: List<CatalogItem>,
)

/** An item of the standard catalog: picking it fills the name and the kind of a new service. */
data class CatalogItem(
    val id: String,
    val code: String,
    val name: String,
    val categoryId: String,
    /** Kind hint for the form: main or add-on. */
    val defaultKind: ServiceKind,
    /** Everyday forms for the search, lower case («манік», «гелька»). */
    val synonyms: List<String>,
)

/**
 * A PATCH value (architecture 7.1): the property of a changes object is null when the field stays as it is; a
 * [Patch] carries the new value, and its null [value] clears an optional field.
 */
data class Patch<out T>(val value: T)

/**
 * POST /services (architecture 7.16): from the catalog ([catalogServiceId], the server takes its category) or the
 * master's own ([catalogCategoryId] or null for «Інше»). A combo comes with its parts, a main service or a combo
 * with its add-ons.
 */
data class NewService(
    val kind: ServiceKind,
    val name: String,
    val catalogServiceId: String?,
    val catalogCategoryId: String?,
    val description: String?,
    val durationMin: Int,
    val priceMinor: Long,
    val priceIsFrom: Boolean,
    /** Null — from the booking rules. */
    val bufferAfterMin: Int?,
    val isBookableOnline: Boolean,
    val isActive: Boolean,
    val comboItemIds: List<String> = emptyList(),
    val addonIds: List<String> = emptyList(),
    val aliases: List<String> = emptyList(),
)

/**
 * PATCH /services/{id}: only the given fields change (the app sends what the master changed). The kind never
 * changes; parts, add-ons and everyday names have their own PUTs.
 */
data class ServiceChanges(
    val name: String? = null,
    val description: Patch<String?>? = null,
    /** [Patch] with null — unlink from the catalog (the category stays). */
    val catalogServiceId: Patch<String?>? = null,
    val catalogCategoryId: Patch<String?>? = null,
    val durationMin: Int? = null,
    val priceMinor: Long? = null,
    val priceIsFrom: Boolean? = null,
    val bufferAfterMin: Patch<Int?>? = null,
    val isBookableOnline: Boolean? = null,
    val isActive: Boolean? = null,
    val position: Int? = null,
) {
    val isEmpty: Boolean
        get() = this == ServiceChanges()
}

/**
 * How one master does one service (GET/PUT /staff/{id}/services, architecture 4.3): enabled with the service's own
 * price and duration unless overridden. The server keeps only differences from that default.
 */
data class StaffServiceSetting(
    val serviceId: String,
    val isEnabled: Boolean = true,
    /** Null — the price of the service. */
    val priceMinor: Long? = null,
    /** Null — the duration of the service. */
    val durationMin: Int? = null,
) {
    val isDefault: Boolean get() = isEnabled && priceMinor == null && durationMin == null
}
