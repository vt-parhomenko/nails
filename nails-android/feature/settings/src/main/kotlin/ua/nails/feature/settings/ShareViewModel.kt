package ua.nails.feature.settings

import android.net.Uri
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import dagger.hilt.android.lifecycle.HiltViewModel
import java.io.IOException
import javax.inject.Inject
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.receiveAsFlow
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.launch
import ua.nails.core.data.AppearanceRepository
import ua.nails.core.data.ShareRepository
import ua.nails.core.designsystem.theme.qrColors
import ua.nails.core.model.TenantShare
import ua.nails.core.network.ApiResult
import ua.nails.core.ui.error.UserError
import ua.nails.core.ui.error.toUserError

data class ShareUiState(
    /** The last loaded links (kept on the phone): the sheet works offline with them. */
    val share: TenantShare? = null,
    /** Asking the server for fresh links; shown only while there is nothing to show. */
    val isRefreshing: Boolean = false,
    /** Why there is nothing to show (never loaded and the request failed). */
    val error: UserError? = null,
    val isSavingQr: Boolean = false,
)

sealed interface ShareEffect {
    /** The QR picture is in the gallery at [uri]. */
    data class QrSaved(val uri: Uri) : ShareEffect

    data object QrNotSaved : ShareEffect
}

/**
 * «Поділитись» (architecture 10.10, plan 1.4.10): shows the stored links at once and asks the server for fresh ones
 * every time the sheet opens; offline the stored ones stay. Saving the QR picture works offline too.
 */
@HiltViewModel
class ShareViewModel @Inject constructor(
    private val repository: ShareRepository,
    private val appearances: AppearanceRepository,
    private val saver: QrPictureSaver,
) : ViewModel() {

    private val refreshing = MutableStateFlow(true)
    private val error = MutableStateFlow<UserError?>(null)
    private val saving = MutableStateFlow(false)
    private val effectChannel = Channel<ShareEffect>(Channel.BUFFERED)
    val effects: Flow<ShareEffect> = effectChannel.receiveAsFlow()

    val state: StateFlow<ShareUiState> = combine(repository.share, refreshing, error, saving) { share, refreshing, error, saving ->
        ShareUiState(share = share, isRefreshing = refreshing, error = if (share == null) error else null, isSavingQr = saving)
    }.stateIn(viewModelScope, SharingStarted.WhileSubscribed(STOP_TIMEOUT_MS), ShareUiState(isRefreshing = true))

    init {
        refresh()
    }

    fun refresh() {
        viewModelScope.launch {
            refreshing.value = true
            when (val result = repository.refresh()) {
                is ApiResult.Success -> error.value = null
                is ApiResult.Failure -> error.value = result.error.toUserError()
            }
            refreshing.value = false
        }
    }

    fun saveQr() {
        val share = state.value.share ?: return
        if (saving.value) return
        saving.value = true
        viewModelScope.launch {
            try {
                val colors = qrColors(appearances.appearance.first().colorScheme)
                effectChannel.send(ShareEffect.QrSaved(saver.save(share, colors)))
            } catch (_: IOException) {
                effectChannel.send(ShareEffect.QrNotSaved)
            } catch (_: SecurityException) {
                effectChannel.send(ShareEffect.QrNotSaved)
            } finally {
                saving.value = false
            }
        }
    }

    private companion object {
        const val STOP_TIMEOUT_MS = 5_000L
    }
}
