package ua.nails.feature.settings

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import dagger.hilt.android.lifecycle.HiltViewModel
import javax.inject.Inject
import kotlinx.coroutines.Job
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.receiveAsFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import ua.nails.core.data.LandingRepository
import ua.nails.core.data.PhotoPreparer
import ua.nails.core.data.PreparedPhoto
import ua.nails.core.data.ProfileRepository
import ua.nails.core.model.Landing
import ua.nails.core.model.LandingBlock
import ua.nails.core.model.LandingContactKind
import ua.nails.core.model.LandingDraft
import ua.nails.core.model.LandingPhotoSlot
import ua.nails.core.model.PhotoStatus
import ua.nails.core.model.TenantProfile
import ua.nails.core.model.TenantProfileChanges
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult
import ua.nails.core.network.ProblemCode
import ua.nails.core.network.problem
import ua.nails.core.network.problemCode
import ua.nails.core.ui.error.UserError
import ua.nails.core.ui.error.toUserError

/** Fields of the landing form that the server can refuse (422 `errors` keys of PUT /tenant/landing and `slug`). */
enum class LandingField { Accent, Headline, About, Slug }

data class LandingUiState(
    /** The draft as the server has it now (loaded, saved or published). */
    val landing: Landing? = null,
    /** For the address `example.ua/{slug}`: its `slug` and `version` (PATCH /tenant). */
    val profile: TenantProfile? = null,
    val isLoading: Boolean = true,
    val loadError: UserError? = null,
    /** What the master is editing; equals `landing.draft` when nothing is changed. */
    val draft: LandingDraft? = null,
    val slug: String = "",
    val fieldErrors: Map<LandingField, String> = emptyMap(),
    val isSaving: Boolean = false,
    val isPublishing: Boolean = false,
    val isSavingSlug: Boolean = false,
    /** Photos being prepared or uploaded right now. */
    val photoBusy: Set<LandingPhotoSlot> = emptySet(),
) {
    val hasUnsavedEdits: Boolean get() = landing != null && draft != null && draft != landing.draft

    val slugChanged: Boolean get() = profile != null && slug.trim().lowercase() != profile.slug && slug.isNotBlank()

    val isBusy: Boolean get() = isSaving || isPublishing

    /** Never published, a saved draft differs from the page, or there are edits to save first. */
    val canPublish: Boolean
        get() = landing != null && !isBusy && (hasUnsavedEdits || landing.hasUnpublishedChanges || landing.publishedAt == null)

    val hasProcessingPhoto: Boolean
        get() = landing?.hero?.status == PhotoStatus.Processing || landing?.avatar?.status == PhotoStatus.Processing

    companion object {
        /** Server limits (architecture 7.23). */
        const val HEADLINE_MAX = 80
        const val ABOUT_MAX = 1000
        const val SLUG_MAX = 40
    }
}

sealed interface LandingEffect {
    data object Saved : LandingEffect

    data object Published : LandingEffect

    data object SlugSaved : LandingEffect

    data class ShowError(val error: UserError) : LandingEffect

    data class ShowText(val text: String) : LandingEffect

    data object PhotoTooSmall : LandingEffect

    data object PhotoUnreadable : LandingEffect
}

/**
 * «Лендінг» (architecture 10.4, plan 1.4.5): a simple form over the draft of the master's page — texts, accent preset,
 * cover and avatar, blocks, contacts and services (shown or not, their order), indexing, the address `/{slug}` — and
 * «Опублікувати». The draft is replaced whole (`PUT /tenant/landing`); the page changes only on publishing (and an
 * edited draft is saved first). A photo is prepared on the device (JPEG, no EXIF) and stays `processing` for a few
 * seconds: while the screen is visible it is re-read. Only the owner changes the landing.
 */
