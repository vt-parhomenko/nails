package ua.nails.feature.settings

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import dagger.hilt.android.lifecycle.HiltViewModel
import javax.inject.Inject
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.receiveAsFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import ua.nails.core.data.ProfileRepository
import ua.nails.core.model.AddressPrecision
import ua.nails.core.model.Patch
import ua.nails.core.model.TenantProfile
import ua.nails.core.model.TenantProfileChanges
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult
import ua.nails.core.network.ProblemCode
import ua.nails.core.network.problem
import ua.nails.core.network.problemCode
import ua.nails.core.ui.error.UserError
import ua.nails.core.ui.error.toUserError

enum class ProfileField { Name, City, Address, Precision, Phone, Instagram, Viber }

data class ProfileUiState(
    /** The profile as loaded or last saved; its `version` goes to `If-Match`. */
    val base: TenantProfile? = null,
    val isLoading: Boolean = true,
    val loadError: UserError? = null,
    val name: String = "",
    val city: String = "",
    val address: String = "",
    val precision: AddressPrecision = AddressPrecision.Exact,
    val phone: String = "",
    val instagram: String = "",
    val viber: String = "",
    /** Texts of the server (422 `errors`) under their fields. */
    val fieldErrors: Map<ProfileField, String> = emptyMap(),
    val isSaving: Boolean = false,
) {
    /** Only what the master changed: a concurrent change of another field (or from the web) stays. */
    val changes: TenantProfileChanges
        get() {
            val base = base ?: return TenantProfileChanges()
            fun changed(text: String, old: String?): Patch<String?>? =
                text.trim().takeIf { it != old.orEmpty() }?.let { Patch(it.ifEmpty { null }) }
            return TenantProfileChanges(
                name = name.trim().takeIf { it != base.name },
                city = changed(city, base.city),
                address = changed(address, base.address),
                addressPrecision = precision.takeIf { it != base.addressPrecision },
                phonePublic = changed(phone, base.contacts.phonePublic),
                instagramUsername = changed(instagram, base.contacts.instagramUsername),
                viberUrl = changed(viber, base.contacts.viberUrl),
            )
        }

    val canSave: Boolean
        get() = base != null && !isSaving && name.isNotBlank() && name.length <= NAME_MAX && city.length <= CITY_MAX &&
            address.length <= ADDRESS_MAX && !changes.isEmpty

    companion object {
        /** Server limits (architecture 7.15). */
        const val NAME_MAX = 100
        const val CITY_MAX = 100
        const val ADDRESS_MAX = 200
        const val CONTACT_MAX = 255
    }
}

sealed interface ProfileEffect {
    data object Saved : ProfileEffect

    data class ShowError(val error: UserError) : ProfileEffect

    data class ShowText(val text: String) : ProfileEffect
}

/**
 * «Профіль» (architecture 10.4, plan 1.4.5): name, city, address and how precisely it is shown, public phone,
 * Instagram, Viber — the same data the landing, the booking page and «Поділитись» show (`PATCH /tenant`). Only the
 * owner changes it; a save sends only the changed fields with `If-Match`. If the profile changed meanwhile (412), it
 * is re-read, the master's edits stay and they save again knowingly. The server normalizes the phone, Instagram and
 * Viber and refuses what it cannot read (422 under the field).
 */
