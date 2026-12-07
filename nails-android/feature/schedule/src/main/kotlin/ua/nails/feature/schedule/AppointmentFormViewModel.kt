package ua.nails.feature.schedule

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import dagger.assisted.Assisted
import dagger.assisted.AssistedFactory
import dagger.assisted.AssistedInject
import dagger.hilt.android.lifecycle.HiltViewModel
import java.time.Clock
import java.time.Instant
import java.time.LocalDate
import java.time.LocalTime
import java.time.OffsetDateTime
import java.time.ZoneId
import java.util.UUID
import kotlinx.coroutines.Job
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.filterNotNull
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.receiveAsFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import ua.nails.core.data.AppointmentsRepository
import ua.nails.core.data.AvailabilityRepository
import ua.nails.core.data.ClientsRepository
import ua.nails.core.data.ServicesRepository
import ua.nails.core.data.SessionRepository
import ua.nails.core.model.Appointment
import ua.nails.core.model.ClientChoice
import ua.nails.core.model.ClientSummary
import ua.nails.core.model.NewAppointment
import ua.nails.core.model.Reschedule
import ua.nails.core.model.Service
import ua.nails.core.model.ServiceKind
import ua.nails.core.model.Slot
import ua.nails.core.model.SlotAlternative
import ua.nails.core.model.StaffOffer
import ua.nails.core.model.TenantUi
import ua.nails.core.model.UaPhone
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult
import ua.nails.core.network.ProblemCode
import ua.nails.core.network.problem
import ua.nails.core.network.problemCode
import ua.nails.core.network.slotAlternatives
import ua.nails.core.ui.error.UserError
import ua.nails.core.ui.error.toUserError
import ua.nails.core.ui.navigation.AppointmentFormKey

/** Free windows of the chosen day for the chosen service (GET /availability, audience STAFF). */
sealed interface SlotsState {
    /** Nothing to ask yet: no service or no date. */
    data object Idle : SlotsState
    data object Loading : SlotsState

    /** [offer] — duration and price of the chosen master for this choice. */
    data class Loaded(val slots: List<Slot>, val offer: StaffOffer?) : SlotsState

    /** [message] — the server's text for a wrong choice (422 `errors.service|addons|staff`), else [error]. */
    data class Failed(val error: UserError?, val message: String?) : SlotsState
}

/** Form fields that can show a server validation error. */
enum class FormField { Client, Phone, Master, Service, Time, Note }

data class AppointmentFormUiState(
    val isReschedule: Boolean = false,
    /** Services (and, for a reschedule, the appointment) are loading. */
    val isLoading: Boolean = true,
    val loadError: UserError? = null,
    val zone: ZoneId? = null,
    val today: LocalDate? = null,
    val now: Instant = Instant.EPOCH,
    val tenantUi: TenantUi = TenantUi.Solo,
    /** The appointment being moved. */
    val original: Appointment? = null,
    val client: ClientChoice? = null,
    val clientQuery: String = "",
    val clientResults: List<ClientSummary> = emptyList(),
    val isSearchingClients: Boolean = false,
    /** National digits of a new client's phone, after the fixed "+380". */
    val newClientPhone: String = "",
    /** Master (studio owner only); null — the user themselves. */
    val staffId: String? = null,
    val services: List<Service> = emptyList(),
    val serviceId: String? = null,
    val addonIds: List<String> = emptyList(),
    val date: LocalDate? = null,
    val time: LocalTime? = null,
    val slots: SlotsState = SlotsState.Idle,
    val note: String = "",
    val notifyClient: Boolean = true,
    val isSaving: Boolean = false,
    val fieldErrors: Map<FormField, String> = emptyMap(),
    /** 422 `outside_hours_confirmation_required`: ask before booking outside the working hours. */
    val askOutsideHours: Boolean = false,
    /** 409 `slot_taken`: the time is taken, these are free nearby (may be empty). */
    val alternatives: List<SlotAlternative>? = null,
) {
    /** What can be booked: active main services and combos. */
    val bookableServices: List<Service> get() = services.filter { it.isActive && it.kind != ServiceKind.Addon }

    val selectedService: Service? get() = services.firstOrNull { it.id == serviceId }

    /** Active add-ons of the chosen service, in its order. */
    val addons: List<Service>
        get() = selectedService?.addonIds.orEmpty().mapNotNull { id -> services.firstOrNull { it.id == id && it.isActive } }

    /** Windows not started yet, in the tenant time zone. */
    val visibleSlots: List<Slot>
        get() = (slots as? SlotsState.Loaded)?.slots.orEmpty().filter { it.start.toInstant().isAfter(now) }

    /** The chosen time is not one of the free windows: may overlap another appointment or the working hours. */
    val isTimeOutsideWindows: Boolean
        get() {
            val zone = zone ?: return false
            val chosen = time ?: return false
            return slots is SlotsState.Loaded && visibleSlots.none { it.start.atZoneSameInstant(zone).toLocalTime() == chosen }
        }

    val newClientPhoneIsValid: Boolean
        get() = newClientPhone.isEmpty() || UaPhone.normalize(newClientPhone) != null

    val canSubmit: Boolean
        get() = !isLoading && !isSaving && serviceId != null && date != null && time != null &&
            (isReschedule || client.isValid() && newClientPhoneIsValid)

    /**
     * What is still to choose before the main button works, in the order of the form: said under the disabled button,
     * so that it is not a mystery. A wrong phone is not here: its field says it.
     */
    val missing: List<FormField>
        get() = if (isLoading) {
            emptyList()
        } else {
            buildList {
                if (!isReschedule && !client.isValid()) add(FormField.Client)
                if (serviceId == null) add(FormField.Service)
                if (date == null || time == null) add(FormField.Time)
            }
        }

    private fun ClientChoice?.isValid() = when (this) {
        is ClientChoice.Existing -> true
        is ClientChoice.New -> name.isNotBlank()
        null -> false
    }
}

