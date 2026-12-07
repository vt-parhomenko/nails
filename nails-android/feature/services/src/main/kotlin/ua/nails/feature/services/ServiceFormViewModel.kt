package ua.nails.feature.services

import androidx.annotation.StringRes
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import dagger.assisted.Assisted
import dagger.assisted.AssistedFactory
import dagger.assisted.AssistedInject
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.async
import kotlinx.coroutines.awaitAll
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.filterNotNull
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.receiveAsFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import ua.nails.core.data.ServicesRepository
import ua.nails.core.data.SessionRepository
import ua.nails.core.model.CatalogCategory
import ua.nails.core.model.CatalogItem
import ua.nails.core.model.Money
import ua.nails.core.model.Service
import ua.nails.core.model.ServiceKind
import ua.nails.core.model.StaffMember
import ua.nails.core.model.StaffServiceSetting
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult
import ua.nails.core.network.ProblemCode
import ua.nails.core.network.problem
import ua.nails.core.network.problemCode
import ua.nails.core.network.serviceInUseCombos
import ua.nails.core.ui.error.UserError
import ua.nails.core.ui.error.toUserError
import ua.nails.core.ui.format.editableHryvnias

data class ServiceFormUiState(
    /** Opened as «Нова послуга». */
    val isNew: Boolean,
    /** Services are shared by the studio: only the owner changes them; anyone else sees the form read-only. */
    val isOwner: Boolean = false,
    /** A new service starts with the catalog search or «Своя послуга». */
    val choosing: Boolean = isNew,
    val query: String = "",
    val isLoading: Boolean = true,
    val loadError: UserError? = null,
    val catalog: List<CatalogCategory> = emptyList(),
    /** Every service of the tenant (parts of combos, add-ons, the services an add-on is offered with). */
    val services: List<Service> = emptyList(),
    /** Studio owner: the masters with their settings (empty for everyone else). */
    val staff: List<StaffMember> = emptyList(),
    val staffSettings: Map<String, List<StaffServiceSetting>> = emptyMap(),
    /** The service on the server: null until a new one is created. */
    val base: Service? = null,
    val draft: ServiceDraft = ServiceDraft(),
    val aliasInput: String = "",
    /** Server messages (422 `errors`) by field. */
    val fieldErrors: Map<ServiceField, String> = emptyMap(),
    val isSaving: Boolean = false,
    val isDeleting: Boolean = false,
) {
    val catalogItem: CatalogItem? get() = draft.catalogServiceId?.let { id -> catalog.flatMap { it.items }.firstOrNull { it.id == id } }

    val catalogMatches: List<Pair<CatalogCategory, List<CatalogItem>>> get() = searchCatalog(catalog, query)

    val categoryName: String? get() = draft.categoryId?.let { id -> catalog.firstOrNull { it.id == id }?.name }

    private val others: List<Service> get() = services.filter { it.id != base?.id }

    /** Main services and add-ons a combo may hold; inactive ones only if already there. */
    val comboCandidates: List<Service>
        get() = others.filter { it.kind != ServiceKind.Combo && (it.isActive || it.id in draft.comboItemIds) }

    val addonCandidates: List<Service> get() = others.filter { it.kind == ServiceKind.Addon && (it.isActive || it.id in draft.addonIds) }

    val parentCandidates: List<Service> get() = others.filter { it.kind != ServiceKind.Addon && (it.isActive || it.id in draft.parentIds) }

    /** Duration and price of the combo's parts together, to fill the combo's own. */
    val comboSum: Pair<Int, Money>?
        get() {
            val parts = draft.comboItemIds.mapNotNull { id -> services.firstOrNull { it.id == id } }
            if (parts.size < ServiceDraft.MIN_COMBO_ITEMS) return null
            return parts.sumOf { it.durationMin } to Money(parts.sumOf { it.price.amountMinor }, parts.first().price.currency)
        }

    val isEditable: Boolean get() = isOwner && !isSaving && !isDeleting

    val hasChanges: Boolean
        get() {
            val base = base ?: return true
            return serviceSteps(base, draft).isNotEmpty() || relationSteps(base, draft, services, staff, staffSettings).isNotEmpty()
        }

    val canSave: Boolean
        get() = isOwner && !choosing && !isLoading && loadError == null && !isSaving && !isDeleting && draft.invalid.isEmpty() && hasChanges
}

sealed interface ServiceFormEffect {
    /** Saved or deleted: back to the list. */
    data object Done : ServiceFormEffect