@HiltViewModel
class ProfileViewModel @Inject constructor(
    private val profiles: ProfileRepository,
) : ViewModel() {

    private val _state = MutableStateFlow(ProfileUiState())
    val state: StateFlow<ProfileUiState> = _state.asStateFlow()

    private val _effects = Channel<ProfileEffect>(Channel.BUFFERED)
    val effects: Flow<ProfileEffect> = _effects.receiveAsFlow()

    init {
        load()
    }

    fun load() {
        _state.update { it.copy(isLoading = true, loadError = null) }
        viewModelScope.launch {
            when (val result = profiles.profile()) {
                is ApiResult.Success -> _state.update { it.withBase(result.value, keepEdits = false) }
                is ApiResult.Failure -> _state.update { it.copy(isLoading = false, loadError = result.error.toUserError()) }
            }
        }
    }

    fun onName(value: String) = edit(ProfileField.Name) { copy(name = value.take(ProfileUiState.NAME_MAX)) }

    fun onCity(value: String) = edit(ProfileField.City) { copy(city = value.take(ProfileUiState.CITY_MAX)) }

    fun onAddress(value: String) = edit(ProfileField.Address) { copy(address = value.take(ProfileUiState.ADDRESS_MAX)) }

    fun onPrecision(value: AddressPrecision) = edit(ProfileField.Precision) { copy(precision = value) }

    fun onPhone(value: String) = edit(ProfileField.Phone) { copy(phone = value.take(PHONE_MAX)) }

    fun onInstagram(value: String) = edit(ProfileField.Instagram) { copy(instagram = value.take(ProfileUiState.CONTACT_MAX)) }

    fun onViber(value: String) = edit(ProfileField.Viber) { copy(viber = value.take(ProfileUiState.CONTACT_MAX)) }

    private fun edit(field: ProfileField, change: ProfileUiState.() -> ProfileUiState) =
        _state.update { it.change().copy(fieldErrors = it.fieldErrors - field) }

    fun save() {
        val state = _state.value
        val base = state.base ?: return
        if (!state.canSave) return
        _state.update { it.copy(isSaving = true) }
        viewModelScope.launch {
            val result = profiles.update(base.version, state.changes)
            _state.update { it.copy(isSaving = false) }
            when (result) {
                is ApiResult.Success -> {
                    _state.update { it.withBase(result.value, keepEdits = false) }
                    _effects.send(ProfileEffect.Saved)
                }
                is ApiResult.Failure -> onFailure(result.error)
            }
        }
    }

    private suspend fun onFailure(error: ApiError) {
        val fieldErrors = error.problem?.fieldErrors.orEmpty()
        when {
            error.problemCode == ProblemCode.VERSION_MISMATCH -> {
                // Changed meanwhile (another phone, the web admin later): take that version, keep what was typed.
                (profiles.profile() as? ApiResult.Success)?.let { fresh -> _state.update { it.withBase(fresh.value, keepEdits = true) } }
                _effects.send(ProfileEffect.ShowError(UserError.Stale))
            }
            error.problemCode == ProblemCode.VALIDATION_FAILED && fieldErrors.isNotEmpty() -> {
                val byField = fieldErrors.mapNotNull { (key, messages) -> fieldOf(key)?.let { field -> messages.firstOrNull()?.let { field to it } } }.toMap()
                _state.update { it.copy(fieldErrors = byField) }
                if (byField.isEmpty()) fieldErrors.values.flatten().firstOrNull()?.let { _effects.send(ProfileEffect.ShowText(it)) }
            }
            else -> _effects.send(ProfileEffect.ShowError(error.toUserError()))
        }
    }

    private fun ProfileUiState.withBase(profile: TenantProfile, keepEdits: Boolean): ProfileUiState {
        val previous = base
        // With keepEdits a field the master changed keeps its text; an untouched one shows the new value.
        fun pick(current: String, old: String?, fresh: String?) =
            if (keepEdits && previous != null && current != old.orEmpty()) current else fresh.orEmpty()
        return copy(
            base = profile,
            isLoading = false,
            loadError = null,
            name = pick(name, previous?.name, profile.name),
            city = pick(city, previous?.city, profile.city),
            address = pick(address, previous?.address, profile.address),
            precision = if (keepEdits && previous != null && precision != previous.addressPrecision) precision else profile.addressPrecision,
            phone = pick(phone, previous?.contacts?.phonePublic, profile.contacts.phonePublic),
            instagram = pick(instagram, previous?.contacts?.instagramUsername, profile.contacts.instagramUsername),
            viber = pick(viber, previous?.contacts?.viberUrl, profile.contacts.viberUrl),
        )
    }

    private fun fieldOf(key: String): ProfileField? = when (key) {
        "name" -> ProfileField.Name
        "city" -> ProfileField.City
        "address" -> ProfileField.Address
        "address_precision" -> ProfileField.Precision
        "contacts.phone_public" -> ProfileField.Phone
        "contacts.instagram_username" -> ProfileField.Instagram
        "contacts.viber_url" -> ProfileField.Viber
        else -> null
    }

    private companion object {
        const val PHONE_MAX = 32
    }
}