sealed interface FormEffect {
    /** Booked or moved: the form closes; a new appointment opens its details. */
    data class Saved(val appointmentId: String, val isNew: Boolean) : FormEffect

    data class ShowError(val error: UserError) : FormEffect

    /** A server text (422) that no field shows. */
    data class ShowText(val text: String) : FormEffect
}

/**
 * New appointment and reschedule (architecture 10.4, 7.19): client (search or new), master for the studio owner,
 * service with add-ons or a combo, date and the free windows of GET /availability (audience STAFF; a star — the
 * window clients see too). Any other time can be chosen with a warning; the server asks to confirm a time outside
 * the working hours (422 → «Записати все одно?») and answers a taken time with alternatives (409).
 *
 * Creating sends `Idempotency-Key`: a new one per different request, the same one when the same request is sent
 * again after a network failure (architecture 7.8).
 */
@HiltViewModel(assistedFactory = AppointmentFormViewModel.Factory::class)
class AppointmentFormViewModel @AssistedInject constructor(
    @Assisted private val key: AppointmentFormKey,
    private val sessions: SessionRepository,
    private val appointments: AppointmentsRepository,
    private val servicesRepository: ServicesRepository,
    private val clients: ClientsRepository,
    private val availability: AvailabilityRepository,
    private val clock: Clock,
) : ViewModel() {

    @AssistedFactory
    interface Factory {
        fun create(key: AppointmentFormKey): AppointmentFormViewModel
    }

    private val _state = MutableStateFlow(AppointmentFormUiState(isReschedule = key.appointmentId != null, now = clock.instant()))
    val state: StateFlow<AppointmentFormUiState> = _state.asStateFlow()

    private val _effects = Channel<FormEffect>(Channel.BUFFERED)
    val effects: Flow<FormEffect> = _effects.receiveAsFlow()

    /** Idempotency key of the last sent booking and the request it was for. */
    private var lastBooking: Pair<NewAppointment, String>? = null

    /** New keys; tests replace it. */
    internal var newIdempotencyKey: () -> String = { UUID.randomUUID().toString() }

    private var searchJob: Job? = null
    private var slotsJob: Job? = null

    init {
        viewModelScope.launch {
            val session = sessions.session.filterNotNull().first()
            val today = LocalDate.now(clock.withZone(session.timeZone))
            val tenantUi = session.tenantUi
            _state.update {
                it.copy(
                    zone = session.timeZone,
                    today = today,
                    tenantUi = tenantUi,
                    date = key.date?.let(::parseDate) ?: today,
                    time = key.time?.let(::parseTime),
                    staffId = defaultStaff(tenantUi, key.staffId),
                    client = key.clientId?.let { id -> ClientChoice.Existing(id, key.clientName.orEmpty(), null) },
                )
            }
            load()
        }
    }

    /** "Повторити" after a failed load. */
    fun load() {
        _state.update { it.copy(isLoading = true, loadError = null) }
        viewModelScope.launch {
            val servicesResult = servicesRepository.services()
            val originalResult = key.appointmentId?.let { appointments.appointment(it) }
            val error = (servicesResult as? ApiResult.Failure)?.error ?: (originalResult as? ApiResult.Failure)?.error
            if (error != null) {
                _state.update { it.copy(isLoading = false, loadError = error.toUserError()) }
                return@launch
            }
            val services = (servicesResult as ApiResult.Success).value
            val original = (originalResult as? ApiResult.Success)?.value
            _state.update { state ->
                val withServices = state.copy(isLoading = false, services = services)
                if (original == null) {
                    // A service from the key (a free time of the assistant's answer) only if it can still be booked.
                    val fromKey = key.serviceId?.takeIf { id -> withServices.bookableServices.any { it.id == id } }
                    val prefilled = withServices.copy(serviceId = fromKey, addonIds = if (fromKey != null) key.addonIds else emptyList())
                    prefilled.copy(
                        serviceId = prefilled.serviceId ?: withServices.bookableServices.singleOrNull()?.id,
                        addonIds = prefilled.addons.map { it.id }.filter { it in prefilled.addonIds },
                    )
                } else {
                    val zone = state.zone ?: original.startsAt.offset
                    val start = original.startsAt.atZoneSameInstant(zone)
                    withServices.copy(
                        original = original,
                        date = start.toLocalDate(),
                        time = start.toLocalTime(),
                        staffId = if (state.tenantUi.showsStudioControls) original.staffId else null,
                        serviceId = original.mainItem?.serviceId,
                        addonIds = original.items.filter { it.kind == ServiceKind.Addon }.mapNotNull { it.serviceId },
                        notifyClient = true,
                    )
                }
            }
            loadSlots()
        }
    }

    fun onClientQueryChange(query: String) {
        _state.update { it.copy(clientQuery = query, fieldErrors = it.fieldErrors - FormField.Client) }
        searchJob?.cancel()
        val trimmed = query.trim()
        if (trimmed.length < MIN_SEARCH_LENGTH) {
            _state.update { it.copy(clientResults = emptyList(), isSearchingClients = false) }
            return
        }
        searchJob = viewModelScope.launch {
            delay(SEARCH_DEBOUNCE_MS)
            _state.update { it.copy(isSearchingClients = true) }
            val result = clients.search(trimmed)
            _state.update {
                it.copy(
                    isSearchingClients = false,
                    clientResults = (result as? ApiResult.Success)?.value ?: it.clientResults,
                )
            }
            if (result is ApiResult.Failure) _effects.send(FormEffect.ShowError(result.error.toUserError()))
        }
    }

    fun selectClient(client: ClientSummary) {
        searchJob?.cancel()
        _state.update {
            it.copy(
                client = ClientChoice.Existing(client.id, client.displayName, client.phone),
                clientQuery = "",
                clientResults = emptyList(),
                isSearchingClients = false,
                fieldErrors = it.fieldErrors - FormField.Client,
            )
        }
    }

    /** A new client with the typed name. */
    fun useNewClient() {
        searchJob?.cancel()
        _state.update {
            val name = it.clientQuery.trim()
            if (name.isEmpty()) return@update it
            it.copy(
                client = ClientChoice.New(name, null),
                clientResults = emptyList(),
                isSearchingClients = false,
                fieldErrors = it.fieldErrors - FormField.Client,
            )
        }
    }

    fun clearClient() = _state.update { it.copy(client = null, newClientPhone = "") }

    fun onNewClientPhoneChange(input: String) =
        _state.update { it.copy(newClientPhone = UaPhone.nationalDigits(input), fieldErrors = it.fieldErrors - FormField.Phone) }

    fun selectStaff(staffId: String) {
        _state.update { it.copy(staffId = staffId, fieldErrors = it.fieldErrors - FormField.Master, alternatives = null) }
        loadSlots()
    }

    fun selectService(serviceId: String) {
        _state.update { it.copy(serviceId = serviceId, addonIds = emptyList(), fieldErrors = it.fieldErrors - FormField.Service, alternatives = null) }
        loadSlots()
    }

    fun toggleAddon(addonId: String) {
        _state.update { state ->
            val addons = if (addonId in state.addonIds) state.addonIds - addonId else state.addonIds + addonId
            // Keep the service's order of add-ons (the server orders them the same way).
            val ordered = state.selectedService?.addonIds.orEmpty().filter { it in addons }
            state.copy(addonIds = ordered, alternatives = null)
        }
        loadSlots()
    }

    fun selectDate(date: LocalDate) {
        _state.update { it.copy(date = date, alternatives = null, fieldErrors = it.fieldErrors - FormField.Time) }
        loadSlots()
    }

    fun selectTime(time: LocalTime) =
        _state.update { it.copy(time = time, alternatives = null, fieldErrors = it.fieldErrors - FormField.Time) }

    /** One of the windows offered with 409: its date and time. */
    fun selectAlternative(alternative: SlotAlternative) {
        val zone = _state.value.zone ?: return
        val start = alternative.start.atZoneSameInstant(zone)
        val dateChanged = start.toLocalDate() != _state.value.date
        _state.update { it.copy(date = start.toLocalDate(), time = start.toLocalTime(), alternatives = null) }
        if (dateChanged) loadSlots()
    }

    fun onNoteChange(note: String) {
        if (note.length <= NOTE_MAX_LENGTH) _state.update { it.copy(note = note, fieldErrors = it.fieldErrors - FormField.Note) }
    }

    fun setNotifyClient(notify: Boolean) = _state.update { it.copy(notifyClient = notify) }

    fun submit() = submit(outsideHours = false)

    /** «Записати все одно» after 422 `outside_hours_confirmation_required`. */
    fun confirmOutsideHours() {
        _state.update { it.copy(askOutsideHours = false) }
        submit(outsideHours = true)
    }

    fun dismissOutsideHours() = _state.update { it.copy(askOutsideHours = false) }

    /** Re-reads the windows, e.g. when the screen comes back or after a conflict. */
    fun reloadSlots() = loadSlots()

    private fun submit(outsideHours: Boolean) {
        val state = _state.value
        if (!state.canSubmit) return
        val zone = state.zone ?: return
        val start = state.date!!.atTime(state.time!!).atZone(zone).toOffsetDateTime()
        _state.update { it.copy(isSaving = true, fieldErrors = emptyMap(), alternatives = null) }
        viewModelScope.launch {
            val original = state.original
            val result = if (original == null) {
                val booking = newBooking(state, start, outsideHours)
                // The same request after a failure reuses its key (a replay, not a second appointment).
                val idempotencyKey = lastBooking?.takeIf { it.first == booking }?.second ?: newIdempotencyKey()
                lastBooking = booking to idempotencyKey
                appointments.create(booking, idempotencyKey)
            } else {
                appointments.reschedule(
                    id = original.id,
                    reschedule = reschedule(state, original, start, outsideHours),
                    version = original.version,
                    previousDate = original.startsAt.atZoneSameInstant(zone).toLocalDate(),
                )
            }
            _state.update { it.copy(isSaving = false) }
            when (result) {
                is ApiResult.Success -> _effects.send(FormEffect.Saved(result.value.id, isNew = original == null))
                is ApiResult.Failure -> onFailure(result.error)
            }
        }
    }

    private fun newBooking(state: AppointmentFormUiState, start: OffsetDateTime, outsideHours: Boolean): NewAppointment {
        val client = when (val chosen = state.client!!) {
            is ClientChoice.Existing -> chosen
            is ClientChoice.New -> chosen.copy(name = chosen.name.trim(), phone = UaPhone.normalize(state.newClientPhone))
        }
        return NewAppointment(
            client = client,
            serviceId = state.serviceId!!,
            addonIds = state.addonIds,
            staffId = state.staffId.takeIf { state.tenantUi.showsStudioControls },
            start = start,
            outsideHours = outsideHours,
            notifyClient = state.notifyClient,
            staffNote = state.note.trim().ifEmpty { null },
        )
    }

    /** Only what changed: another master (owner) and another choice of services are sent when chosen. */
    private fun reschedule(state: AppointmentFormUiState, original: Appointment, start: OffsetDateTime, outsideHours: Boolean): Reschedule {
        val originalAddons = original.items.filter { it.kind == ServiceKind.Addon }.mapNotNull { it.serviceId }
        val servicesChanged = state.serviceId != original.mainItem?.serviceId || state.addonIds.toSet() != originalAddons.toSet()
        return Reschedule(
            start = start,
            staffId = state.staffId.takeIf { state.tenantUi.showsStudioControls && it != original.staffId },
            serviceId = state.serviceId.takeIf { servicesChanged },
            addonIds = if (servicesChanged) state.addonIds else emptyList(),
            outsideHours = outsideHours,
            notifyClient = state.notifyClient,
        )
    }

    private suspend fun onFailure(error: ApiError) {
        when (error.problemCode) {
            ProblemCode.OUTSIDE_HOURS_CONFIRMATION_REQUIRED -> _state.update { it.copy(askOutsideHours = true) }
            ProblemCode.SLOT_TAKEN -> {
                _state.update { it.copy(alternatives = error.slotAlternatives) }
                loadSlots()
            }
            ProblemCode.VALIDATION_FAILED -> {
                val fields = error.problem?.fieldErrors.orEmpty()
                val mapped = fields.mapNotNull { (name, messages) -> fieldOf(name)?.let { it to messages.firstOrNull().orEmpty() } }.toMap()
                _state.update { it.copy(fieldErrors = mapped) }
                val unmapped = fields.filterKeys { fieldOf(it) == null }.values.flatten().firstOrNull()
                when {
                    unmapped != null -> _effects.send(FormEffect.ShowText(unmapped))
                    mapped.isEmpty() -> _effects.send(FormEffect.ShowError(UserError.Server))
                }
            }
            ProblemCode.VERSION_MISMATCH, ProblemCode.INVALID_STATUS_TRANSITION, ProblemCode.CONFLICT -> {
                // The appointment changed meanwhile: show it as it is now and let the master decide again.
                _effects.send(FormEffect.ShowError(UserError.Stale))
                load()
            }
            else -> _effects.send(FormEffect.ShowError(error.toUserError()))
        }
    }

    private fun loadSlots() {
        slotsJob?.cancel()
        val state = _state.value
        val serviceId = state.serviceId
        val date = state.date
        if (serviceId == null || date == null || state.isLoading) {
            _state.update { it.copy(slots = SlotsState.Idle) }
            return
        }
        _state.update { it.copy(slots = SlotsState.Loading, now = clock.instant()) }
        slotsJob = viewModelScope.launch {
            val staff = state.staffId.takeIf { state.tenantUi.showsStudioControls }
            // A reschedule: the appointment's own time is free for itself (the server leaves it out of the busy time).
            val result = availability.staffSlots(serviceId, state.addonIds, staff, date, date, excludeAppointmentId = key.appointmentId)
            _state.update {
                it.copy(
                    slots = when (result) {
                        is ApiResult.Success -> SlotsState.Loaded(
                            slots = result.value.days.firstOrNull { day -> day.date == date }?.slots.orEmpty(),
                            offer = result.value.offers.firstOrNull { offer -> staff == null || offer.staffId == staff }
                                ?: result.value.offers.firstOrNull(),
                        )
                        is ApiResult.Failure -> SlotsState.Failed(
                            error = result.error.toUserError(),
                            message = result.error.problem?.fieldErrors?.values?.flatten()?.firstOrNull(),
                        )
                    },
                )
            }
        }
    }

    private fun defaultStaff(tenantUi: TenantUi, requested: String?): String? {
        if (!tenantUi.showsStudioControls) return null
        return requested?.takeIf { id -> tenantUi.staff.any { it.id == id } } ?: tenantUi.ownStaffId ?: tenantUi.staff.firstOrNull()?.id
    }

    private fun fieldOf(name: String): FormField? = when {
        name == "client_id" || name.startsWith("client.name") || name == "client" -> FormField.Client
        name.startsWith("client.phone") -> FormField.Phone
        name == "staff_id" -> FormField.Master
        name == "service_id" || name.startsWith("addon_ids") -> FormField.Service
        name == "start" -> FormField.Time
        name == "staff_note" -> FormField.Note
        else -> null
    }

    private fun parseDate(value: String): LocalDate? = runCatching { LocalDate.parse(value) }.getOrNull()

    private fun parseTime(value: String): LocalTime? = runCatching { LocalTime.parse(value) }.getOrNull()

    internal companion object {
        const val MIN_SEARCH_LENGTH = 2
        const val SEARCH_DEBOUNCE_MS = 300L
    }
}
