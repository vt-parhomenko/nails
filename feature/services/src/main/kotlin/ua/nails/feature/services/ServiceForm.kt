package ua.nails.feature.services

import ua.nails.core.model.CatalogCategory
import ua.nails.core.model.CatalogItem
import ua.nails.core.model.NewService
import ua.nails.core.model.Patch
import ua.nails.core.model.Service
import ua.nails.core.model.ServiceChanges
import ua.nails.core.model.ServiceKind
import ua.nails.core.model.StaffMember
import ua.nails.core.model.StaffServiceSetting
import ua.nails.core.ui.format.editableHryvnias
import ua.nails.core.ui.format.parseHryvnias

/** Fields of the service form; the server's 422 `errors` land on them too. */
enum class ServiceField { Name, Category, Kind, Duration, Price, BufferAfter, Description, ComboItems, Addons, Aliases, Staff }

/** How one master of a studio does this service, as typed: empty price or duration — as in the service. */
data class StaffDraft(val enabled: Boolean = true, val price: String = "", val duration: String = "") {
    fun toSetting(serviceId: String): StaffServiceSetting? {
        val price = if (price.isBlank()) null else parseHryvnias(price) ?: return null
        val duration = if (duration.isBlank()) null else duration.trim().toIntOrNull()?.takeIf { it in 0..DURATION_MAX } ?: return null
        return StaffServiceSetting(serviceId, enabled, price, duration)
    }

    companion object {
        fun of(setting: StaffServiceSetting?) = StaffDraft(
            enabled = setting?.isEnabled ?: true,
            price = setting?.priceMinor?.let(::editableHryvnias).orEmpty(),
            duration = setting?.durationMin?.toString().orEmpty(),
        )
    }
}

/** The service as the master edits it: numbers as typed, relations by id. */
data class ServiceDraft(
    val kind: ServiceKind = ServiceKind.Main,
    /** The catalog item it comes from; null — the master's own service. */
    val catalogServiceId: String? = null,
    /** Category of an own service; null — «Інше». A catalog item brings its own. */
    val categoryId: String? = null,
    val name: String = "",
    val description: String = "",
    val duration: String = "",
    val price: String = "",
    val priceIsFrom: Boolean = false,
    /** Empty — from the booking rules. */
    val bufferAfter: String = "",
    val isBookableOnline: Boolean = true,
    val isActive: Boolean = true,
    val comboItemIds: List<String> = emptyList(),
    val addonIds: List<String> = emptyList(),
    /** For an add-on: the main services and combos it is offered with. */
    val parentIds: Set<String> = emptySet(),
    val aliases: List<String> = emptyList(),
    /** Studio owner: how each master does it. */
    val staff: Map<String, StaffDraft> = emptyMap(),
) {
    val minDuration: Int get() = if (kind == ServiceKind.Addon) 0 else 1

    val durationMin: Int? get() = duration.trim().toIntOrNull()?.takeIf { it in minDuration..DURATION_MAX }

    val priceMinor: Long? get() = parseHryvnias(price)

    /** The break after, or null for «як у правилах»; [bufferAfterIsValid] tells a wrong number apart. */
    val bufferAfterMin: Int? get() = bufferAfter.trim().toIntOrNull()?.takeIf { it in 0..BUFFER_MAX }

    val bufferAfterIsValid: Boolean get() = bufferAfter.isBlank() || bufferAfterMin != null

    /** Fields the form itself finds wrong (before the server). */
    val invalid: Set<ServiceField>
        get() = buildSet {
            if (name.isBlank() || name.trim().length > NAME_MAX) add(ServiceField.Name)
            if (durationMin == null) add(ServiceField.Duration)
            if (priceMinor == null) add(ServiceField.Price)
            if (!bufferAfterIsValid) add(ServiceField.BufferAfter)
            if (description.length > DESCRIPTION_MAX) add(ServiceField.Description)
            if (kind == ServiceKind.Combo && comboItemIds.size < MIN_COMBO_ITEMS) add(ServiceField.ComboItems)
            if (staff.values.any { it.enabled && it.toSetting("") == null }) add(ServiceField.Staff)
        }

    fun toNewService(): NewService = NewService(
        kind = kind,
        name = name.trim(),
        catalogServiceId = catalogServiceId,
        catalogCategoryId = categoryId,
        description = description.trim().ifEmpty { null },
        durationMin = durationMin ?: 0,
        priceMinor = priceMinor ?: 0,
        priceIsFrom = priceIsFrom,
        bufferAfterMin = bufferAfterMin,
        isBookableOnline = isBookableOnline,
        isActive = isActive,
        comboItemIds = if (kind == ServiceKind.Combo) comboItemIds else emptyList(),
        addonIds = if (kind == ServiceKind.Addon) emptyList() else addonIds,
        aliases = normalizedAliases(aliases),
    )

    /** What a PATCH sends: only what differs from [base]. */
    fun changesFrom(base: Service): ServiceChanges = ServiceChanges(
        name = name.trim().takeIf { it != base.name },
        // Empty — no description (null).
        description = description.trim().ifEmpty { null }.let { if (it != base.description) Patch(it) else null },
        // The category of a catalog item is the catalog's: only an own service changes it.
        catalogCategoryId = if (base.catalogServiceId == null && categoryId != base.catalogCategoryId) Patch(categoryId) else null,
        durationMin = durationMin?.takeIf { it != base.durationMin },
        priceMinor = priceMinor?.takeIf { it != base.price.amountMinor },
        priceIsFrom = priceIsFrom.takeIf { it != base.priceIsFrom },
        // Empty — back to the booking rules (null).
        bufferAfterMin = if (bufferAfterIsValid && bufferAfterMin != base.bufferAfterMin) Patch(bufferAfterMin) else null,
        isBookableOnline = isBookableOnline.takeIf { it != base.isBookableOnline },
        isActive = isActive.takeIf { it != base.isActive },
    )

    companion object {
        /** Server limits (architecture 7.16). */
        const val NAME_MAX = 100
        const val DESCRIPTION_MAX = 1000
        const val ALIAS_MAX = 60
        const val ALIASES_MAX = 20
        const val MIN_COMBO_ITEMS = 2

        fun of(service: Service, services: List<Service>, staff: List<StaffMember>, settings: Map<String, List<StaffServiceSetting>>) = ServiceDraft(
            kind = service.kind,
            catalogServiceId = service.catalogServiceId,
            categoryId = service.catalogCategoryId,
            name = service.name,
            description = service.description.orEmpty(),
            duration = service.durationMin.toString(),
            price = editableHryvnias(service.price.amountMinor),
            priceIsFrom = service.priceIsFrom,
            bufferAfter = service.bufferAfterMin?.toString().orEmpty(),
            isBookableOnline = service.isBookableOnline,
            isActive = service.isActive,
            comboItemIds = service.comboItemIds,
            addonIds = service.addonIds,
            parentIds = services.filter { service.id in it.addonIds }.map { it.id }.toSet(),
            aliases = service.aliases,
            staff = staff.associate { member -> member.id to StaffDraft.of(settings[member.id]?.firstOrNull { it.serviceId == service.id }) },
        )
    }
}