    data class ShowError(val error: UserError) : ServiceFormEffect

    data class ShowText(val text: String) : ServiceFormEffect

    data class ShowMessage(@param:StringRes val message: Int, val arg: String) : ServiceFormEffect
}

/**
 * A service (architecture 10.4, 4.3.1, 7.16). A new one starts with the catalog search (by name and everyday forms;
 * picking fills the name and the kind) or «Своя послуга» with an optional category. Then: name, kind (fixed after
 * creation), duration, price, break after, combo parts, add-ons (or, for an add-on, the services it goes with),
 * everyday names for the voice agent, and for the studio owner who does it at what price and duration.
 *
 * Saving writes only what changed, one call after another (fields with `If-Match`, then parts, add-ons, names, the
 * services an add-on goes with, the masters' settings). After a failure the form keeps the master's input and knows
 * what the server already has, so «Зберегти» again sends only the rest.
 */
@HiltViewModel(assistedFactory = ServiceFormViewModel.Factory::class)
class ServiceFormViewModel @AssistedInject constructor(
    @Assisted private val key: ServiceFormKey,
    private val sessions: SessionRepository,
    private val repository: ServicesRepository,
) : ViewModel() {

    @AssistedFactory
    interface Factory {
        fun create(key: ServiceFormKey): ServiceFormViewModel
    }

    private val _state = MutableStateFlow(ServiceFormUiState(isNew = key.serviceId == null))
    val state: StateFlow<ServiceFormUiState> = _state.asStateFlow()

    private val _effects = Channel<ServiceFormEffect>(Channel.BUFFERED)
    val effects: Flow<ServiceFormEffect> = _effects.receiveAsFlow()

    init {
        load()
    }

    fun load() {
        _state.update { it.copy(isLoading = true, loadError = null) }
        viewModelScope.launch {
            val ui = sessions.session.filterNotNull().first().tenantUi
            val staff = if (ui.showsStudioControls) ui.staff else emptyList()
            val catalog = async { repository.catalog() }
            val services = async { repository.services() }
            val settings = staff.map { member -> async { member.id to repository.staffServices(member.id) } }
            val loadedServices = services.await()
            val loadedSettings = settings.awaitAll()
            // Without the catalog an existing service still opens (it only names the category).
            val loadedCatalog = catalog.await()
            val failure = (loadedServices as? ApiResult.Failure)?.error
                ?: loadedSettings.firstNotNullOfOrNull { (it.second as? ApiResult.Failure)?.error }
                ?: (loadedCatalog as? ApiResult.Failure)?.error?.takeIf { key.serviceId == null }
            if (failure != null) {
                _state.update { it.copy(isOwner = ui.isOwner, isLoading = false, loadError = failure.toUserError()) }
                return@launch
            }
            val all = (loadedServices as ApiResult.Success).value
            val staffSettings = loadedSettings.associate { (id, result) -> id to (result as ApiResult.Success).value }
            val base = key.serviceId?.let { id -> all.firstOrNull { it.id == id } }
            if (key.serviceId != null && base == null) {
                _state.update { it.copy(isOwner = ui.isOwner, isLoading = false, loadError = UserError.NotFound) }
                return@launch
            }
            _state.update {
                it.copy(
                    isOwner = ui.isOwner,
                    isLoading = false,
                    catalog = (loadedCatalog as? ApiResult.Success)?.value.orEmpty(),
                    services = all,
                    staff = staff,
                    staffSettings = staffSettings,
                    base = base,
                    draft = base?.let { service -> ServiceDraft.of(service, all, staff, staffSettings) }
                        ?: it.draft.copy(staff = staff.associate { member -> member.id to StaffDraft() }),
                )
            }
        }
    }

    // The first step of a new service.

    fun onQuery(query: String) = _state.update { it.copy(query = query) }

    fun chooseCatalogItem(item: CatalogItem) = _state.update {
        it.copy(
            choosing = false,
            draft = it.draft.copy(catalogServiceId = item.id, categoryId = item.categoryId, name = item.name, kind = item.defaultKind),
        )
    }

    /** «Своя послуга»: the searched words become its name. */
    fun chooseOwn() = _state.update {
        it.copy(
            choosing = false,
            draft = it.draft.copy(catalogServiceId = null, categoryId = null, name = it.query.trim().replaceFirstChar { c -> c.titlecase() }),
        )
    }

    /** Back to the catalog (a new service only). */
    fun changeChoice() = _state.update { if (it.base == null) it.copy(choosing = true) else it }

    // The form.

    fun edit(change: (ServiceDraft) -> ServiceDraft) = _state.update { state ->
        if (!state.isEditable) return@update state
        val next = change(state.draft)
        val cleared = state.fieldErrors.filterKeys { field -> fieldValue(state.draft, field) == fieldValue(next, field) }
        state.copy(draft = next, fieldErrors = cleared)
    }

    /** The kind of a new service; parts and add-ons that do not fit it are dropped. */
    fun setKind(kind: ServiceKind) = edit { draft ->
        draft.copy(
            kind = kind,
            comboItemIds = if (kind == ServiceKind.Combo) draft.comboItemIds else emptyList(),
            addonIds = if (kind == ServiceKind.Addon) emptyList() else draft.addonIds,
            parentIds = if (kind == ServiceKind.Addon) draft.parentIds else emptySet(),
        )
    }

    fun toggleComboItem(id: String) = edit { it.copy(comboItemIds = it.comboItemIds.toggled(id)) }

    fun toggleAddon(id: String) = edit { it.copy(addonIds = it.addonIds.toggled(id)) }

    fun toggleParent(id: String) = edit { it.copy(parentIds = if (id in it.parentIds) it.parentIds - id else it.parentIds + id) }

    /** Duration and price of the parts together become the combo's own (the master may change them after). */
    fun useComboSum() {
        val (minutes, price) = _state.value.comboSum ?: return
        edit { it.copy(duration = minutes.toString(), price = editableHryvnias(price.amountMinor)) }
    }

    fun onAliasInput(text: String) = _state.update { it.copy(aliasInput = text.take(ServiceDraft.ALIAS_MAX)) }

    fun addAlias() {
        val alias = _state.value.aliasInput.trim()
        if (alias.isEmpty() || _state.value.draft.aliases.size >= ServiceDraft.ALIASES_MAX) return
        edit { it.copy(aliases = normalizedAliases(it.aliases + alias)) }
        _state.update { it.copy(aliasInput = "") }
    }

    fun removeAlias(alias: String) = edit { it.copy(aliases = it.aliases - alias) }

    fun setStaff(staffId: String, change: (StaffDraft) -> StaffDraft) =
        edit { it.copy(staff = it.staff + (staffId to change(it.staff[staffId] ?: StaffDraft()))) }

    fun save() {
        if (!_state.value.canSave) return
        _state.update { it.copy(isSaving = true, fieldErrors = emptyMap()) }
        viewModelScope.launch {
            val saved = writeAll()
            _state.update { it.copy(isSaving = false) }
            if (saved) _effects.send(ServiceFormEffect.Done)
        }
    }

    fun delete() {
        val state = _state.value
        val base = state.base ?: return
        if (!state.isOwner || state.isSaving || state.isDeleting) return
        _state.update { it.copy(isDeleting = true) }
        viewModelScope.launch {
            val result = repository.delete(base.id)
            _state.update { it.copy(isDeleting = false) }
            when (result) {
                is ApiResult.Success -> _effects.send(ServiceFormEffect.Done)
                is ApiResult.Failure -> when {
                    result.error.problemCode == ProblemCode.SERVICE_IN_USE -> _effects.send(
                        ServiceFormEffect.ShowMessage(R.string.service_in_use, result.error.serviceInUseCombos.joinToString(", ") { "«$it»" }),
                    )
                    (result.error as? ApiError.Http)?.status == HTTP_NOT_FOUND -> _effects.send(ServiceFormEffect.Done)
                    else -> _effects.send(ServiceFormEffect.ShowError(result.error.toUserError()))
                }
            }
        }
    }

    /** Every write in order; false after the first failure (already shown). */
    private suspend fun writeAll(): Boolean {
        if (_state.value.base == null) {
            when (val created = repository.create(_state.value.draft.toNewService())) {
                is ApiResult.Success -> _state.update { it.copy(base = created.value, services = it.services + created.value) }
                is ApiResult.Failure -> return fail(created.error)
            }
        }
        val first = _state.value
        for (step in serviceSteps(first.base!!, first.draft)) {
            if (!write(step)) return false
        }
        val second = _state.value
        for (step in relationSteps(second.base!!, second.draft, second.services, second.staff, second.staffSettings)) {
            if (!write(step)) return false
        }
        return true
    }

    private suspend fun write(step: SaveStep): Boolean {
        val base = _state.value.base ?: return false
        return when (step) {
            is SaveStep.Fields -> service(repository.update(base.id, base.version, step.changes))
            is SaveStep.Combo -> service(repository.setComboItems(base.id, step.itemIds))
            is SaveStep.Addons -> service(repository.setAddons(base.id, step.addonIds))
            is SaveStep.Aliases -> service(repository.setAliases(base.id, step.aliases))
            is SaveStep.Parent -> when (val result = repository.setAddons(step.serviceId, step.addonIds)) {
                is ApiResult.Success -> {
                    _state.update { s -> s.copy(services = s.services.map { if (it.id == result.value.id) result.value else it }) }
                    true
                }
                is ApiResult.Failure -> fail(result.error)
            }
            is SaveStep.Staff -> when (val result = repository.setStaffServices(step.staffId, step.settings)) {
                is ApiResult.Success -> {
                    _state.update { it.copy(staffSettings = it.staffSettings + (step.staffId to result.value)) }
                    true
                }
                is ApiResult.Failure -> fail(result.error, staffStep = true)
            }
        }
    }

    /** The service after a write of its own: the new `version` for the next PATCH. */
    private suspend fun service(result: ApiResult<Service>): Boolean = when (result) {
        is ApiResult.Success -> {
            _state.update { s -> s.copy(base = result.value, services = s.services.map { if (it.id == result.value.id) result.value else it }) }
            true
        }
        is ApiResult.Failure -> fail(result.error)
    }

    private suspend fun fail(error: ApiError, staffStep: Boolean = false): Boolean {
        val fields = error.problem?.fieldErrors.orEmpty()
        when {
            error.problemCode == ProblemCode.VERSION_MISMATCH -> {
                // Changed meanwhile: take the server's version, keep what the master typed, let them save again.
                val id = _state.value.base?.id
                if (id != null) {
                    (repository.service(id) as? ApiResult.Success)?.let { fresh ->
                        _state.update { s -> s.copy(base = fresh.value, services = s.services.map { if (it.id == id) fresh.value else it }) }
                    }
                }
                _effects.send(ServiceFormEffect.ShowError(UserError.Stale))
            }
            error.problemCode == ProblemCode.VALIDATION_FAILED && fields.isNotEmpty() -> {
                val byField = fields.mapNotNull { (name, messages) ->
                    val field = if (staffStep) ServiceField.Staff else fieldOf(name) ?: return@mapNotNull null
                    messages.firstOrNull()?.let { field to it }
                }.toMap()
                _state.update { it.copy(fieldErrors = byField) }
                if (byField.isEmpty()) fields.values.flatten().firstOrNull()?.let { _effects.send(ServiceFormEffect.ShowText(it)) }
            }
            else -> _effects.send(ServiceFormEffect.ShowError(error.toUserError()))
        }
        return false
    }

    private fun fieldOf(name: String): ServiceField? {
        val root = name.substringBefore('.')
        return when (root) {
            "name" -> ServiceField.Name
            "catalog_category_id", "catalog_service_id" -> ServiceField.Category
            "kind" -> ServiceField.Kind
            "duration_min" -> ServiceField.Duration
            "price_amount", "price_is_from" -> ServiceField.Price
            "buffer_after_min", "buffer_before_min" -> ServiceField.BufferAfter
            "description" -> ServiceField.Description
            "combo_item_ids" -> ServiceField.ComboItems
            "addon_ids" -> ServiceField.Addons
            "aliases" -> ServiceField.Aliases
            "services" -> ServiceField.Staff
            else -> null
        }
    }

    /** What a field holds, to clear its server message once the master changes it. */
    private fun fieldValue(draft: ServiceDraft, field: ServiceField): Any? = when (field) {
        ServiceField.Name -> draft.name
        ServiceField.Category -> draft.categoryId
        ServiceField.Kind -> draft.kind
        ServiceField.Duration -> draft.duration
        ServiceField.Price -> draft.price to draft.priceIsFrom
        ServiceField.BufferAfter -> draft.bufferAfter
        ServiceField.Description -> draft.description
        ServiceField.ComboItems -> draft.comboItemIds
        ServiceField.Addons -> draft.addonIds to draft.parentIds
        ServiceField.Aliases -> draft.aliases
        ServiceField.Staff -> draft.staff
    }

    private fun List<String>.toggled(id: String): List<String> = if (id in this) this - id else this + id

    private companion object {
        const val HTTP_NOT_FOUND = 404
    }
}
