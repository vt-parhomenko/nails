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
import ua.nails.core.model.PhotoStatus
import ua.nails.core.model.PortfolioItem
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult
import ua.nails.core.network.ProblemCode
import ua.nails.core.network.problem
import ua.nails.core.network.problemCode
import ua.nails.core.ui.error.UserError
import ua.nails.core.ui.error.toUserError

/** [done] of [total] picked photos are sent. */
data class UploadProgress(val done: Int, val total: Int)

data class PortfolioUiState(
    val items: List<PortfolioItem> = emptyList(),
    val isLoading: Boolean = true,
    val loadError: UserError? = null,
    val upload: UploadProgress? = null,
    /** Photos with a change in flight (caption, order, deletion). */
    val busyIds: Set<String> = emptySet(),
) {
    val freeSlots: Int get() = (PortfolioItem.MAX_ITEMS - items.size).coerceAtLeast(0)

    val hasProcessing: Boolean get() = items.any { it.status == PhotoStatus.Processing }

    val isReordering: Boolean get() = busyIds.isNotEmpty()
}

sealed interface PortfolioEffect {
    data class ShowError(val error: UserError) : PortfolioEffect

    data class ShowText(val text: String) : PortfolioEffect

    /** Some picked photos were not sent: [tooSmall] smaller than 320 px, [unreadable] not images, [overLimit] over 30. */
    data class Skipped(val tooSmall: Int, val unreadable: Int, val overLimit: Int) : PortfolioEffect
}

/**
 * «Портфоліо» of the landing (architecture 7.23, plan 1.4.5): photos in the order of the page, at most 30. Several
 * photos are picked at once and sent one by one (each prepared on the device: JPEG, no EXIF); a new photo is
 * `processing` for a few seconds and is re-read while the screen is visible. Caption, order («Вище» / «Нижче») and
 * deletion; only the owner changes the portfolio. It is on the page at once — no publishing needed.
 */
@HiltViewModel
class PortfolioViewModel @Inject constructor(
    private val landings: LandingRepository,
    private val photos: PhotoPreparer,
) : ViewModel() {

    private val _state = MutableStateFlow(PortfolioUiState())
    val state: StateFlow<PortfolioUiState> = _state.asStateFlow()

    private val _effects = Channel<PortfolioEffect>(Channel.BUFFERED)
    val effects: Flow<PortfolioEffect> = _effects.receiveAsFlow()

    private var visible = false
    private var pollJob: Job? = null

    init {
        load()
    }

    fun load() {
        _state.update { it.copy(isLoading = it.items.isEmpty(), loadError = null) }
        viewModelScope.launch {
            when (val result = landings.portfolio()) {
                is ApiResult.Success -> {
                    _state.update { it.copy(isLoading = false, items = result.value) }
                    poll()
                }
                is ApiResult.Failure -> _state.update {
                    if (it.items.isEmpty()) it.copy(isLoading = false, loadError = result.error.toUserError()) else it.copy(isLoading = false)
                }
            }
        }
    }

    fun onVisible() {
        visible = true
        poll()
    }

    fun onHidden() {
        visible = false
        pollJob?.cancel()
    }

    /** [uris] from the system photo picker, in the order picked. */
    fun add(uris: List<String>) {
        if (uris.isEmpty() || _state.value.upload != null) return
        val accepted = uris.take(_state.value.freeSlots)
        val overLimit = uris.size - accepted.size
        if (accepted.isEmpty()) {
            viewModelScope.launch { _effects.send(PortfolioEffect.Skipped(0, 0, overLimit)) }
            return
        }
        _state.update { it.copy(upload = UploadProgress(0, accepted.size)) }
        viewModelScope.launch {
            var tooSmall = 0
            var unreadable = 0
            for ((index, uri) in accepted.withIndex()) {
                when (val prepared = photos.prepare(uri)) {
                    PreparedPhoto.TooSmall -> tooSmall++
                    PreparedPhoto.Unreadable -> unreadable++
                    is PreparedPhoto.Ready -> when (val result = landings.addToPortfolio(prepared.upload, null)) {
                        is ApiResult.Success -> _state.update { it.copy(items = it.items + result.value) }
                        is ApiResult.Failure -> {
                            onFailure(result.error)
                            break
                        }
                    }
                }
                _state.update { it.copy(upload = UploadProgress(index + 1, accepted.size)) }
            }
            _state.update { it.copy(upload = null) }
            if (tooSmall + unreadable + overLimit > 0) _effects.send(PortfolioEffect.Skipped(tooSmall, unreadable, overLimit))
            poll()
        }
    }

    fun setCaption(id: String, caption: String) {
        val item = _state.value.items.firstOrNull { it.id == id } ?: return
        if (caption.trim() == item.caption.orEmpty()) return
        change(id) {
            when (val result = landings.updateCaption(id, item.version, caption)) {
                is ApiResult.Success -> _state.update { state -> state.copy(items = state.items.map { if (it.id == id) result.value else it }) }
                is ApiResult.Failure -> {
                    if (result.error.problemCode == ProblemCode.VERSION_MISMATCH) load()
                    onFailure(result.error)
                }
            }
        }
    }

    /** [by] −1 — one place up, +1 — down. The server takes the whole new order. */
    fun move(id: String, by: Int) {
        val items = _state.value.items
        val moved = items.moved(items.indexOfFirst { it.id == id }, by)
        if (moved == items) return
        change(id) {
            when (val result = landings.reorderPortfolio(moved.map { it.id })) {
                is ApiResult.Success -> _state.update { it.copy(items = result.value) }
                is ApiResult.Failure -> {
                    // Someone added or removed a photo meanwhile (422 `ids`): take the list as it is now.
                    load()
                    onFailure(result.error)
                }
            }
        }
    }

    fun delete(id: String) = change(id) {
        when (val result = landings.deleteFromPortfolio(id)) {
            is ApiResult.Success -> _state.update { state -> state.copy(items = state.items.filterNot { it.id == id }) }
            is ApiResult.Failure -> {
                // Already deleted (another phone): the same result.
                if ((result.error as? ApiError.Http)?.status == HTTP_NOT_FOUND) {
                    _state.update { state -> state.copy(items = state.items.filterNot { it.id == id }) }
                } else {
                    onFailure(result.error)
                }
            }
        }
    }

    private fun change(id: String, block: suspend () -> Unit) {
        if (_state.value.busyIds.isNotEmpty()) return
        _state.update { it.copy(busyIds = it.busyIds + id) }
        viewModelScope.launch {
            try {
                block()
            } finally {
                _state.update { it.copy(busyIds = it.busyIds - id) }
            }
        }
    }

    private fun poll() {
        if (!visible || !_state.value.hasProcessing || pollJob?.isActive == true) return
        pollJob = viewModelScope.launch {
            repeat(MAX_POLLS) {
                delay(POLL_MS)
                (landings.portfolio() as? ApiResult.Success)?.let { fresh -> _state.update { it.copy(items = fresh.value) } }
                if (!_state.value.hasProcessing) return@launch
            }
        }
    }

    private suspend fun onFailure(error: ApiError) {
        val text = error.problem?.takeIf { error.problemCode == ProblemCode.VALIDATION_FAILED }?.fieldErrors?.values?.flatten()?.firstOrNull()
        _effects.send(if (text != null) PortfolioEffect.ShowText(text) else PortfolioEffect.ShowError(error.toUserError()))
    }

    private companion object {
        const val POLL_MS = 3_000L
        const val MAX_POLLS = 20
        const val HTTP_NOT_FOUND = 404
    }
}