internal const val DURATION_MAX = 720
internal const val BUFFER_MAX = 240

/**
 * Everyday names the way the server stores them (`AliasNormalizer`, architecture 7.16): lower case, one space,
 * the apostrophe «'», no repeats — so the form compares like with like.
 */
internal fun normalizedAliases(aliases: List<String>): List<String> = aliases
    .map { alias -> alias.trim().lowercase().replace(Regex("""\s+"""), " ").replace(Regex("[’ʼ`]"), "'") }
    .filter { it.isNotEmpty() }
    .distinct()

/** One write of a save, in the order the form sends them. */
sealed interface SaveStep {
    data class Fields(val changes: ServiceChanges) : SaveStep

    data class Combo(val itemIds: List<String>) : SaveStep

    data class Addons(val addonIds: List<String>) : SaveStep

    data class Aliases(val aliases: List<String>) : SaveStep

    /** The add-ons of another service ([serviceId]) with this add-on put in or taken out. */
    data class Parent(val serviceId: String, val addonIds: List<String>) : SaveStep

    /** A master's settings whole, with this service changed. */
    data class Staff(val staffId: String, val settings: List<StaffServiceSetting>) : SaveStep
}

/** Writes of the service itself: its fields, parts, add-ons, everyday names. */
internal fun serviceSteps(base: Service, draft: ServiceDraft): List<SaveStep> = buildList {
    val changes = draft.changesFrom(base)
    if (!changes.isEmpty) add(SaveStep.Fields(changes))
    if (base.kind == ServiceKind.Combo && draft.comboItemIds != base.comboItemIds) add(SaveStep.Combo(draft.comboItemIds))
    if (base.kind != ServiceKind.Addon && draft.addonIds != base.addonIds) add(SaveStep.Addons(draft.addonIds))
    val aliases = normalizedAliases(draft.aliases)
    if (aliases.sorted() != base.aliases.sorted()) add(SaveStep.Aliases(aliases))
}

/** Writes around the service: the services an add-on is offered with, and per-master settings (studio). */
internal fun relationSteps(
    base: Service,
    draft: ServiceDraft,
    services: List<Service>,
    staff: List<StaffMember>,
    settings: Map<String, List<StaffServiceSetting>>,
): List<SaveStep> = buildList {
    if (base.kind == ServiceKind.Addon) {
        services.filter { it.id != base.id && it.kind != ServiceKind.Addon }.forEach { parent ->
            val has = base.id in parent.addonIds
            val wants = parent.id in draft.parentIds
            if (has != wants) add(SaveStep.Parent(parent.id, if (wants) parent.addonIds + base.id else parent.addonIds - base.id))
        }
    }
    staff.forEach { member ->
        val current = settings[member.id].orEmpty()
        val now = current.firstOrNull { it.serviceId == base.id } ?: StaffServiceSetting(base.id)
        val wanted = draft.staff[member.id]?.toSetting(base.id) ?: return@forEach
        val same = now.isEnabled == wanted.isEnabled && now.priceMinor == wanted.priceMinor && now.durationMin == wanted.durationMin
        if (!same) add(SaveStep.Staff(member.id, current.filter { it.serviceId != base.id } + wanted))
    }
}

/**
 * Catalog items whose name or everyday forms contain every word of [query] (case, hyphens and apostrophes do not
 * matter), by category; everything for an empty query.
 */
internal fun searchCatalog(catalog: List<CatalogCategory>, query: String): List<Pair<CatalogCategory, List<CatalogItem>>> {
    val words = searchable(query).split(' ').filter { it.isNotEmpty() }
    return catalog.mapNotNull { category ->
        val items = category.items.filter { item ->
            val text = searchable((listOf(item.name) + item.synonyms).joinToString(" "))
            words.all { it in text }
        }
        items.takeIf { it.isNotEmpty() }?.let { category to it }
    }
}

private fun searchable(text: String): String =
    text.lowercase().replace(Regex("[’ʼ`]"), "'").replace('-', ' ').replace(Regex("""\s+"""), " ").trim()
