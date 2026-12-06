package ua.nails.feature.settings

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import dagger.hilt.android.lifecycle.HiltViewModel
import javax.inject.Inject
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.filterNotNull
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.launch
import ua.nails.core.data.AppInfo
import ua.nails.core.data.SessionRepository
import ua.nails.core.model.MembershipRole

data class MoreUiState(
    val tenantName: String? = null,
    val userName: String? = null,
    /** E.164, formatted by the screen. */
    val userPhone: String? = null,
    val role: MembershipRole = MembershipRole.Master,
    val isStudio: Boolean = false,
    val versionName: String = "",
    val versionCode: Int = 0,
    val isSigningOut: Boolean = false,
)

@HiltViewModel
class MoreViewModel @Inject constructor(
    private val sessions: SessionRepository,
    appInfo: AppInfo,
) : ViewModel() {

    private val signingOut = MutableStateFlow(false)

    val state: StateFlow<MoreUiState> = combine(sessions.session.filterNotNull(), signingOut) { session, signingOut ->
        MoreUiState(
            tenantName = session.tenantName,
            userName = session.userName,
            userPhone = session.userPhone,
            role = session.tenantUi.role,
            isStudio = session.tenantUi.showsStudioControls,
            versionName = appInfo.versionName,
            versionCode = appInfo.versionCode,
            isSigningOut = signingOut,
        )
    }.stateIn(viewModelScope, SharingStarted.WhileSubscribed(STOP_TIMEOUT_MS), MoreUiState(versionName = appInfo.versionName, versionCode = appInfo.versionCode))

    /** Works offline too: the token is forgotten locally even if the server cannot be told. */
    fun signOut() {
        if (signingOut.value) return
        signingOut.value = true
        viewModelScope.launch {
            try {
                sessions.logout()
            } finally {
                signingOut.value = false
            }
        }
    }

    private companion object {
        const val STOP_TIMEOUT_MS = 5_000L
    }
}