@HiltViewModel
class LandingViewModel @Inject constructor(
    private val landings: LandingRepository,
    private val profiles: ProfileRepository,
    private val photos: PhotoPreparer,
) : ViewModel() {

    private val _state = MutableStateFlow(LandingUiState())
    val state: StateFlow<LandingUiState> = _state.asStateFlow()

    private val _effects = Channel<LandingEffect>(Channel.BUFFERED)
    val effects: Flow<LandingEffect> = _effects.receiveAsFlow()

    private var visible = false
    private var pollJob: Job? = null

    init {
        load()
    }

    fun load() {
        _state.update { it.copy(isLoading = true, loadError = null) }
        viewModelScope.launch {
            val landing = landings.landing()
            val profile = profiles.profile()
            when {
                landing is ApiResult.Failure -> _state.update { it.copy(isLoading = false, loadError = landing.error.toUserError()) }
                profile is ApiResult.Failure -> _state.update { it.copy(isLoading = false, loadError = profile.error.toUserError()) }
                landing is ApiResult.Success && profile is ApiResult.Success -> {
                    _state.update {
                        it.copy(isLoading = false, landing = landing.value, draft = landing.value.draft, profile = profile.value, slug = profile.value.slug)
                    }
                    pollPhotos()
                }
            }
        }
    }

    /** The screen is shown: photos still processing are re-read while it stays so. */
    fun onVisible() {
        visible = true
        pollPhotos()
    }

    fun onHidden() {
        visible = false
        pollJob?.cancel()
    }

    fun onHeadline(value: String) = editDraft(LandingField.Headline) { copy(headline = value.replace('\n', ' ').take(LandingUiState.HEADLINE_MAX)) }

    fun onAbout(value: String) = editDraft(LandingField.About) { copy(about = value.take(LandingUiState.ABOUT_MAX)) }

    fun onAccent(key: String) = editDraft(LandingField.Accent) { copy(accentColor = key) }

    fun onBlock(block: LandingBlock, shown: Boolean) = editDraft { copy(blocks = blocks + (block to shown)) }

    fun onIndexable(value: Boolean) = editDraft { copy(indexable = value) }

    fun onContactVisible(kind: LandingContactKind, visible: Boolean) =
        editDraft { copy(contacts = contacts.map { if (it.kind == kind) it.copy(visible = visible) else it }) }

    fun moveContact(kind: LandingContactKind, by: Int) = editDraft { copy(contacts = contacts.moved(contacts.indexOfFirst { it.kind == kind }, by)) }

    fun onServiceVisible(serviceId: String, visible: Boolean) =
        editDraft { copy(services = services.map { if (it.serviceId == serviceId) it.copy(visible = visible) else it }) }

    fun moveService(serviceId: String, by: Int) = editDraft { copy(services = services.moved(services.indexOfFirst { it.serviceId == serviceId }, by)) }

    fun onSlug(value: String) =
        _state.update { it.copy(slug = value.lowercase().filter { c -> c in 'a'..'z' || c in '0'..'9' || c == '-' }.take(LandingUiState.SLUG_MAX), fieldErrors = it.fieldErrors - LandingField.Slug) }

    private fun editDraft(field: LandingField? = null, change: LandingDraft.() -> LandingDraft) =
        _state.update { state ->
            val draft = state.draft ?: return@update state
            state.copy(draft = draft.change(), fieldErrors = if (field == null) state.fieldErrors else state.fieldErrors - field)
        }

    /** Saves the draft; the page does not change until it is published. */
    fun save() {
        if (_state.value.isBusy || !_state.value.hasUnsavedEdits) return
        viewModelScope.launch {
            _state.update { it.copy(isSaving = true) }
            if (saveDraft()) _effects.send(LandingEffect.Saved)
            _state.update { it.copy(isSaving = false) }
        }
    }

    /** Saves the edits first, then makes the draft the page (the server purges the cached page). */
    fun publish() {
        if (!_state.value.canPublish) return
        viewModelScope.launch {
            _state.update { it.copy(isPublishing = true) }
            val saved = !_state.value.hasUnsavedEdits || saveDraft()
            if (saved) {
                when (val result = landings.publish()) {
                    is ApiResult.Success -> {
                        _state.update { it.withLanding(result.value) }
                        _effects.send(LandingEffect.Published)
                    }
                    is ApiResult.Failure -> _effects.send(LandingEffect.ShowError(result.error.toUserError()))
                }
            }
            _state.update { it.copy(isPublishing = false) }
        }
    }

    /** True when the server took the draft. */
    private suspend fun saveDraft(): Boolean {
        val draft = _state.value.draft ?: return false
        return when (val result = landings.save(draft)) {
            is ApiResult.Success -> {
                _state.update { it.copy(landing = result.value, draft = result.value.draft, fieldErrors = it.fieldErrors - DRAFT_FIELDS) }
                true
            }
            is ApiResult.Failure -> {
                onFailure(result.error)
                false
            }
        }
    }

    /** The new address `/{slug}`: the old one keeps leading to it (301); a taken one — 422 under the field. */
    fun saveSlug() {
        val state = _state.value
        val profile = state.profile ?: return
        if (!state.slugChanged || state.isSavingSlug) return
        _state.update { it.copy(isSavingSlug = true) }
        viewModelScope.launch {
            when (val result = profiles.update(profile.version, TenantProfileChanges(slug = state.slug.trim()))) {
                is ApiResult.Success -> {
                    _state.update { it.copy(profile = result.value, slug = result.value.slug) }
                    // The landing's address follows the slug.
                    (landings.landing() as? ApiResult.Success)?.let { fresh -> _state.update { it.withLanding(fresh.value) } }
                    _effects.send(LandingEffect.SlugSaved)
                }
                is ApiResult.Failure -> {
                    if (result.error.problemCode == ProblemCode.VERSION_MISMATCH) {
                        (profiles.profile() as? ApiResult.Success)?.let { fresh -> _state.update { it.copy(profile = fresh.value) } }
                    }
                    onFailure(result.error)
                }
            }
            _state.update { it.copy(isSavingSlug = false) }
        }
    }

    /** [uri] — what the system photo picker returned. */
    fun pickPhoto(slot: LandingPhotoSlot, uri: String) {
        if (slot in _state.value.photoBusy) return
        _state.update { it.copy(photoBusy = it.photoBusy + slot) }
        viewModelScope.launch {
            when (val prepared = photos.prepare(uri)) {
                PreparedPhoto.TooSmall -> _effects.send(LandingEffect.PhotoTooSmall)
                PreparedPhoto.Unreadable -> _effects.send(LandingEffect.PhotoUnreadable)
                is PreparedPhoto.Ready -> when (val result = landings.setPhoto(slot, prepared.upload)) {
                    is ApiResult.Success -> {
                        _state.update { it.withLanding(result.value) }
                        pollPhotos()
                    }
                    is ApiResult.Failure -> onFailure(result.error)
                }
            }
            _state.update { it.copy(photoBusy = it.photoBusy - slot) }
        }
    }

    fun removePhoto(slot: LandingPhotoSlot) {
        if (slot in _state.value.photoBusy) return
        _state.update { it.copy(photoBusy = it.photoBusy + slot) }
        viewModelScope.launch {
            when (val result = landings.removePhoto(slot)) {
                is ApiResult.Success -> _state.update { it.withLanding(result.value) }
                is ApiResult.Failure -> onFailure(result.error)
            }
            _state.update { it.copy(photoBusy = it.photoBusy - slot) }
        }
    }

    /** While a photo is processing and the screen is visible, re-read the landing every few seconds. */
    private fun pollPhotos() {
        if (!visible || !_state.value.hasProcessingPhoto || pollJob?.isActive == true) return
        pollJob = viewModelScope.launch {
            repeat(MAX_POLLS) {
                delay(POLL_MS)
                (landings.landing() as? ApiResult.Success)?.let { fresh -> _state.update { it.withLanding(fresh.value) } }
                if (!_state.value.hasProcessingPhoto) return@launch
            }
        }
    }

    /** A new answer of the server; the master's unsaved edits stay over it. */
    private fun LandingUiState.withLanding(fresh: Landing): LandingUiState =
        copy(landing = fresh, draft = if (hasUnsavedEdits) draft else fresh.draft)

    private suspend fun onFailure(error: ApiError) {
        val fieldErrors = error.problem?.fieldErrors.orEmpty()
        if (error.problemCode == ProblemCode.VALIDATION_FAILED && fieldErrors.isNotEmpty()) {
            val byField = fieldErrors.mapNotNull { (key, messages) -> fieldOf(key)?.let { field -> messages.firstOrNull()?.let { field to it } } }.toMap()
            _state.update { it.copy(fieldErrors = it.fieldErrors + byField) }
            // Errors without a field of their own (a photo, a service that is no longer online): as text.
            fieldErrors.filterKeys { fieldOf(it) == null }.values.flatten().firstOrNull()?.let { _effects.send(LandingEffect.ShowText(it)) }
        } else {
            _effects.send(LandingEffect.ShowError(error.toUserError()))
        }
    }

    private fun fieldOf(key: String): LandingField? = when (key) {
        "accent_color" -> LandingField.Accent
        "headline" -> LandingField.Headline
        "about" -> LandingField.About
        "slug" -> LandingField.Slug
        else -> null
    }

    private companion object {
        const val POLL_MS = 3_000L
        const val MAX_POLLS = 20
        val DRAFT_FIELDS = setOf(LandingField.Accent, LandingField.Headline, LandingField.About)
    }
}

/** The list with the element at [index] moved [by] places (−1 up, +1 down), or as it was at an edge. */
internal fun <T> List<T>.moved(index: Int, by: Int): List<T> {
    val target = index + by
    if (index !in indices || target !in indices) return this
    return toMutableList().apply { add(target, removeAt(index)) }
}
