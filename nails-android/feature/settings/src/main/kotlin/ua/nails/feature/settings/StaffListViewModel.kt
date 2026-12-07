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
import ua.nails.core.data.StaffRepository
import ua.nails.core.model.StaffChanges
import ua.nails.core.model.StaffDetails
import ua.nails.core.network.ApiResult
import ua.nails.core.ui.error.UserError
import ua.nails.core.ui.error.toUserError

data class StaffListUiState(
    /** In the server's order: `position`, then name. */
    val staff: List<StaffDetails> = emptyList(),
    val isLoading: Boolean = true,
    val loadError: UserError? = null,
    /** «Вище» / «Нижче» is being saved: the order buttons wait. */
    val isReordering: Boolean = false,
)

sealed interface StaffListEffect {
    data class ShowError(val error: UserError) : StaffListEffect
}

/**
 * «Майстри» of the studio owner (architecture 10.4, 10.8; `GET /staff`): every master, inactive ones too, in the order
 * clients see them and «any free master» is assigned. «Вище» / «Нижче» numbers the masters 0, 1, 2… in the new order
 * and sends `PATCH /staff/{id}` with `If-Match` only for those whose `position` changed. Re-read whenever the screen is
 * shown (after «Майстер» saved a change).
 */
@HiltViewModel
class StaffListViewModel @Inject constructor(
    private val repository: StaffRepository,
) : ViewModel() {

    private val _state = MutableStateFlow(StaffListUiState())
    val state: StateFlow<StaffListUiState> = _state.asStateFlow()

    private val _effects = Channel<StaffListEffect>(Channel.BUFFERED)
    val effects: Flow<StaffListEffect> = _effects.receiveAsFlow()

    fun onVisible() = load()

    fun load() {
        _state.update { it.copy(isLoading = it.staff.isEmpty(), loadError = null) }
        viewModelScope.launch {
            when (val result = repository.staff()) {
                is ApiResult.Success -> _state.update { it.copy(staff = result.value, isLoading = false, loadError = null) }
                is ApiResult.Failure -> if (_state.value.staff.isEmpty()) {
                    _state.update { it.copy(isLoading = false, loadError = result.error.toUserError()) }
                } else {
                    _state.update { it.copy(isLoading = false) }
                    _effects.send(StaffListEffect.ShowError(result.error.toUserError()))
                }
            }
        }
    }

    /** [delta] −1 — higher in the list, +1 — lower. */
    fun move(id: String, delta: Int) {
        val current = _state.value
        if (current.isReordering) return
        val from = current.staff.indexOfFirst { it.id == id }
        val to = from + delta
        if (from < 0 || to !in current.staff.indices) return
        val reordered = current.staff.toMutableList().apply { add(to, removeAt(from)) }
        _state.update { it.copy(staff = reordered, isReordering = true) }
        viewModelScope.launch {
            for ((index, master) in reordered.withIndex()) {
                if (master.position == index) continue
                val result = repository.update(master.id, master.version, StaffChanges(position = index))
                if (result is ApiResult.Failure) {
                    // 412 (changed on another phone) or no network: show what the server has now.
                    _effects.send(StaffListEffect.ShowError(result.error.toUserError()))
                    break
                }
            }
            _state.update { it.copy(isReordering = false) }
            load()
        }
    }
}
